<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

require_once __DIR__.'/../../Support/CapturesLogs.php';
require_once __DIR__.'/../../Support/ContractUser.php';

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Core\Tests\Support\ContractUser;
use Tests\TestCase;

/**
 * MiniAppBase's own record rule (checkDataAccess) and who may change a record's privacy
 * (canUserChangePrivacy), decision by decision, and the refusals' log lines (MUT8-CORE,
 * 2026-12-08: the rule's mutation survivors). A system user may do anything; anyone else only in
 * the record's partition, which a record without one is no one's; there the record partition's
 * admin and the record's owner may do anything, a public record is readable (only where the app
 * has public data), and a share grants what it grants (read is asked as 'view'). A refusal is
 * logged at debug with the plugin, the user, the record, the action and both partitions.
 */
class MiniAppAccessDecisionsTest extends TestCase
{
    use CapturesLogs;

    private const MISMATCH = 'Data access denied: partition mismatch';

    private const DENIED = 'Data access denied';

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureLogs();
    }

    public function test_a_system_user_may_do_anything_even_with_a_record_of_no_partition(): void
    {
        $system = new ContractUser('u-system', 'p-x', system: true);
        foreach (['read', 'update', 'delete'] as $action) {
            $this->assertTrue($this->plugin()->checkDataAccess($this->record(partition: null), $system, $action), $action);
            $this->assertTrue($this->plugin()->checkDataAccess($this->record(partition: 'p-b'), $system, $action), $action);
        }
        $this->assertTrue($this->plugin()->canUserChangePrivacy($this->record(partition: null), $system));
        $this->assertSame([], $this->capturedLogs);
    }

    public function test_a_record_of_no_partition_is_no_ones_not_even_its_creators(): void
    {
        $owner = new ContractUser('u-owner', 'p-a', adminOf: ['p-a']);
        $record = $this->record(partition: null, owner: 'u-owner', public: true);

        $this->assertFalse($this->plugin()->checkDataAccess($record, $owner, 'read'));
        $this->assertLoggedOnce('debug', self::MISMATCH, [
            'plugin' => 'probe-mini-app',
            'user_id' => 'u-owner',
            'entity_id' => 'rec-1',
            'action' => 'read',
            'user_partition' => 'p-a',
            'entity_partition' => null,
        ]);
        $this->assertNotLogged(self::DENIED);
        $this->assertFalse($this->plugin()->canUserChangePrivacy($record, $owner));
    }

    public function test_another_partitions_record_is_refused_to_its_owner_and_to_its_partitions_admin(): void
    {
        // home p-a; administers p-b; created the p-b record
        $user = new ContractUser('u-owner', 'p-a', adminOf: ['p-b']);
        $record = $this->record(partition: 'p-b', owner: 'u-owner', public: true);

        $this->assertFalse($this->plugin()->checkDataAccess($record, $user, 'update'));
        $this->assertLoggedOnce('debug', self::MISMATCH, [
            'action' => 'update',
            'user_partition' => 'p-a',
            'entity_partition' => 'p-b',
        ]);
        $this->assertFalse($this->plugin()->canUserChangePrivacy($record, $user));
    }

    public function test_the_admin_of_the_records_partition_may_and_is_asked_about_that_partition(): void
    {
        $admin = new ContractUser('u-admin', 'p-a', adminOf: ['p-a']);
        $record = $this->record(partition: 'p-a', owner: 'u-other');

        $this->assertTrue($this->plugin()->checkDataAccess($record, $admin, 'delete'));
        $this->assertSame(['p-a'], $admin->adminAsked);
        $this->assertTrue($this->plugin()->canUserChangePrivacy($record, $admin));
        $this->assertSame([], $this->capturedLogs);
    }

    public function test_the_owner_may_do_anything_with_their_record(): void
    {
        $owner = new ContractUser('u-owner', 'p-a');
        $record = $this->record(partition: 'p-a', owner: 'u-owner');

        foreach (['read', 'update', 'delete'] as $action) {
            $this->assertTrue($this->plugin()->checkDataAccess($record, $owner, $action), $action);
        }
        $this->assertTrue($this->plugin()->canUserChangePrivacy($record, $owner));
        $this->assertSame([], $this->capturedLogs);
    }

    public function test_a_public_record_is_readable_by_a_member_and_nothing_more(): void
    {
        $member = new ContractUser('u-member', 'p-a');
        $record = $this->record(partition: 'p-a', owner: 'u-other', public: true);

        $this->assertTrue($this->plugin()->checkDataAccess($record, $member, 'read'));
        $this->assertSame([], $record->shareAsked, 'public answers before any share is asked');
        $this->assertFalse($this->plugin()->checkDataAccess($record, $member, 'update'));
        $this->assertSame(['update'], $record->shareAsked);
        $this->assertLoggedOnce('debug', self::DENIED, ['action' => 'update', 'is_public' => true]);
        $this->assertFalse($this->plugin()->canUserChangePrivacy($record, $member));
    }

    public function test_public_grants_nothing_in_an_app_without_public_data(): void
    {
        $member = new ContractUser('u-member', 'p-a');
        $record = $this->record(partition: 'p-a', owner: 'u-other', public: true);
        $plugin = $this->plugin();
        $plugin->setSupportsPublicData(false);

        $this->assertFalse($plugin->checkDataAccess($record, $member, 'read'));
        $this->assertSame(['view'], $record->shareAsked);
    }

    public function test_a_share_grants_what_it_grants_and_a_read_asks_for_view(): void
    {
        $member = new ContractUser('u-member', 'p-a');
        $record = $this->record(partition: 'p-a', owner: 'u-other');
        $record->shareAnswer = true;

        $this->assertTrue($this->plugin()->checkDataAccess($record, $member, 'read'));
        $this->assertTrue($this->plugin()->checkDataAccess($record, $member, 'update'));
        $this->assertTrue($this->plugin()->checkDataAccess($record, $member, 'delete'));
        $this->assertSame(['view', 'update', 'delete'], $record->shareAsked);
        $this->assertSame([], $this->capturedLogs);
        $this->assertFalse($this->plugin()->canUserChangePrivacy($record, $member), 'a share does not let them change privacy');
    }

    public function test_a_refusal_is_logged_with_who_what_and_where(): void
    {
        $member = new ContractUser('u-member', 'p-a');
        $record = $this->record(partition: 'p-a', owner: 'u-other');

        $this->assertFalse($this->plugin()->checkDataAccess($record, $member, 'delete'));
        $this->assertSame(['delete'], $record->shareAsked);
        $this->assertLoggedOnce('debug', self::DENIED, [
            'plugin' => 'probe-mini-app',
            'user_id' => 'u-member',
            'entity_id' => 'rec-1',
            'action' => 'delete',
            'is_public' => false,
            'user_partition' => 'p-a',
            'entity_partition' => 'p-a',
        ]);
        $this->assertNotLogged(self::MISMATCH);
    }

    public function test_a_record_without_a_share_rule_is_refused_to_a_member(): void
    {
        $member = new ContractUser('u-member', 'p-a');
        $record = new PlainProbeRecord;
        $record->forceFill(['record_id' => 'rec-2', 'partition_id' => 'p-a', 'created_by' => 'u-other', 'is_public' => false]);

        $this->assertFalse($this->plugin()->checkDataAccess($record, $member, 'read'));
        $this->assertLoggedOnce('debug', self::DENIED, ['entity_id' => 'rec-2', 'action' => 'read']);
    }

    public function test_the_default_action_is_read(): void
    {
        $member = new ContractUser('u-member', 'p-a');
        $record = $this->record(partition: 'p-a', owner: 'u-other', public: true);

        $this->assertTrue($this->plugin()->checkDataAccess($record, $member));
    }

    private function record(?string $partition, ?string $owner = null, bool $public = false): ShareProbeRecord
    {
        $record = new ShareProbeRecord;
        $record->forceFill(['record_id' => 'rec-1', 'partition_id' => $partition, 'created_by' => $owner, 'is_public' => $public]);

        return $record;
    }

    private function plugin(): MiniAppBase
    {
        return new class extends MiniAppBase
        {
            protected $pluginId = 'probe-mini-app';

            protected $pluginName = 'Probes';

            public function getDataModel(): string
            {
                return ShareProbeRecord::class;
            }

            public function getValidationRules(): array
            {
                return [];
            }
        };
    }
}

/** A record whose share rule answers what the test sets, and records each action it was asked. */
class ShareProbeRecord extends BaseEntity
{
    protected $table = 'share_probe_records';

    public bool $shareAnswer = false;

    /** @var list<string> */
    public array $shareAsked = [];

    public function userHasShareAccess(IdentityUserContract $user, string $action = 'view'): bool
    {
        $this->shareAsked[] = $action;

        return $this->shareAnswer;
    }
}

/** A record kind that cannot be shared (no userHasShareAccess()). */
class PlainProbeRecord extends BaseEntity
{
    protected $table = 'plain_probe_records';
}
