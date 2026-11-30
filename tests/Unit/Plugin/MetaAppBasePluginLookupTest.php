<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Plugin\MetaAppBase;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Plugin\PluginInterface;
use NewSolari\Core\Services\PluginRegistry;
use Tests\TestCase;

/**
 * MetaAppBase looked its mini-apps up with $registry->getPlugin($id) in getIntegratedData(),
 * validateMetaEntityData() (createMetaEntity()) and getMetaEntityWithRelations(), a method
 * PluginRegistry has never had (it is get(); PHPStan level 2, 2026-11-29): an Error, which the
 * `catch (\Exception)` around one of them does not catch, on every call.
 */
class MetaAppBasePluginLookupTest extends TestCase
{
    public function test_get_meta_entity_with_relations_looks_each_mini_app_up_in_the_registry(): void
    {
        $mini = new class extends MiniAppBase
        {
            protected $pluginId = 'lookup-mini';

            public function getDataModel(): string
            {
                return BaseEntity::class;
            }

            public function getValidationRules(): array
            {
                return [];
            }
        };
        $registry = new class($mini) extends PluginRegistry
        {
            public array $asked = [];

            public function __construct(private PluginInterface $mini) {}

            public function get(string $pluginId): ?PluginInterface
            {
                $this->asked[] = $pluginId;

                return $pluginId === 'lookup-mini' ? $this->mini : null;
            }
        };
        $this->app->instance(PluginRegistry::class, $registry);

        $meta = new class extends MetaAppBase
        {
            protected $pluginId = 'lookup-meta';

            protected $miniAppDependencies = ['lookup-mini', 'not-installed'];

            public function getIntegrationRoutes(): array { return []; }
            protected function initializeIntegrationLogic() {}
            public function getContainerModel(): string { return BaseEntity::class; }
            public function getValidationRules(): array { return []; }
            public function getLinkableEntityTypes(): array { return []; }
            public function getTimelineDateFields(): array { return []; }
            public function getEntityVisualConfig(): array { return []; }
        };
        $entity = new class extends BaseEntity
        {
            protected $table = 'lookup_entities';
        };
        $entity->forceFill(['record_id' => 'meta-1', 'partition_id' => 'p-1']);

        $result = $meta->getMetaEntityWithRelations($entity, $this->systemUser());

        $this->assertSame(['lookup-mini', 'not-installed'], $registry->asked);
        $this->assertSame(['lookup-mini' => []], $result['relations'], 'a missing mini-app is skipped');
    }

    private function systemUser(): IdentityUserContract
    {
        return new class implements IdentityUserContract
        {
            public function hasPermission(string $permission): bool { return true; }
            public function isPartitionAdmin(?string $partitionId = null): bool { return true; }
            public function authenticate(string $password): bool { return false; }
            public function getAuthPassword(): string { return ''; }
            public function partitions(): mixed { return null; }
            public function getAdminPartitionIds(): array { return []; }
            public function needsEmailVerification(): bool { return false; }
            public function getRecordId(): string { return 'admin-1'; }
            public function getEmail(): ?string { return null; }
            public function getUsername(): string { return 'admin'; }
            public function getFirstName(): ?string { return null; }
            public function getLastName(): ?string { return null; }
            public function getDisplayName(): string { return 'admin'; }
            public function getPartitionId(): ?string { return 'p-1'; }
            public function isSystemUser(): bool { return true; }
            public function isActive(): bool { return true; }
            public function getCreatedAt(): ?\Carbon\CarbonInterface { return null; }
            public function getGroupIds(): array { return []; }
            public function load($relations): static { return $this; }
        };
    }
}
