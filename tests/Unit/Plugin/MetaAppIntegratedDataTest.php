<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Core\Plugin\MetaAppBase;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Plugin\PluginInterface;
use NewSolari\Core\Services\PluginRegistry;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * MetaAppBase::getIntegratedData() accepted a requested mini-app only when
 * `isset($this->miniAppDependencies[$miniAppId])`, but miniAppDependencies is a list of plugin
 * ids (['people-mini-app', ...], as validateMetaEntityData() and getMetaEntityWithRelations()
 * read it): the ids are its values, not its keys. Every request was "Invalid mini-app
 * requested" and the result was always empty. Found typing the property (list<string>).
 */
class MetaAppIntegratedDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_declared_mini_app_is_queried_and_an_undeclared_one_is_not(): void
    {
        IdentityPartition::create(['record_id' => 'integrated-partition', 'name' => 'Integrated']);
        $admin = IdentityUser::create([
            'record_id' => 'integrated-admin',
            'partition_id' => 'integrated-partition',
            'username' => 'integratedadmin',
            'email' => 'integratedadmin@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $admin->setSystemUser(true);
        // a record of the admin's partition: a mini-app lists the partition its user works in
        // (the home partition here, no request), system users included since 2026-11-30 - the
        // data model was IdentityPartition, whose table has no partition_id
        Group::create(['record_id' => 'integrated-group', 'name' => 'Integrated', 'partition_id' => 'integrated-partition', 'is_active' => true]);

        $mini = new class extends MiniAppBase
        {
            protected $pluginId = 'integrated-mini';

            public function getDataModel(): string
            {
                return Group::class;
            }

            public function getValidationRules(): array
            {
                return [];
            }
        };
        $registry = new class($mini) extends PluginRegistry
        {
            /** @var list<string> */
            public array $asked = [];

            public function __construct(private PluginInterface $mini) {}

            public function get(string $pluginId): ?PluginInterface
            {
                $this->asked[] = $pluginId;

                return $pluginId === 'integrated-mini' ? $this->mini : null;
            }
        };
        $this->app->instance(PluginRegistry::class, $registry);
        $this->app->instance('plugin.manager', $registry);

        $meta = new class extends MetaAppBase
        {
            protected $pluginId = 'integrated-meta';

            protected $miniAppDependencies = ['integrated-mini'];

            public function getIntegrationRoutes(): array { return []; }
            protected function initializeIntegrationLogic() {}
            public function getContainerModel(): string { return IdentityPartition::class; }
            public function getValidationRules(): array { return []; }
            public function getLinkableEntityTypes(): array { return []; }
            public function getTimelineDateFields(): array { return []; }
            public function getEntityVisualConfig(): array { return []; }
        };

        $result = $meta->getIntegratedData($admin, [
            'integrated-mini' => ['filters' => [], 'limit' => 10],
            'not-a-dependency' => ['filters' => []],
        ]);

        $this->assertSame(['integrated-mini'], $registry->asked, 'only the declared dependency is looked up');
        $this->assertSame(['integrated-mini'], array_keys($result));
        $this->assertCount(1, $result['integrated-mini']);
    }
}
