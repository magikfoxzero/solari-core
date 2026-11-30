<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

use Illuminate\Support\Facades\Cache;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Plugin\StandaloneAppBase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

/**
 * StandaloneAppBase could not be used at all (PHPStan level 0, 2026-11-29):
 *  - clearCache(string $cacheKey) was a protected override of the public, parameterless
 *    PluginBase::clearCache(): PHP refuses that when it links the class ("Access level to
 *    ...::clearCache() must be public"), a fatal error on the first load of any subclass;
 *  - getActionPermissionMap() called str_after(), a helper removed in Laravel 6.
 *
 * Each test runs in its own process: before the fix, loading the class was a fatal error that
 * would have ended the whole PHPUnit run instead of failing this test.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class StandaloneAppBaseTest extends TestCase
{
    public function test_a_subclass_loads_and_maps_each_action_to_its_permission(): void
    {
        $app = $this->standaloneApp();

        $this->assertSame(['manage' => 'demo.manage', 'read' => 'demo.read'], $app->actionPermissionMap());
    }

    public function test_clear_all_cache_forgets_cached_data_and_plugin_clear_cache_stays_public(): void
    {
        $app = $this->standaloneApp();

        $this->assertSame('v1', $app->cached('data', fn () => 'v1'));
        $this->assertSame('v1', $app->cached('data', fn () => 'v2'), 'second read comes from the cache');

        $app->clearAllCache();
        $this->assertSame('v2', $app->cached('data', fn () => 'v2'), 'clearAllCache() forgot the data entry');

        $this->assertTrue((new \ReflectionMethod($app, 'clearCache'))->isPublic());
        $app->clearCache(); // PluginBase's: the plugin-config cache, no argument
        $this->assertTrue(Cache::has('plugin_demo-standalone_config'));
    }

    public function test_handle_api_request_checks_the_permission_of_the_action(): void
    {
        $app = $this->standaloneApp();

        $denied = $app->handleApiRequest($this->user(permissions: []), 'manage', []);
        $this->assertFalse($denied['success']);
        $this->assertSame('Permission denied for action: manage', $denied['error']);

        $allowed = $app->handleApiRequest($this->user(permissions: ['demo.manage']), 'manage', ['x' => 1]);
        $this->assertTrue($allowed['success']);
        // the request data carries the user's id and partition, read through the contract
        $this->assertSame(['x' => 1, 'action' => 'manage', 'user_id' => 'user-1', 'partition_id' => 'p-1'], $allowed['data']);
    }

    private function standaloneApp(): object
    {
        return new class extends StandaloneAppBase
        {
            protected $pluginId = 'demo-standalone';

            protected $pluginName = 'Demo Standalone';

            protected $permissions = ['demo.manage', 'demo.read'];

            public function getAppConfig(): array
            {
                return ['name' => 'demo'];
            }

            public function handleRequest(IdentityUserContract $user, array $requestData): array
            {
                return $requestData;
            }

            public function actionPermissionMap(): array
            {
                return $this->getActionPermissionMap();
            }

            public function cached(string $key, \Closure $provider): mixed
            {
                return $this->getCachedData($key, $provider);
            }
        };
    }

    /** A user that is not the Eloquent model: only the contract's methods answer. */
    private function user(array $permissions): IdentityUserContract
    {
        return new class($permissions) implements IdentityUserContract
        {
            public function __construct(private array $permissions) {}

            public function hasPermission(string $permission): bool { return in_array($permission, $this->permissions, true); }
            public function isPartitionAdmin(?string $partitionId = null): bool { return false; }
            public function authenticate(string $password): bool { return false; }
            public function getAuthPassword(): string { return ''; }
            public function partitions(): mixed { return null; }
            public function getAdminPartitionIds(): array { return []; }
            public function needsEmailVerification(): bool { return false; }
            public function getRecordId(): string { return 'user-1'; }
            public function getEmail(): ?string { return null; }
            public function getUsername(): string { return 'demo'; }
            public function getFirstName(): ?string { return null; }
            public function getLastName(): ?string { return null; }
            public function getDisplayName(): string { return 'demo'; }
            public function getPartitionId(): ?string { return 'p-1'; }
            public function isSystemUser(): bool { return false; }
            public function isActive(): bool { return true; }
            public function getCreatedAt(): ?\Carbon\CarbonInterface { return null; }
            public function getGroupIds(): array { return []; }
            public function load($relations): static { return $this; }
        };
    }
}
