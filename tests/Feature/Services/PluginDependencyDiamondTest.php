<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Services\PluginRegistry;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Services\PartitionAppService;
use Tests\TestCase;

/**
 * Two dependencies that share one (a diamond: top -> left -> floor, top -> right -> floor) are no
 * cycle (PluginRegistry::resolveDependencyChain(); found by MUT8-ID, whose failing test this is, fixed
 * by MUT8-CORE, 2026-12-08). The walk passed ONE $visited list through every branch and never took a
 * finished dependency off it, so the second branch met floor again and the chain threw "Circular
 * dependency detected: top -> left -> floor -> right -> floor": the app could not be enabled
 * (PartitionAppService::enable() threw it; bulkUpdate() answered "This app could not be changed").
 *
 *  - the chain lists every dependency once, each after its own dependencies;
 *  - enabling the top app enables the four;
 *  - a real cycle is still refused, and its message names the cycle's path.
 */
class PluginDependencyDiamondTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_dependency_two_branches_share_is_in_the_chain_once_and_before_them(): void
    {
        $registry = $this->registry();

        $this->assertSame(['floor', 'left', 'right'], $registry->resolveDependencyChain('top'));
        $this->assertSame(['floor'], $registry->resolveDependencyChain('left'));
        $this->assertSame([], $registry->resolveDependencyChain('floor'));

        $visited = [];
        $registry->resolveDependencyChain('top', $visited);
        $this->assertSame([], $visited, 'the path is empty again when the walk ends');
    }

    public function test_an_app_whose_dependencies_share_one_can_be_enabled(): void
    {
        IdentityPartition::create(['record_id' => 'partition-padd', 'name' => 'Diamond Dependency', 'is_active' => true]);
        $user = IdentityUser::create(['partition_id' => 'partition-padd', 'username' => 'padd_admin', 'email' => 'padd_admin@example.test',
            'password_hash' => 'Diamond-Dependency-1!', 'is_active' => true]);
        $service = new PartitionAppService($this->registry());
        foreach (['floor', 'left', 'right', 'top'] as $pluginId) {
            DB::table('partition_apps')->insert(['id' => 'padd-'.$pluginId, 'partition_id' => 'partition-padd', 'plugin_id' => $pluginId, 'is_enabled' => false]);
        }

        $service->enable('partition-padd', 'top', $user);

        $this->assertSame([1, 1, 1, 1], DB::table('partition_apps')->where('partition_id', 'partition-padd')->orderBy('plugin_id')
            ->pluck('is_enabled')->map(fn ($enabled): int => (int) $enabled)->all());
    }

    public function test_a_real_cycle_is_still_refused_with_its_path(): void
    {
        $registry = new DiamondProbeRegistry([
            'a' => $this->manifest(['b']), 'b' => $this->manifest(['c']), 'c' => $this->manifest(['a']),
            'd' => $this->manifest(['d']),
        ]);

        foreach ([['a', 'Circular dependency detected: a -> b -> c -> a'], ['d', 'Circular dependency detected: d -> d']] as [$top, $message]) {
            try {
                $registry->resolveDependencyChain($top);
                $this->fail("no cycle reported for {$top}");
            } catch (\RuntimeException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    private function registry(): DiamondProbeRegistry
    {
        return new DiamondProbeRegistry([
            'floor' => $this->manifest([]), 'left' => $this->manifest(['floor']), 'right' => $this->manifest(['floor']),
            'top' => $this->manifest(['left', 'right']),
        ]);
    }

    /**
     * @param  list<string>  $dependencies
     * @return array<string, mixed>
     */
    private function manifest(array $dependencies): array
    {
        return ['name' => 'App', 'type' => 'mini-app', 'version' => '1.0.0', 'description' => '',
            'routes' => [], 'permissions' => [], 'dependencies' => $dependencies];
    }
}

/** A registry of the given manifests only (no plugin discovery). */
class DiamondProbeRegistry extends PluginRegistry
{
    /** @param array<string, array<string, mixed>> $manifests */
    public function __construct(array $manifests)
    {
        $this->manifests = $manifests;
        $this->discovered = true;
    }
}
