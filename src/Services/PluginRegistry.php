<?php

namespace NewSolari\Core\Services;

use NewSolari\Core\Plugin\PluginInterface;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\MalformedDataException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * A manifest's dependencies are plugin ids ('notes-mini-app'), the ids getDependencies() and the
 * dependency chain work with. A module declares module ids => version constraints
 * (ModuleInterface::getDependencies(), every module ['core' => '>=1.0.0']); that map used to be
 * stored as is, so the chain of every module app was the constraint ['>=1.0.0'] and
 * validateDependencies() was false for all of them. Module ids are now mapped to the plugin ids of
 * the registered modules; 'core' is no app and drops out.
 *
 * @phpstan-type PluginManifest array{name: string, type: string, version: string, description: string, routes: list<string>, permissions: list<string>, dependencies: list<string>, id?: string, class?: string}
 */
class PluginRegistry
{
    /**
     * Array of discovered plugin instances.
     *
     * @var array<string, PluginInterface>
     */
    protected array $plugins = [];

    /**
     * Array of plugin manifests (metadata only).
     *
     * @var array<string, PluginManifest>
     */
    protected array $manifests = [];

    /**
     * Whether plugins have been discovered.
     */
    protected bool $discovered = false;

    /**
     * Create a new plugin registry instance.
     */
    public function __construct()
    {
        $this->discoverPlugins();
    }

    /**
     * Discover all available plugins.
     */
    protected function discoverPlugins(): void
    {
        if ($this->discovered) {
            return;
        }

        // Try to load from cache first (1 hour TTL); an entry of another shape (another release
        // wrote it) is a miss
        $cached = Cache::get('plugin_registry_manifests');
        $cachedManifests = is_array($cached) && $cached !== [] ? self::cachedManifests($cached) : null;
        if ($cachedManifests !== null) {
            $this->manifests = $cachedManifests;
            $this->discovered = true;

            return;
        }

        Log::info('Discovering plugins...');

        // Scan legacy plugin directories (if they still exist)
        $this->scanPluginDirectory(app_path('Plugins/Apps/MiniApps'));
        $this->scanPluginDirectory(app_path('Plugins/Apps/MetaApps'));
        $this->scanPluginDirectory(app_path('Plugins/Apps/StandaloneApps'));

        // Discover from ModuleRegistry — modules register via their service providers
        if (app()->bound(\NewSolari\Core\Module\ModuleRegistry::class)) {
            $moduleRegistry = app(\NewSolari\Core\Module\ModuleRegistry::class);
            $modules = $moduleRegistry->getAllModules();
            // module id => its plugin id, for the dependencies (see the class docblock)
            $pluginIds = [];
            foreach ($modules as $module) {
                $pluginIds[$module->getId()] = $module->getId() . '-' . $module->getType();
            }
            foreach ($modules as $module) {
                $pluginId = $pluginIds[$module->getId()];
                if (!isset($this->manifests[$pluginId])) {
                    $dependencies = [];
                    foreach (array_keys($module->getDependencies()) as $moduleId) {
                        if (isset($pluginIds[$moduleId])) {
                            $dependencies[] = $pluginIds[$moduleId];
                        }
                    }
                    $this->manifests[$pluginId] = [
                        'name' => $module->getName(),
                        'type' => $module->getType(),
                        'version' => $module->getVersion(),
                        'description' => '',
                        'routes' => [],
                        'permissions' => [],
                        'dependencies' => $dependencies,
                    ];
                }
            }
        }

        // Cache the manifests
        Cache::put('plugin_registry_manifests', $this->manifests, 3600); // 1 hour

        $this->discovered = true;

        Log::info('Plugin discovery complete', ['count' => count($this->manifests)]);
    }

    /**
     * Scan a directory for plugin classes.
     */
    protected function scanPluginDirectory(string $directory): void
    {
        if (! File::isDirectory($directory)) {
            return;
        }

        $subdirectories = File::directories($directory);

        foreach ($subdirectories as $pluginDir) {
            if (! is_string($pluginDir)) {
                continue;
            }
            $pluginName = basename($pluginDir);
            $pluginFile = $pluginDir.'/'.$pluginName.'Plugin.php';

            if (File::exists($pluginFile)) {
                $this->registerPlugin($pluginName, $pluginFile);
            }
        }
    }

    /**
     * Register a plugin from its file path.
     */
    protected function registerPlugin(string $pluginName, string $pluginFile): void
    {
        try {
            // Determine the namespace based on file path
            $relativePath = str_replace(app_path(), '', dirname($pluginFile));
            $namespace = 'App'.str_replace('/', '\\', $relativePath);
            $className = $namespace.'\\'.$pluginName.'Plugin';

            // Check if class exists
            if (! class_exists($className)) {
                Log::warning("Plugin class not found: {$className}");

                return;
            }

            // Instantiate plugin to get metadata using Laravel's container for dependency injection
            $plugin = app()->make($className);

            if (! ($plugin instanceof PluginInterface)) {
                Log::warning("Plugin does not implement PluginInterface: {$className}");

                return;
            }

            // Store manifest (getDescription() is PluginBase's, not the interface's)
            $description = method_exists($plugin, 'getDescription') ? $plugin->getDescription() : '';
            $this->manifests[$plugin->getId()] = [
                'id' => $plugin->getId(),
                'name' => $plugin->getName(),
                'type' => $plugin->getType(),
                'version' => $plugin->getVersion(),
                'description' => is_string($description) ? $description : '',
                'dependencies' => $plugin->getDependencies(),
                'permissions' => $plugin->getPermissions(),
                'routes' => $plugin->getRoutes(),
                'class' => $className,
            ];

            Log::debug("Registered plugin: {$plugin->getId()}");
        } catch (\Exception $e) {
            Log::error("Failed to register plugin: {$pluginName}", [
                'error' => $e->getMessage(),
                'file' => $pluginFile,
            ]);
        }
    }

    /**
     * Get all registered plugins.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getAll(): array
    {
        return $this->manifests;
    }

    /**
     * Get a specific plugin instance.
     */
    public function get(string $pluginId): ?PluginInterface
    {
        // Return cached instance if exists
        if (isset($this->plugins[$pluginId])) {
            return $this->plugins[$pluginId];
        }

        // Get manifest (a module-registered app's has no class: no instance here)
        $manifest = $this->manifests[$pluginId] ?? null;
        if ($manifest === null || ! isset($manifest['class'])) {
            return null;
        }

        // Instantiate and cache using Laravel's container for dependency injection
        try {
            $plugin = app()->make($manifest['class']);
            if (! $plugin instanceof PluginInterface) {
                Log::error("Plugin does not implement PluginInterface: {$pluginId}");

                return null;
            }
            $this->plugins[$pluginId] = $plugin;

            return $plugin;
        } catch (\Exception $e) {
            Log::error("Failed to instantiate plugin: {$pluginId}", [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Get the dependencies for a plugin.
     *
     * @return list<string>
     */
    public function getDependencies(string $pluginId): array
    {
        return $this->manifests[$pluginId]['dependencies'] ?? [];
    }

    /**
     * Get all plugins that depend on the given plugin.
     *
     * @return list<string>
     */
    public function getDependents(string $pluginId): array
    {
        $dependents = [];

        foreach ($this->manifests as $id => $manifest) {
            if (in_array($pluginId, $manifest['dependencies'])) {
                $dependents[] = $id;
            }
        }

        return $dependents;
    }

    /**
     * Resolve the full dependency chain for a plugin (including transitive dependencies), each
     * plugin once, every one after its own dependencies.
     *
     * $visited is the path walked down to $pluginId (the plugins above it): a plugin met again on
     * its own path is a cycle. A finished dependency leaves the path, so one that two branches share
     * (a diamond: top -> left -> floor, top -> right -> floor) is no cycle. It used to stay on it,
     * so a diamond threw "Circular dependency detected: top -> left -> floor -> right -> floor" and
     * the app could not be enabled (MUT8-ID / MUT8-CORE, 2026-12-08; PluginDependencyDiamondTest).
     *
     * @param  list<string>|null  $visited  The path so far, by reference (empty again when the walk ends)
     * @param-out  list<string>  $visited
     * @return list<string>
     * @throws \RuntimeException if circular dependency detected
     */
    public function resolveDependencyChain(string $pluginId, ?array &$visited = null): array
    {
        // Initialize visited array on first call
        if ($visited === null) {
            $visited = [];
        }

        // Check for circular dependency
        if (in_array($pluginId, $visited)) {
            throw new \RuntimeException('Circular dependency detected: '.implode(' -> ', array_merge($visited, [$pluginId])));
        }

        $visited[] = $pluginId;
        $allDependencies = [];

        $dependencies = $this->getDependencies($pluginId);

        foreach ($dependencies as $depId) {
            // Its own dependencies first, each once, then the dependency itself
            foreach ($this->resolveDependencyChain($depId, $visited) as $transitiveDep) {
                if (! in_array($transitiveDep, $allDependencies)) {
                    $allDependencies[] = $transitiveDep;
                }
            }

            if (! in_array($depId, $allDependencies)) {
                $allDependencies[] = $depId;
            }
        }

        // Done with this plugin: it leaves the path
        array_pop($visited);

        return $allDependencies;
    }

    /**
     * Validate that all dependencies are present in the given list.
     *
     * @param  list<string>|null  $visited  Pass by reference to prevent infinite recursion
     * @param  array<string>  $enabledPluginIds
     */
    public function validateDependencies(string $pluginId, array $enabledPluginIds, ?array &$visited = null): bool
    {
        // Initialize visited array on first call
        if ($visited === null) {
            $visited = [];
        }

        // Skip if already validated (prevents infinite loops)
        if (in_array($pluginId, $visited)) {
            return true;
        }

        $visited[] = $pluginId;
        $dependencies = $this->getDependencies($pluginId);

        foreach ($dependencies as $depId) {
            if (! in_array($depId, $enabledPluginIds)) {
                return false;
            }

            // Also check transitive dependencies (visited passed by reference)
            if (! $this->validateDependencies($depId, $enabledPluginIds, $visited)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get manifest for a specific plugin.
     *
     * @return array<string, mixed>|null
     */
    public function getManifest(string $pluginId): ?array
    {
        return $this->manifests[$pluginId] ?? null;
    }

    /**
     * The cached manifests, each checked to be a manifest; null when one is not (a miss).
     *
     * @param  array<array-key, mixed>  $cached
     * @return array<string, PluginManifest>|null
     */
    private static function cachedManifests(array $cached): ?array
    {
        $manifests = [];
        try {
            foreach (array_keys($cached) as $pluginId) {
                if (! is_string($pluginId)) {
                    return null;
                }
                $entry = ArrayShape::object($cached, $pluginId);
                $manifest = [
                    'name' => ArrayShape::string($entry, 'name'),
                    'type' => ArrayShape::string($entry, 'type'),
                    'version' => ArrayShape::string($entry, 'version'),
                    'description' => ArrayShape::string($entry, 'description'),
                    'routes' => ArrayShape::stringList($entry, 'routes'),
                    'permissions' => ArrayShape::stringList($entry, 'permissions'),
                    'dependencies' => ArrayShape::stringList($entry, 'dependencies'),
                ];
                $id = ArrayShape::stringOrNull($entry, 'id');
                $class = ArrayShape::stringOrNull($entry, 'class');
                if ($id !== null) {
                    $manifest['id'] = $id;
                }
                if ($class !== null) {
                    $manifest['class'] = $class;
                }
                $manifests[$pluginId] = $manifest;
            }
        } catch (MalformedDataException) {
            return null;
        }

        return $manifests;
    }

    /**
     * Clear the plugin registry cache.
     */
    public function clearCache(): void
    {
        Cache::forget('plugin_registry_manifests');
        $this->discovered = false;
        $this->manifests = [];
        $this->plugins = [];
        $this->discoverPlugins();
    }
}
