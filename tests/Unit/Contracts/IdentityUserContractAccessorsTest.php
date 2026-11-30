<?php

namespace NewSolari\Core\Tests\Unit\Contracts;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\Models\RecordShare;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Plugin\PluginBase;
use Tests\TestCase;

/**
 * Core read the user as `$user->record_id`, `->partition_id`, `->is_system_user` through
 * IdentityUserContract, which declares no properties (PHPStan: ~2,100 such reads, 2026-11-29).
 * On the Eloquent model those are attributes; on any other implementer (this double, a DTO from a
 * service call: docs/KNOWN_ISSUES/.COMPLETED/R7-MED-003.md) every read was null, so access
 * checks compared ids and partitions with null. These checks now use the contract's accessors.
 */
class IdentityUserContractAccessorsTest extends TestCase
{
    public function test_a_share_matches_the_user_by_the_contract_id(): void
    {
        $share = new RecordShare(['shared_with_user_id' => 'user-1', 'permission' => 'read']);
        $share->deleted = false;

        $this->assertTrue($share->canUserAccess($this->user(), 'view'), 'the recipient may view');
        $this->assertFalse($share->canUserAccess($this->user(id: 'user-2'), 'view'), 'someone else may not');
    }

    public function test_a_system_user_passes_the_plugin_permission_check(): void
    {
        $plugin = new class extends PluginBase
        {
            protected $pluginId = 'contract-test';
        };

        $this->assertTrue($plugin->checkUserPermission($this->user(system: true), 'anything.read'));
        $this->assertFalse($plugin->checkUserPermission($this->user(), 'anything.read'));
    }

    public function test_an_entity_without_creator_is_not_owned_by_whoever_asks(): void
    {
        $plugin = new class extends MiniAppBase
        {
            protected $pluginId = 'contract-test-mini';

            public function getDataModel(): string
            {
                return BaseEntity::class;
            }

            public function getValidationRules(): array
            {
                return [];
            }
        };
        $entity = new class extends BaseEntity
        {
            protected $table = 'contract_test_entities';
        };
        $entity->forceFill(['record_id' => 'rec-1', 'partition_id' => null, 'created_by' => null, 'is_public' => false]);

        // The property reads made this `null === null` twice over (same partition, and the
        // creator), so any user "owned" a record nobody created.
        $this->assertFalse($plugin->checkDataAccess($entity, $this->user(), 'read'));

        $entity->forceFill(['partition_id' => 'p-1', 'created_by' => 'user-1']);
        $this->assertTrue($plugin->checkDataAccess($entity, $this->user(), 'read'), 'the creator may read');
        $this->assertFalse($plugin->checkDataAccess($entity, $this->user(id: 'user-2'), 'read'), 'another member may not');
    }

    /** A user that is not the Eloquent model: only the contract's methods answer. */
    private function user(string $id = 'user-1', bool $system = false): IdentityUserContract
    {
        return new class($id, $system) implements IdentityUserContract
        {
            public function __construct(private string $id, private bool $system) {}

            public function hasPermission(string $permission): bool { return false; }
            public function isPartitionAdmin(?string $partitionId = null): bool { return false; }
            public function authenticate(string $password): bool { return false; }
            public function getAuthPassword(): string { return ''; }
            public function partitions(): mixed { return null; }
            public function getAdminPartitionIds(): array { return []; }
            public function needsEmailVerification(): bool { return false; }
            public function getRecordId(): string { return $this->id; }
            public function getEmail(): ?string { return null; }
            public function getUsername(): string { return $this->id; }
            public function getFirstName(): ?string { return null; }
            public function getLastName(): ?string { return null; }
            public function getDisplayName(): string { return $this->id; }
            public function getPartitionId(): ?string { return 'p-1'; }
            public function isSystemUser(): bool { return $this->system; }
            public function isActive(): bool { return true; }
            public function getCreatedAt(): ?\Carbon\CarbonInterface { return null; }
            public function getGroupIds(): array { return []; }
            public function load($relations): static { return $this; }
        };
    }
}
