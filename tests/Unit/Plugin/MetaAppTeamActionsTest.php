<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Core\Plugin\MetaAppBase;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A meta-app team (an override of MetaAppBase::isUserInMetaAppTeam) reads and updates a record of
 * its partition, and never deletes it: checkDataAccess() asks the hook for MetaAppBase::TEAM_ACTIONS
 * (read, update) only. It asked for every action, so a team member could delete the owner's
 * record (AUTHZ, 2026-11-30: tla/authz MCLatentMetaTeamDelete, now MCDefectMetaTeamDelete; latent,
 * no meta-app overrides the hook). MCWhatIfMetaTeam shows read and update with the largest team
 * keep every property.
 */
class MetaAppTeamActionsTest extends TestCase
{
    use RefreshDatabase;

    private function meta(bool $everyoneIsInTheTeam): MetaAppBase
    {
        return new class($everyoneIsInTheTeam) extends MetaAppBase
        {
            protected $pluginId = 'team-meta';

            public function __construct(private bool $team)
            {
                parent::__construct();
            }

            protected function isUserInMetaAppTeam(\NewSolari\Core\Entity\BaseEntity $entity, \NewSolari\Core\Contracts\IdentityUserContract $user): bool
            {
                return $this->team;
            }

            public function getIntegrationRoutes(): array { return []; }
            protected function initializeIntegrationLogic() {}
            public function getContainerModel(): string { return Group::class; }
            public function getValidationRules(): array { return []; }
            public function getLinkableEntityTypes(): array { return []; }
            public function getTimelineDateFields(): array { return []; }
            public function getEntityVisualConfig(): array { return []; }
        };
    }

    /** @return array{0: Group, 1: IdentityUser} a private record of the partition, and a member who neither owns nor administers it */
    private function world(): array
    {
        IdentityPartition::create(['record_id' => 'team-partition', 'name' => 'Team']);
        $member = IdentityUser::create([
            'record_id' => 'team-member', 'partition_id' => 'team-partition', 'username' => 'teammember',
            'email' => 'teammember@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $member->partitions()->attach('team-partition');
        $record = new Group(['record_id' => 'team-record', 'name' => 'Owned by someone else', 'partition_id' => 'team-partition', 'is_active' => true]);
        $record->setAttribute('created_by', 'team-owner');
        $record->setAttribute('is_public', false);

        return [$record, $member];
    }

    #[Test]
    public function test_the_team_reads_and_updates_but_never_deletes(): void
    {
        [$record, $member] = $this->world();
        $meta = $this->meta(true);

        $this->assertTrue($meta->checkDataAccess($record, $member, 'read'));
        $this->assertTrue($meta->checkDataAccess($record, $member, 'update'));
        $this->assertFalse($meta->checkDataAccess($record, $member, 'delete'));
        $this->assertFalse($meta->canUserChangePrivacy($record, $member));
        $this->assertSame(['read', 'update'], MetaAppBase::TEAM_ACTIONS);
    }

    #[Test]
    public function test_without_a_team_the_member_gets_nothing(): void
    {
        [$record, $member] = $this->world();
        $meta = $this->meta(false);

        foreach (['read', 'update', 'delete'] as $action) {
            $this->assertFalse($meta->checkDataAccess($record, $member, $action), $action);
        }
    }

    #[Test]
    public function test_a_team_stays_in_its_partition(): void
    {
        [$record, $member] = $this->world();
        $record->setAttribute('partition_id', 'another-partition');

        foreach (['read', 'update', 'delete'] as $action) {
            $this->assertFalse($this->meta(true)->checkDataAccess($record, $member, $action), $action);
        }
    }
}
