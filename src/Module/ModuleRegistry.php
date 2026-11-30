<?php

namespace NewSolari\Core\Module;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Module\Contracts\ModuleInterface;
use NewSolari\Core\Support\Json;
use NewSolari\Core\Support\SharedCache;

class ModuleRegistry
{
    /**
     * @var array<string, ModuleInterface>
     */
    protected array $modules = [];
    protected ?bool $coreModulesTableExists = null;
    /**
     * @var array<string, array<string, mixed>>|null
     */
    protected ?array $discovered = null;

    public function register(ModuleInterface $module): void
    {
        $this->modules[$module->getId()] = $module;
    }

    public function isEnabled(string $moduleId): bool
    {
        // Config-based check first (works with config:cache in production)
        $configEnabled = config("modules.{$moduleId}.enabled");
        if ($configEnabled !== null) {
            return (bool) $configEnabled;
        }

        // Then MODULE_<SLUG>_ENABLED, collected by config/modules.php 'env_toggles' (an env()
        // call here returned null once config was cached, so the toggle was silently ignored)
        $slug = strtoupper(str_replace('-', '_', $moduleId));
        $envValue = config("modules.env_toggles.{$slug}");
        if ($envValue !== null) {
            return filter_var($envValue, FILTER_VALIDATE_BOOLEAN);
        }

        // Check DB (cached) — only if table exists (cached per-request)
        if ($this->coreModulesTableExists()) {
            $dbStatus = $this->getModuleStatus($moduleId);
            if ($dbStatus !== null) {
                return $dbStatus === 'enabled';
            }
        }

        // Fallback: default to enabled if no config or DB entry
        return true;
    }

    /**
     * Returns cached array of module.json data indexed by module ID.
     *
     * @return array<string, array<string, mixed>> module.json data (decoded JSON) by module id
     */
    public function getDiscoveredModules(): array
    {
        if ($this->discovered !== null) {
            return $this->discovered;
        }

        $this->discovered = Cache::remember(
            'module_registry:discovered',
            Config::integer('modules.cache_ttl', 3600), // the package's config/modules.php casts it
            fn () => $this->scanModuleJsonFiles()
        );

        return $this->discovered;
    }

    /**
     * Scans modules directory for module.json files.
     * Returns array indexed by module ID.
     *
     * @return array<string, array<string, mixed>>
     */
    public function scanModuleJsonFiles(): array
    {
        $discoveryPath = Config::string('modules.discovery_path', base_path('../modules'));
        $modules = [];

        $pattern = rtrim($discoveryPath, '/') . '/*/backend/module.json';
        $files = glob($pattern);

        if (!$files) {
            return [];
        }

        foreach ($files as $file) {
            try {
                $contents = file_get_contents($file);
                if ($contents === false) {
                    continue;
                }

                // a module.json is an object with a string id; anything else is skipped
                $data = Json::decodeObject($contents);
                $id = $data['id'] ?? null;
                if (! is_string($id) || empty($id)) {
                    continue;
                }

                $modules[$id] = $data;
            } catch (\Throwable) {
                // Skip malformed module.json files
                continue;
            }
        }

        return $modules;
    }

    /**
     * Merges discovered + in-process modules (in-process overrides discovered).
     * Filters by isEnabled(). Returns normalized array of module info.
     *
     * 'dependencies' are the plugin ids ('notes-mini-app') of the modules a module depends on,
     * like PluginRegistry's manifests (dependencyPluginIds()).
     *
     * @return array<string, array{id: string, name: mixed, type: mixed, version: mixed, description: mixed, frontend: mixed, dependencies: list<string>}>
     */
    public function getAllModulesWithManifest(): array
    {
        $discovered = $this->getDiscoveredModules();
        $pluginIds = $this->pluginIds($discovered);
        $result = [];

        // Start with discovered modules
        foreach ($discovered as $id => $data) {
            if (!$this->isEnabled($id)) {
                continue;
            }

            $result[$id] = [
                'id' => $id,
                'name' => $data['name'] ?? $id,
                'type' => $data['type'] ?? 'unknown',
                'version' => $data['version'] ?? '0.0.0',
                'description' => $data['description'] ?? '',
                'frontend' => $data['frontend'] ?? null,
                'dependencies' => self::dependencyPluginIds($data['dependencies'] ?? [], $pluginIds),
            ];
        }

        // In-process modules override discovered
        foreach ($this->modules as $id => $module) {
            if (!$this->isEnabled($id)) {
                continue;
            }

            $discoveredData = $discovered[$id] ?? [];

            $result[$id] = [
                'id' => $id,
                'name' => $module->getName(),
                'type' => $module->getType(),
                'version' => $module->getVersion(),
                'description' => $discoveredData['description'] ?? '',
                'frontend' => $module->getFrontendManifest() ?? ($discoveredData['frontend'] ?? null),
                'dependencies' => self::dependencyPluginIds($module->getDependencies(), $pluginIds),
            ];
        }

        return $result;
    }

    /**
     * Gets a single module's manifest (checks in-process first, then discovered). 'dependencies'
     * are plugin ids, as in getAllModulesWithManifest().
     *
     * @return array{name: mixed, type: mixed, version: mixed, description: mixed, routes: mixed, permissions: mixed, dependencies: list<string>}|null
     */
    public function getModuleManifest(string $moduleId): ?array
    {
        $discovered = $this->getDiscoveredModules();
        $pluginIds = $this->pluginIds($discovered);

        // Check in-process modules first
        $module = $this->getModule($moduleId);
        if ($module !== null) {
            $discoveredData = $discovered[$moduleId] ?? [];

            return [
                'name' => $module->getName(),
                'type' => $module->getType(),
                'version' => $module->getVersion(),
                'description' => $discoveredData['description'] ?? '',
                'routes' => $discoveredData['routes'] ?? null,
                'permissions' => $discoveredData['permissions'] ?? null,
                'dependencies' => self::dependencyPluginIds($module->getDependencies(), $pluginIds),
            ];
        }

        // Check discovered modules
        if (!isset($discovered[$moduleId])) {
            return null;
        }

        $data = $discovered[$moduleId];

        return [
            'name' => $data['name'] ?? $moduleId,
            'type' => $data['type'] ?? 'unknown',
            'version' => $data['version'] ?? '0.0.0',
            'description' => $data['description'] ?? '',
            'routes' => $data['routes'] ?? null,
            'permissions' => $data['permissions'] ?? null,
            'dependencies' => self::dependencyPluginIds($data['dependencies'] ?? [], $pluginIds),
        ];
    }

    /**
     * The plugin id of every known module (discovered, and in-process, which wins): module id =>
     * "<id>-<type>", the id PluginRegistry, PartitionAppService and partition_apps use. A
     * discovered module whose type is not a string has none.
     *
     * @param  array<string, array<string, mixed>>  $discovered
     * @return array<string, string>
     */
    private function pluginIds(array $discovered): array
    {
        $pluginIds = [];
        foreach ($discovered as $id => $data) {
            $type = $data['type'] ?? null;
            if (is_string($type) && $type !== '') {
                $pluginIds[$id] = $id.'-'.$type;
            }
        }
        foreach ($this->modules as $id => $module) {
            $pluginIds[$id] = $module->getId().'-'.$module->getType();
        }

        return $pluginIds;
    }

    /**
     * A module's dependencies as the plugin ids of the modules it names. A module declares them as
     * module id => version constraint (ModuleInterface::getDependencies(), module.json
     * "dependencies": {"core": ">=1.0.0", "notes": ">=1.0.0"}). That map was passed on as the
     * manifest's dependencies, which are plugin ids everywhere they are read (PluginRegistry's
     * manifests, PartitionAppService::getFullAppManifest() and the partition apps endpoints, the
     * SPA's App.dependencies: string[]): every module app's dependencies were the constraint
     * {"core": ">=1.0.0"}. PluginRegistry had the same bug (fixed there first). 'core' and any
     * module not known here are no app and drop out; so does anything that is not a map of
     * module ids.
     *
     * @param  mixed  $declared  module id => version constraint: getDependencies()'s map, or module.json's
     *                           decoded "dependencies" (unchecked JSON)
     * @param  array<string, string>  $pluginIds  module id => plugin id (pluginIds())
     * @return list<string>
     */
    private static function dependencyPluginIds(mixed $declared, array $pluginIds): array
    {
        if (! is_array($declared)) {
            return [];
        }

        $dependencies = [];
        foreach (array_keys($declared) as $moduleId) {
            if (is_string($moduleId) && isset($pluginIds[$moduleId]) && ! in_array($pluginIds[$moduleId], $dependencies, true)) {
                $dependencies[] = $pluginIds[$moduleId];
            }
        }

        return $dependencies;
    }

    /**
     * Clears both the in-memory cache and the Cache store key for discovered modules.
     */
    public function clearDiscoveryCache(): void
    {
        $this->discovered = null;
        Cache::forget('module_registry:discovered');
    }

    /**
     * @return array<string, ModuleInterface>
     */
    public function getEnabledModules(): array
    {
        return array_filter(
            $this->modules,
            fn (ModuleInterface $mod) => $this->isEnabled($mod->getId())
        );
    }

    public function getModule(string $moduleId): ?ModuleInterface
    {
        return $this->modules[$moduleId] ?? null;
    }

    public function getServiceContract(string $moduleId): ?string
    {
        $module = $this->getModule($moduleId);
        return $module?->getServiceContract();
    }

    /**
     * @return array<string, ModuleInterface>
     */
    public function getAllModules(): array
    {
        return $this->modules;
    }

    protected function coreModulesTableExists(): bool
    {
        if ($this->coreModulesTableExists === null) {
            $this->coreModulesTableExists = Schema::hasTable('core_modules');
        }
        return $this->coreModulesTableExists;
    }

    /**
     * core_modules is one table for every app, and clearCache() runs only in the app that changed
     * it, so the status is cached in the shared store (one key for every app): a per-app copy
     * kept the old status in every other app for up to 300 s.
     */
    protected function getModuleStatus(string $moduleId): ?string
    {
        return SharedCache::remember(
            "module_status:{$moduleId}",
            300,
            function () use ($moduleId): ?string {
                $row = DB::table('core_modules')->where('id', $moduleId)->first();
                $status = $row?->status;

                return is_string($status) ? $status : null;
            },
            // a value another app or release stored that is not a status: a miss (read again)
            fn (mixed $stored): ?string => is_string($stored) ? $stored : null,
        );
    }

    /**
     * Invalidate a module's cached status in every app (call after changing its core_modules row).
     */
    public function clearCache(string $moduleId): void
    {
        SharedCache::forget("module_status:{$moduleId}");
    }
}
