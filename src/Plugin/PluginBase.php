<?php

namespace NewSolari\Core\Plugin;

use NewSolari\Core\Contracts\IdentityPartitionContract;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\Json;
use NewSolari\Core\Support\MalformedDataException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

abstract class PluginBase implements PluginInterface
{
    /**
     * Plugin metadata
     *
     * @var string
     */
    protected $pluginId = 'base-plugin';

    /**
     * @var string
     */
    protected $pluginName = 'Base Plugin';

    /**
     * @var string
     */
    protected $pluginType = 'base';

    /**
     * @var string
     */
    protected $version = '1.0.0';

    /**
     * @var string
     */
    protected $description = '';

    /**
     * @var string
     */
    protected $author = 'WebOS Team';

    /**
     * @var list<string>
     */
    protected $dependencies = [];

    /**
     * @var list<string>
     */
    protected $permissions = [];

    /**
     * @var list<string>
     */
    protected $routes = [];

    /**
     * @var array<string, list<string>>
     */
    protected $database = [
        'migrations' => [],
        'models' => [],
    ];

    /**
     * @var array<string, mixed>
     */
    protected $config = [];

    /**
     * @var bool
     */
    protected $isEnabled = true;

    /**
     * @var string
     */
    protected $cacheKey;

    /**
     * @var int
     */
    protected $cacheTTL = 3600; // 1 hour

    /**
     * PluginBase constructor
     */
    public function __construct()
    {
        // The metadata defaults ('base-plugin', ...) are the property defaults above; a plugin
        // overrides them by redeclaring the property.
        $this->cacheKey = 'plugin_'.$this->pluginId.'_config';
        $this->initializeConfig();
    }

    /**
     * The partition a new record is stored in. The server decides, never the client's data:
     *
     *  - in a request, the partition the authenticating middleware established for it
     *    (PartitionContext::validated(): the member's own or selected partition, checked; the
     *    partition a system user selected), whatever partition the data names. The data's
     *    partition_id was taken before (MiniAppBase::validateData(), MetaAppBase): from the
     *    client (storeWithPlugin() passed $request->all(), a FormRequest that validates
     *    partition_id passed it on), or the user's HOME partition that plugins put in, so a
     *    system user working in another partition stored records in their own;
     *  - without one (console, queue, a system user who selected no partition), $named - the
     *    partition a server-side caller names - under targetPartition()'s rule.
     */
    protected function storedPartition(IdentityUserContract $user, ?string $named): ?string
    {
        return PartitionContext::validated(request()) ?? $this->targetPartition($user, $named);
    }

    /**
     * $requested, the partition a caller names, else the user's home partition. Only a system user
     * works outside their home partition (AuthenticationMiddleware refuses anyone else's request
     * for another one), so another partition for anyone else is refused (403), not trusted.
     * blocknotes, tasks, folders, places, reference-materials, budgets, people, entities and news
     * override it with the same rule (their own message).
     */
    protected function targetPartition(IdentityUserContract $user, ?string $requested): ?string
    {
        $home = $user->getPartitionId();
        if ($requested === null || $requested === '' || $requested === $home) {
            return $home;
        }
        if (! $user->isSystemUser()) {
            throw new AccessDeniedHttpException('Permission denied: cannot create records in another partition');
        }

        return $requested;
    }

    /**
     * Initialize plugin configuration
     */
    protected function initializeConfig(): void
    {
        // Load from cache if available: a settings map; a value of any other shape (another
        // release's, another app's) is a miss and the defaults are cached again
        $cached = Cache::get($this->cacheKey);
        if (is_array($cached)) {
            try {
                $this->config = ArrayShape::asObject($cached, DataOrigin::Internal, $this->cacheKey);

                return;
            } catch (MalformedDataException) {
                // fall through: rebuilt below
            }
        }

        // Load default configuration
        $this->config = $this->getDefaultConfig();

        // Cache the configuration
        Cache::put($this->cacheKey, $this->config, $this->cacheTTL);
    }

    /**
     * Get default configuration
     *
     * @return array<string, mixed>
     */
    protected function getDefaultConfig(): array
    {
        return [
            'enabled' => $this->isEnabled,
            'permissions' => $this->permissions,
            'routes' => $this->routes,
            'database' => $this->database,
        ];
    }

    /**
     * Get the plugin ID
     */
    public function getId(): string
    {
        return $this->pluginId;
    }

    /**
     * Get the plugin name
     */
    public function getName(): string
    {
        return $this->pluginName;
    }

    /**
     * Get the plugin type
     */
    public function getType(): string
    {
        return $this->pluginType;
    }

    /**
     * Get the plugin version
     */
    public function getVersion(): string
    {
        return $this->version;
    }

    /**
     * Get plugin description
     */
    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * Get plugin dependencies
     *
     * @return list<string>
     */
    public function getDependencies(): array
    {
        return $this->dependencies;
    }

    /**
     * Get required permissions
     *
     * @return list<string>
     */
    public function getPermissions(): array
    {
        return $this->permissions;
    }

    /**
     * Get plugin routes
     *
     * @return list<string>
     */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    /**
     * Initialize the plugin
     */
    public function initialize(): bool
    {
        try {
            // Validate plugin configuration
            $this->validateConfiguration();

            // Register routes
            $this->registerRoutes();

            // Register permissions
            $this->registerPermissions();

            // Run database migrations if needed
            $this->runMigrations();

            Log::info('Plugin initialized: '.$this->getName());

            return true;
        } catch (\Exception $e) {
            Log::error('Plugin initialization failed: '.$this->getName().' - '.$e->getMessage());

            return false;
        }
    }

    /**
     * Check if plugin is enabled
     */
    public function isEnabled(): bool
    {
        return $this->isEnabled;
    }

    /**
     * Get plugin configuration
     *
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * Validate plugin configuration
     *
     * @throws \Exception
     */
    protected function validateConfiguration(): void
    {
        if (empty($this->pluginId)) {
            throw new \Exception('Plugin ID is required');
        }

        if (empty($this->pluginName)) {
            throw new \Exception('Plugin name is required');
        }

        if (empty($this->pluginType) || ! in_array($this->pluginType, ['mini-app', 'meta-app', 'standalone'])) {
            throw new \Exception('Invalid plugin type');
        }

        if (empty($this->version)) {
            throw new \Exception('Plugin version is required');
        }
    }

    /**
     * Register plugin routes
     */
    protected function registerRoutes(): void
    {
        // This will be implemented by the plugin manager
    }

    /**
     * Register plugin permissions
     */
    protected function registerPermissions(): void
    {
        // This will be implemented by the plugin manager
    }

    /**
     * Run database migrations
     */
    protected function runMigrations(): void
    {
        // This will be implemented by the plugin manager
    }

    /**
     * Clear plugin cache
     */
    public function clearCache(): void
    {
        Cache::forget($this->cacheKey);
        $this->initializeConfig();
    }

    /**
     * Check if user has permission for this plugin
     */
    public function checkUserPermission(IdentityUserContract $user, string $permission): bool
    {
        if ($user->isSystemUser()) {
            return true;
        }

        // Partition admins bypass permission checks in their own partition
        // (mirrors CheckPermission middleware Tier 2 behavior).
        // Note: isPartitionAdmin() without args defaults to the user's home partition.
        // This is safe because multi-partition access is system-admin-only.
        if ($user->isPartitionAdmin()) {
            return true;
        }

        // Check if user has the specific permission
        return $user->hasPermission($permission);
    }

    /**
     * May the user read folder $folderId (a `?folder_id=` list filter)? The folders table, read
     * by name, with RecordAccess's row rules: system user; else a live (not deleted) folder of
     * the request's partition that they administer, own, that is public or shared with them
     * (under the folder morph class).
     *
     * This used the folders package's Folder model, which core and most module services do not
     * install: every mini-app's `GET /api/<app>?folder_id=...` outside the folders service
     * answered 500 `Class "NewSolari\Folders\Models\Folder" not found` (2026-11-29).
     */
    protected function canReadFolderRow(string $folderId, IdentityUserContract $user, ?string $partitionId): bool
    {
        if ($folderId === '') {
            return false;
        }

        try {
            $query = \Illuminate\Support\Facades\DB::table('folders')
                ->where('record_id', $folderId)
                ->where('deleted', false);
            if (! $user->isSystemUser()) {
                $query->where('partition_id', $partitionId);
            }
            $row = $query->first();
        } catch (\Illuminate\Database\QueryException) {
            return false; // no folders table in this database: no folder to filter by
        }

        return $row !== null && \NewSolari\Core\Security\RecordAccess::canReadRow($row, ['folder', 'folders'], $user);
    }

    /**
     * Check if current partition has access to this plugin
     */
    public function checkPartitionAccess(IdentityPartitionContract $partition): bool
    {
        // By default, all partitions have access
        // Can be overridden by specific plugins
        return true;
    }

    /**
     * Get plugin manifest data
     *
     * @return array{id: string, name: string, type: string, version: string, description: string, author: string, dependencies: list<string>, permissions: list<string>, routes: list<string>, database: array<string, list<string>>, enabled: bool}
     */
    public function getManifest(): array
    {
        return [
            'id' => $this->getId(),
            'name' => $this->getName(),
            'type' => $this->getType(),
            'version' => $this->getVersion(),
            'description' => $this->description,
            'author' => $this->author,
            'dependencies' => $this->getDependencies(),
            'permissions' => $this->getPermissions(),
            'routes' => $this->getRoutes(),
            'database' => $this->database,
            'enabled' => $this->isEnabled(),
        ];
    }

    /**
     * Load plugin from manifest file
     *
     * @return array<string, mixed>
     * @throws \Exception
     */
    protected function loadManifest(string $manifestPath): array
    {
        if (! File::exists($manifestPath)) {
            throw new \Exception('Plugin manifest file not found: '.$manifestPath);
        }

        // a JSON object (invalid JSON, or a list or scalar - which json_last_error() let through
        // as the "manifest" - is a MalformedDataException naming it, our file: a logged 500)
        return Json::decodeObject(File::get($manifestPath), DataOrigin::Internal);
    }
}
