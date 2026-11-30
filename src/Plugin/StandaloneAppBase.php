<?php

namespace NewSolari\Core\Plugin;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\MalformedDataException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

abstract class StandaloneAppBase extends PluginBase
{
    /**
     * StandaloneAppBase constructor
     */
    public function __construct()
    {
        parent::__construct();
        $this->pluginType = 'standalone';
    }

    /**
     * Get standalone app configuration
     *
     * @return array<string, mixed>
     */
    abstract public function getAppConfig(): array;

    /**
     * Handle app request
     *
     * @param  array<string, mixed>  $requestData
     * @return array<string, mixed>
     */
    abstract public function handleRequest(IdentityUserContract $user, array $requestData): array;

    /**
     * Get frontend configuration
     *
     * @return array<string, mixed>
     */
    public function getFrontendConfig(IdentityUserContract $user): array
    {
        $config = $this->getAppConfig();

        // Apply user-specific configuration
        $userConfig = $this->getUserConfig($user);
        $config = array_merge($config, $userConfig);

        // Apply permission-based configuration
        $config = $this->applyPermissionConfig($config, $user);

        return $config;
    }

    /**
     * Get user-specific configuration
     *
     * @return array<string, mixed>
     */
    protected function getUserConfig(IdentityUserContract $user): array
    {
        $cacheKey = 'standalone_app_'.$this->getId().'_user_'.$user->getRecordId().'_config';

        // Try to get from cache: a settings map; any other value (another release's) is a miss
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            try {
                return ArrayShape::asObject($cached, DataOrigin::Internal, $cacheKey);
            } catch (MalformedDataException) {
                // rebuilt below
            }
        }

        // Get default user config
        $userConfig = $this->getDefaultUserConfig($user);

        // Cache for 1 hour
        Cache::put($cacheKey, $userConfig, 3600);

        return $userConfig;
    }

    /**
     * Get default user configuration
     *
     * @return array{user_id: string, partition_id: string|null, username: string, is_admin: bool}
     */
    protected function getDefaultUserConfig(IdentityUserContract $user): array
    {
        return [
            'user_id' => $user->getRecordId(),
            'partition_id' => $user->getPartitionId(),
            'username' => $user->getUsername(),
            'is_admin' => $user->isSystemUser() || $user->isPartitionAdmin($user->getPartitionId()),
        ];
    }

    /**
     * Apply permission-based configuration
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    protected function applyPermissionConfig(array $config, IdentityUserContract $user): array
    {
        $permissions = $this->getPermissions();

        // permissions: permission => granted. permission_settings: permission => a settings map,
        // merged into the config for each of the plugin's permissions (as before, whether or not
        // the user holds it); a value that is not a map is skipped, and only named settings merge
        $granted = is_array($config['permissions'] ?? null) ? $config['permissions'] : [];
        $settings = is_array($config['permission_settings'] ?? null) ? $config['permission_settings'] : [];
        foreach ($permissions as $permission) {
            $granted[$permission] = $user->hasPermission($permission);
            $config['permissions'] = $granted;

            // Apply permission-based settings
            $extra = $settings[$permission] ?? null;
            if (is_array($extra)) {
                foreach ($extra as $key => $value) {
                    if (is_string($key)) {
                        $config[$key] = $value;
                    }
                }
            }
        }

        return $config;
    }

    /**
     * Handle API request with authentication and permission checking
     *
     * @param  array<string, mixed>  $data
     * @return array{success: true, data: array<string, mixed>}|array{success: false, error: string}
     * @throws \Exception
     */
    public function handleApiRequest(IdentityUserContract $user, string $action, array $data): array
    {
        try {
            // Check if action requires specific permission
            $requiredPermission = $this->getRequiredPermissionForAction($action);

            if ($requiredPermission && ! $this->checkUserPermission($user, $requiredPermission)) {
                throw new \Exception('Permission denied for action: '.$action);
            }

            // Handle the request
            $result = $this->handleRequest($user, array_merge($data, [
                'action' => $action,
                'user_id' => $user->getRecordId(),
                'partition_id' => $user->getPartitionId(),
            ]));

            Log::info('Standalone app request handled', [
                'app' => $this->getId(),
                'action' => $action,
                'user_id' => $user->getRecordId(),
                'success' => true,
            ]);

            return [
                'success' => true,
                'data' => $result,
            ];

        } catch (\Exception $e) {
            Log::error('Standalone app request failed', [
                'app' => $this->getId(),
                'action' => $action,
                'user_id' => $user->getRecordId(),
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Get required permission for action
     */
    protected function getRequiredPermissionForAction(string $action): ?string
    {
        $permissionMap = $this->getActionPermissionMap();

        return $permissionMap[$action] ?? null;
    }

    /**
     * Get action to permission mapping
     *
     * @return array<string, string>
     */
    protected function getActionPermissionMap(): array
    {
        $permissions = $this->getPermissions();
        $permissionMap = [];

        foreach ($permissions as $permission) {
            // Convert permission to action (e.g., "app.manage" -> "manage"). Was str_after(),
            // a helper removed in Laravel 6: any call here was a fatal "undefined function".
            $action = Str::after($permission, '.');
            $permissionMap[$action] = $permission;
        }

        return $permissionMap;
    }

    /**
     * Get cached data for standalone app
     *
     * @return mixed
     */
    protected function getCachedData(string $cacheKey, \Closure $dataProvider, int $ttl = 3600)
    {
        $fullCacheKey = 'standalone_'.$this->getId().'_'.$cacheKey;

        // Try to get from cache
        if (Cache::has($fullCacheKey)) {
            return Cache::get($fullCacheKey);
        }

        // Get data from provider
        $data = $dataProvider();

        // Cache the data
        Cache::put($fullCacheKey, $data, $ttl);

        return $data;
    }

    /**
     * Forget one getCachedData() entry.
     *
     * Was clearCache(string $cacheKey): a protected override of the public, parameterless
     * PluginBase::clearCache(), which PHP refuses when it links the class (fatal "Access level
     * ... must be public"), so no subclass of StandaloneAppBase could be loaded at all.
     * PluginBase::clearCache() (the plugin-config cache) is now inherited unchanged.
     */
    protected function clearCachedData(string $cacheKey): void
    {
        $fullCacheKey = 'standalone_'.$this->getId().'_'.$cacheKey;
        Cache::forget($fullCacheKey);
    }

    /**
     * Clear all cache for this standalone app
     */
    public function clearAllCache(): void
    {
        // This would require a more sophisticated cache clearing mechanism
        // For now, we'll just clear the main cache keys we know about
        $this->clearCachedData('config');
        $this->clearCachedData('user_config');
        $this->clearCachedData('data');
    }

    /**
     * Get external service configuration
     *
     * @return array<string, mixed>
     */
    protected function getExternalServiceConfig(): array
    {
        // This can be overridden by standalone apps that integrate with external services
        return [];
    }

    /**
     * Handle external service request
     *
     * @param  array<string, mixed>  $requestData
     * @return array<string, mixed>
     */
    protected function handleExternalServiceRequest(string $service, array $requestData): array
    {
        // This can be implemented by standalone apps that need external service integration
        return [
            'success' => false,
            'error' => 'External service not implemented',
        ];
    }

    /**
     * Get app health status
     *
     * @return array{status: string, app_id: string, app_name: string, version: string, timestamp: string}
     */
    public function getHealthStatus(): array
    {
        return [
            'status' => 'healthy',
            'app_id' => $this->getId(),
            'app_name' => $this->getName(),
            'version' => $this->getVersion(),
            'timestamp' => now()->toDateTimeString(),
        ];
    }

    /**
     * Get app metrics
     *
     * @return array{app_id: string, requests_handled: int, cache_hits: int, errors: int}
     */
    public function getMetrics(): array
    {
        return [
            'app_id' => $this->getId(),
            'requests_handled' => 0, // Would need to be tracked
            'cache_hits' => 0,      // Would need to be tracked
            'errors' => 0,           // Would need to be tracked
        ];
    }
}
