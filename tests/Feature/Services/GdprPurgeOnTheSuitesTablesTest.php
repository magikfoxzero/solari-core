<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Support/BuildsRows.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Services\GdprPurgeResult;
use NewSolari\Core\Tests\Support\BuildsRows;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The GDPR purges on the suite's real tables (every module's migrations, SQLite and MySQL; webos/config/archive.php
 * as configured), C-GDPR 2026-12-22: the cases the reviews found (REVIEW-CORE2's probes A-H, W8A CORE-GDPR's
 * keys), each red before the fix.
 */
class GdprPurgeOnTheSuitesTablesTest extends TestCase
{
    use BuildsRows;
    use RefreshDatabase;

    /** @return array{bool, int, int, int, string} */
    private static function answer(GdprPurgeResult $result): array
    {
        return [$result->success, $result->mainDeleted, $result->archiveDeleted, $result->cascadeDeleted, $result->message];
    }

    /** @return list<string> */
    private static function ids(string $table): array
    {
        $key = str_ends_with($table, '_archive') ? 'original_record_id' : 'record_id';

        return DB::table($table)->orderBy($key)->pluck($key)->all();
    }

    /**
     * Probe C (REVIEW-CORE2 MEDIUM-1): a user's event plan, its seat plan, table and assignment, an archived table of
     * the plan, an archived assignment of the live table and one of the archived table: all go (they answered
     * success with seat_tables_archive and seat_assignments_archive left, guests' names and e-mails in them).
     */
    #[Test]
    public function test_a_users_purge_takes_the_seats_of_the_users_event_plan_at_every_level(): void
    {
        $this->buildRow('event_plans', ['record_id' => 'ep1', 'created_by' => 'u1']);
        $this->buildRow('seat_plans', ['record_id' => 'sp1', 'event_plan_id' => 'ep1']);
        $this->buildRow('seat_tables', ['record_id' => 'st1', 'seat_plan_id' => 'sp1']);
        $this->buildRow('seat_assignments', ['record_id' => 'sa1', 'seat_table_id' => 'st1', 'guest_name' => 'Bob']);
        $this->buildRow('seat_tables_archive', ['original_record_id' => 'st0', 'seat_plan_id' => 'sp1']);
        $this->buildRow('seat_assignments_archive', ['original_record_id' => 'sa0', 'seat_table_id' => 'st1', 'guest_email' => 'alice@example.com']);
        $this->buildRow('seat_assignments_archive', ['original_record_id' => 'sa00', 'seat_table_id' => 'st0', 'guest_email' => 'carol@example.com']);

        $result = app(ArchiveService::class)->gdprPurgeByUser('u1');

        $this->assertSame([true, 1, 0, 6, 'GDPR purge by user completed successfully'], self::answer($result));
        $this->assertSame([[], [], [], []], array_map(self::ids(...), ['seat_plans', 'seat_tables', 'seat_tables_archive', 'seat_assignments_archive']));
    }

    /** Probe H2 (REVIEW-CORE2 MEDIUM-2): the user's archived person's archived address (made by another user) goes. */
    #[Test]
    public function test_a_users_purge_takes_the_archived_details_of_the_users_archived_person(): void
    {
        $this->buildRow('people_archive', ['original_record_id' => 'rc-p9', 'created_by' => 'rc-u1']);
        $this->buildRow('person_addresses_archive', ['original_record_id' => 'rc-a9', 'person_id' => 'rc-p9', 'created_by' => 'rc-u2']);

        $result = app(ArchiveService::class)->gdprPurgeByUser('rc-u1');

        $this->assertSame([true, 0, 1, 1, 'GDPR purge by user completed successfully'], self::answer($result));
        $this->assertSame([], self::ids('person_addresses_archive'));
    }

    /**
     * Probe G (REVIEW-CORE2 MEDIUM-3; the owner, 2026-12-21: "Erasing a rooms creator should anonymize those rooms"):
     * the creator's room that another user belongs to stays, no longer naming its creator, with the other member's
     * message and membership; the creator's own message and membership go. A room only its creator belongs to goes
     * with its messages. (It answered success with the room, both messages and both memberships gone: cascade 4.)
     */
    #[Test]
    public function test_a_room_creators_purge_keeps_a_room_another_user_belongs_to_anonymized(): void
    {
        $this->buildRow('chat_rooms', ['record_id' => 'rc-r1', 'created_by' => 'rc-u1', 'updated_by' => 'rc-u1']);
        $this->buildRow('chat_rooms', ['record_id' => 'rc-r2', 'created_by' => 'rc-u1']);
        foreach ([['rc-m1', 'rc-r1', 'rc-u1'], ['rc-m2', 'rc-r1', 'rc-u2'], ['rc-m3', 'rc-r2', 'rc-u1']] as [$id, $room, $user]) {
            $this->buildRow('chat_room_members', ['record_id' => $id, 'room_id' => $room, 'user_id' => $user]);
        }
        foreach ([['rc-c1', 'rc-r1', 'rc-u1'], ['rc-c2', 'rc-r1', 'rc-u2'], ['rc-c3', 'rc-r2', 'rc-u1']] as [$id, $room, $user]) {
            $this->buildRow('chat_messages', ['record_id' => $id, 'room_id' => $room, 'user_id' => $user, 'created_by' => $user]);
        }

        $result = app(ArchiveService::class)->gdprPurgeByUser('rc-u1');

        // rc-r1: rc-c1, rc-m1; rc-r2 (deleted): rc-c3, rc-m3
        $this->assertSame([true, 1, 0, 4, 'GDPR purge by user completed successfully'], self::answer($result));
        $this->assertSame([['rc-r1', null, null]], DB::table('chat_rooms')->orderBy('record_id')->get(['record_id', 'created_by', 'updated_by'])
            ->map(fn (object $r): array => [$r->record_id, $r->created_by, $r->updated_by])->all());
        $this->assertSame([['rc-m2'], ['rc-c2']], array_map(self::ids(...), ['chat_room_members', 'chat_messages']));
    }

    /**
     * Probes D and E (W8A CORE-GDPR item 5): prompt_chain_executions.chain_id refused every purge of an executed chain
     * (no action, NOT NULL). A chain's own purge takes its executions (purge_with); a user's purge keeps a chain
     * another user ran, anonymized (prompt_chains.created_by is NOT NULL: the nil UUID), with that user's run, and
     * takes the user's own run.
     */
    #[Test]
    public function test_an_executed_prompt_chain_is_purged_with_its_runs_and_kept_for_another_users_run(): void
    {
        $this->buildRow('prompt_chains', ['record_id' => 'rc-pc1', 'created_by' => 'rc-u1']);
        $this->buildRow('prompt_chain_executions', ['record_id' => 'rc-px1', 'chain_id' => 'rc-pc1', 'created_by' => 'rc-u2']);

        $this->assertSame([true, 1, 0, 1, 'GDPR purge completed successfully'], self::answer(app(ArchiveService::class)->gdprPurge('prompt_chains', 'rc-pc1')));
        $this->assertSame([], self::ids('prompt_chain_executions'));

        $this->buildRow('prompt_chains', ['record_id' => 'rc-pc2', 'created_by' => 'rc-u1']);
        $this->buildRow('prompt_chain_executions', ['record_id' => 'rc-px2', 'chain_id' => 'rc-pc2', 'created_by' => 'rc-u2']);
        $this->buildRow('prompt_chain_executions', ['record_id' => 'rc-px3', 'chain_id' => 'rc-pc2', 'created_by' => 'rc-u1']);
        $this->buildRow('people', ['record_id' => 'rc-p1', 'created_by' => 'rc-u1']);

        $result = app(ArchiveService::class)->gdprPurgeByUser('rc-u1');

        $this->assertSame([true, 1, 0, 1, 'GDPR purge by user completed successfully'], self::answer($result));
        $this->assertSame([['rc-pc2', ArchiveService::ERASED_USER]], DB::table('prompt_chains')->get(['record_id', 'created_by'])
            ->map(fn (object $r): array => [$r->record_id, $r->created_by])->all());
        $this->assertSame([['rc-px2'], []], array_map(self::ids(...), ['prompt_chain_executions', 'people']));
    }

    /** prompts.forked_from (restrict) refused the purge of a forked prompt: another user's fork keeps its text, unlinked. */
    #[Test]
    public function test_another_users_fork_of_a_purged_prompt_loses_the_reference(): void
    {
        $this->buildRow('prompts', ['record_id' => 'rc-pr1', 'created_by' => 'rc-u1']);
        $this->buildRow('prompts', ['record_id' => 'rc-pr2', 'created_by' => 'rc-u2', 'forked_from' => 'rc-pr1', 'prompt_text' => 'kept']);

        $result = app(ArchiveService::class)->gdprPurgeByUser('rc-u1');

        $this->assertSame([true, 1, 0, 0, 'GDPR purge by user completed successfully'], self::answer($result));
        $this->assertSame([['rc-pr2', null, 'kept']], DB::table('prompts')->get(['record_id', 'forked_from', 'prompt_text'])
            ->map(fn (object $r): array => [$r->record_id, $r->forked_from, $r->prompt_text])->all());
    }

    /**
     * An account's own purge (identity_users) takes what is the user's: memberships, grants, tokens, subscriptions,
     * passkeys, and the shares made by or with the user; another user's share the user last edited keeps its data
     * (updated_by: the database nulls it). The keys refused it (no action).
     */
    #[Test]
    public function test_an_accounts_purge_takes_the_users_own_rows_and_keeps_others(): void
    {
        $this->buildRow('identity_users', ['record_id' => 'rc-iu1']);
        $this->buildRow('identity_users', ['record_id' => 'rc-iu2']);
        foreach (['identity_user_groups', 'identity_user_permissions', 'identity_user_partitions', 'email_verification_tokens', 'push_subscriptions'] as $table) {
            $this->buildRow($table, ['user_id' => 'rc-iu1']);
        }
        $this->buildRow('record_shares', ['record_id' => 'rc-s1', 'shared_with_user_id' => 'rc-iu1', 'shared_by' => 'rc-iu2', 'created_by' => 'rc-iu2']);
        $this->buildRow('record_shares', ['record_id' => 'rc-s2', 'shared_with_user_id' => 'rc-iu2', 'shared_by' => 'rc-iu2', 'created_by' => 'rc-iu2', 'updated_by' => 'rc-iu1']);

        $result = app(ArchiveService::class)->gdprPurge('identity_users', 'rc-iu1');

        $this->assertSame([true, 1, 0, 6, 'GDPR purge completed successfully'], self::answer($result));
        foreach (['identity_user_groups', 'identity_user_permissions', 'identity_user_partitions', 'email_verification_tokens', 'push_subscriptions'] as $table) {
            $this->assertFalse(DB::table($table)->where('user_id', 'rc-iu1')->exists(), $table);
        }
        $this->assertSame([['rc-s2', null]], DB::table('record_shares')->get(['record_id', 'updated_by'])->map(fn (object $r): array => [$r->record_id, $r->updated_by])->all());
    }

    /** A group's and a permission's purge take their memberships and grants (no action keys refused them). */
    #[Test]
    public function test_a_groups_and_a_permissions_purge_take_their_memberships_and_grants(): void
    {
        $this->buildRow('groups', ['record_id' => 'rc-g1']);
        $this->buildRow('permissions', ['record_id' => 'rc-q1']);
        $this->buildRow('identity_user_groups', ['group_id' => 'rc-g1']);
        $this->buildRow('group_permissions', ['group_id' => 'rc-g1', 'permission_id' => 'rc-q1']);
        $this->buildRow('identity_user_permissions', ['permission_id' => 'rc-q1']);

        $this->assertSame([true, 1, 0, 2, 'GDPR purge completed successfully'], self::answer(app(ArchiveService::class)->gdprPurge('groups', 'rc-g1')));
        $this->assertSame([true, 1, 0, 1, 'GDPR purge completed successfully'], self::answer(app(ArchiveService::class)->gdprPurge('permissions', 'rc-q1')));
        $this->assertSame([0, 0, 0], [DB::table('identity_user_groups')->count(), DB::table('group_permissions')->count(), DB::table('identity_user_permissions')->count()]);
    }

    /** A partition's purge is refused (archive.php refuse_purge), even an empty one's: nothing is deleted. */
    #[Test]
    public function test_a_partitions_purge_is_refused(): void
    {
        $this->buildRow('identity_partitions', ['record_id' => 'rc-part1']);

        $result = app(ArchiveService::class)->gdprPurge('identity_partitions', 'rc-part1');

        $this->assertFalse($result->success);
        $this->assertStringStartsWith('GDPR purge refused: ', $result->message);
        $this->assertSame(['rc-part1'], self::ids('identity_partitions'));
    }

    /**
     * W8A CORE-GDPR b: a person's purge takes the entity_relationships and record_shares rows naming it, under either
     * morph alias (person, people), at either end; another record's stay.
     */
    #[Test]
    public function test_a_records_purge_takes_its_relationships_and_shares(): void
    {
        $this->buildRow('people', ['record_id' => 'rc-p1']);
        $this->buildRow('identity_users', ['record_id' => 'rc-iu1']);
        foreach ([['rc-e1', 'person', 'rc-p1', 'note', 'rc-n1'], ['rc-e2', 'note', 'rc-n1', 'people', 'rc-p1'], ['rc-e3', 'note', 'rc-n1', 'person', 'rc-p2']] as [$id, $st, $si, $tt, $ti]) {
            $this->buildRow('entity_relationships', ['record_id' => $id, 'source_type' => $st, 'source_id' => $si, 'target_type' => $tt, 'target_id' => $ti]);
        }
        $this->buildRow('entity_relationships_archive', ['original_record_id' => 'rc-e4', 'source_type' => 'note', 'source_id' => 'rc-n2', 'target_type' => 'person', 'target_id' => 'rc-p1']);
        foreach ([['rc-s1', 'rc-p1'], ['rc-s2', 'rc-p2']] as [$id, $person]) {
            $this->buildRow('record_shares', ['record_id' => $id, 'shareable_type' => 'person', 'shareable_id' => $person,
                'shared_with_user_id' => 'rc-iu1', 'shared_by' => 'rc-iu1', 'created_by' => 'rc-iu1']);
        }

        $result = app(ArchiveService::class)->gdprPurge('people', 'rc-p1');

        $this->assertSame([true, 1, 0, 4, 'GDPR purge completed successfully'], self::answer($result));
        $this->assertSame([['rc-e3'], [], ['rc-s2']], array_map(self::ids(...), ['entity_relationships', 'entity_relationships_archive', 'record_shares']));
    }
}
