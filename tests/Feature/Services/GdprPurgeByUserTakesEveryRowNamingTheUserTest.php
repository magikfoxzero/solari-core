<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Support/BuildsRows.php';
require_once __DIR__.'/../../Support/RefreshDatabaseWithProbeTables.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Services\GdprPurgeResult;
use NewSolari\Core\Tests\Support\BuildsRows;
use NewSolari\Core\Tests\Support\RefreshDatabaseWithProbeTables;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A user's GDPR purge beyond the records the user created (C-GDPR round 2, 2026-12-22; BACKLOG 2 of round 1, the
 * coordinator's ruling Q3: "a purge never answers success while personal data stays"), on the suite's real tables,
 * SQLite and MySQL: the user's own rows that name the user by another column go (archive.gdpr.user_rows: a
 * membership of another user's room, a reaction, a message only the user may see, a received copy of a private
 * message, a share given to the user, a run of another user's prompt chain, notifications, friends), live and
 * archived, each with its own dependants, counted; others' rows that name the user lose the reference
 * (archive.gdpr.user_refs, and every table's updated_by and deleted_by: NULL, or ArchiveService::ERASED_USER where
 * NOT NULL, with the name copied beside it); and while a table this purge does not reach (archive.gdpr.elsewhere)
 * holds a row naming the user, the purge answers incomplete, naming the table and why. Each red before the change:
 * the rows stayed and the purge answered success.
 */
class GdprPurgeByUserTakesEveryRowNamingTheUserTest extends TestCase
{
    use BuildsRows;
    use RefreshDatabaseWithProbeTables;

    private const T = 'g2-target';

    private const O = 'g2-other';

    private const DONE = 'GDPR purge by user completed successfully';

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

    /** @return list<list<mixed>> */
    private static function values(string $table, array $columns): array
    {
        $key = str_ends_with($table, '_archive') ? 'original_record_id' : 'record_id';

        return DB::table($table)->orderBy($key)->get([$key, ...$columns])->map(fn (object $r): array => array_values((array) $r))->all();
    }

    /**
     * Another user's room: the user's membership (live and archived), a message only the user may see (with its own
     * reaction) and the user's reaction to another message go; the room, the other member and the other messages
     * and reactions stay. chat_user_data: the user's row goes.
     */
    #[Test]
    public function test_the_users_rows_in_another_users_room_go(): void
    {
        $this->buildRow('chat_rooms', ['record_id' => 'g2-r1', 'created_by' => self::O]);
        $this->buildRow('chat_room_members', ['record_id' => 'g2-m1', 'room_id' => 'g2-r1', 'user_id' => self::O]);
        $this->buildRow('chat_room_members', ['record_id' => 'g2-m2', 'room_id' => 'g2-r1', 'user_id' => self::T]);
        $this->buildRow('chat_room_members_archive', ['original_record_id' => 'g2-m3', 'room_id' => 'g2-r1', 'user_id' => self::T]);
        $this->buildRow('chat_messages', ['record_id' => 'g2-c1', 'room_id' => 'g2-r1', 'user_id' => self::O, 'created_by' => self::O]);
        // a whisper to the user: addressed to the user, it goes (emptied, it would be its sender's alone: ChatMessage::scopeSeenBy)
        $this->buildRow('chat_messages', ['record_id' => 'g2-c2', 'room_id' => 'g2-r1', 'user_id' => self::O, 'created_by' => self::O, 'recipient_id' => self::T]);
        $this->buildRow('chat_message_reactions', ['record_id' => 'g2-x1', 'message_id' => 'g2-c1', 'user_id' => self::T]);
        $this->buildRow('chat_message_reactions', ['record_id' => 'g2-x2', 'message_id' => 'g2-c1', 'user_id' => self::O]);
        $this->buildRow('chat_message_reactions', ['record_id' => 'g2-x3', 'message_id' => 'g2-c2', 'user_id' => self::O]);
        $this->buildRow('chat_user_data', ['record_id' => 'g2-d1', 'user_id' => self::T]);
        $this->buildRow('chat_user_data', ['record_id' => 'g2-d2', 'user_id' => self::O]);

        $result = app(ArchiveService::class)->gdprPurgeByUser(self::T);

        // g2-m2, g2-m3, g2-c2 with g2-x3, g2-x1, g2-d1
        $this->assertSame([true, 0, 0, 6, self::DONE], self::answer($result));
        $this->assertSame([['g2-r1'], ['g2-m1'], [], ['g2-c1'], ['g2-x2'], ['g2-d2']],
            array_map(self::ids(...), ['chat_rooms', 'chat_room_members', 'chat_room_members_archive', 'chat_messages', 'chat_message_reactions', 'chat_user_data']));
    }

    /**
     * The user's received copy of another user's private message (the message and the other copy stay), a share of
     * another user's record given to the user, the user's run of another user's prompt chain, the user's
     * notifications, read marks, friend edges either way and import lock.
     */
    #[Test]
    public function test_the_users_own_rows_of_other_tables_go(): void
    {
        // record_shares' user columns are keys to identity_users
        foreach ([self::T, self::O, 'g2-third'] as $user) {
            $this->buildRow('identity_users', ['record_id' => $user]);
        }
        $this->buildRow('private_messages', ['record_id' => 'g2-pm1', 'created_by' => self::O, 'sender_id' => self::O]);
        $this->buildRow('private_message_recipients', ['record_id' => 'g2-pr1', 'message_id' => 'g2-pm1', 'user_id' => self::T]);
        $this->buildRow('private_message_recipients', ['record_id' => 'g2-pr2', 'message_id' => 'g2-pm1', 'user_id' => 'g2-third']);
        $share = ['shareable_type' => 'notes', 'shareable_id' => 'g2-note', 'created_by' => self::O, 'shared_by' => self::O];
        $this->buildRow('record_shares', $share + ['record_id' => 'g2-s1', 'shared_with_user_id' => self::T]);
        $this->buildRow('record_shares', $share + ['record_id' => 'g2-s2', 'shared_with_user_id' => 'g2-third']);
        $this->buildRow('prompt_chains', ['record_id' => 'g2-pc1', 'created_by' => self::O]);
        $this->buildRow('prompt_chain_executions', ['record_id' => 'g2-px1', 'chain_id' => 'g2-pc1', 'created_by' => self::T]);
        $this->buildRow('prompt_chain_executions', ['record_id' => 'g2-px2', 'chain_id' => 'g2-pc1', 'created_by' => self::O]);
        $this->buildRow('notifications', ['record_id' => 'g2-n1', 'user_id' => self::T]);
        $this->buildRow('notifications', ['record_id' => 'g2-n2', 'user_id' => self::O]);
        $this->buildRow('notification_counts', ['record_id' => 'g2-nc1', 'user_id' => self::T]);
        $this->buildRow('news_reads', ['record_id' => 'g2-nr1', 'user_id' => self::T]);
        $this->buildRow('friend_edges', ['record_id' => 'g2-f1', 'user_id' => self::O, 'friend_user_id' => self::T]);
        $this->buildRow('friend_edges', ['record_id' => 'g2-f2', 'user_id' => self::T, 'friend_user_id' => self::O]);
        $this->buildRow('friend_edges', ['record_id' => 'g2-f3', 'user_id' => self::O, 'friend_user_id' => 'g2-third']);
        $this->buildRow('youtube_import_users', ['user_id' => self::T]);
        $this->buildRow('youtube_import_users', ['user_id' => self::O]);

        $result = app(ArchiveService::class)->gdprPurgeByUser(self::T);

        $this->assertSame([true, 0, 0, 9, self::DONE], self::answer($result));
        $this->assertSame([['g2-pm1'], ['g2-pr2'], ['g2-s2'], ['g2-pc1'], ['g2-px2'], ['g2-n2'], [], [], ['g2-f3']],
            array_map(self::ids(...), ['private_messages', 'private_message_recipients', 'record_shares', 'prompt_chains', 'prompt_chain_executions',
                'notifications', 'notification_counts', 'news_reads', 'friend_edges']));
        $this->assertSame([self::O], DB::table('youtube_import_users')->pluck('user_id')->all());
    }

    /**
     * Others' rows that name the user keep their data and lose the reference, live and archived: an assignee and a
     * lead investigator (with the name beside them), the uploader of another user's file (NOT NULL: the nil UUID),
     * a news post's author (NOT NULL), a cancelled import's canceller, and any table's updated_by and deleted_by.
     * Nobody else's references change, and nothing is deleted.
     */
    #[Test]
    public function test_others_rows_lose_the_users_references_and_keep_their_data(): void
    {
        $this->buildRow('tasks', ['record_id' => 'g2-t1', 'created_by' => self::O, 'assignee_id' => self::T, 'assignee_name' => 'Tara']);
        $this->buildRow('tasks', ['record_id' => 'g2-t2', 'created_by' => self::O, 'assignee_id' => self::O, 'assignee_name' => 'Olga']);
        $this->buildRow('tasks_archive', ['original_record_id' => 'g2-t3', 'created_by' => self::O, 'assignee_id' => self::T, 'assignee_name' => 'Tara']);
        $this->buildRow('investigations', ['record_id' => 'g2-i1', 'created_by' => self::O, 'lead_investigator_id' => self::T, 'lead_investigator_name' => 'Tara']);
        $this->buildRow('files', ['record_id' => 'g2-fl1', 'created_by' => self::O, 'uploaded_by' => self::T]);
        $this->buildRow('files', ['record_id' => 'g2-fl2', 'created_by' => self::O, 'uploaded_by' => self::O]);
        $this->buildRow('news', ['record_id' => 'g2-nw1', 'created_by' => self::T]);
        $this->buildRow('youtube_imports', ['record_id' => 'g2-y1', 'created_by' => self::O, 'cancelled_by' => self::T]);
        $this->buildRow('notes', ['record_id' => 'g2-no1', 'created_by' => self::O, 'updated_by' => self::T]);
        $this->buildRow('notes', ['record_id' => 'g2-no2', 'created_by' => self::O, 'updated_by' => self::O]);
        $this->buildRow('notes_archive', ['original_record_id' => 'g2-no3', 'created_by' => self::O, 'deleted_by' => self::T]);
        // a ticket the user, an agent, was assigned and resolved (the user's own tickets go: support's
        // SupportRowsOfAnErasedUserTest)
        $this->buildRow('support_tickets', ['record_id' => 'g2-st0', 'created_by' => self::O, 'assigned_to' => self::T, 'resolved_by' => self::T]);

        $result = app(ArchiveService::class)->gdprPurgeByUser(self::T);

        $this->assertSame([true, 0, 0, 0, self::DONE], self::answer($result));
        $this->assertSame([['g2-t1', null, null], ['g2-t2', self::O, 'Olga']], self::values('tasks', ['assignee_id', 'assignee_name']));
        $this->assertSame([['g2-t3', null, null]], self::values('tasks_archive', ['assignee_id', 'assignee_name']));
        $this->assertSame([['g2-i1', null, null]], self::values('investigations', ['lead_investigator_id', 'lead_investigator_name']));
        $this->assertSame([['g2-fl1', ArchiveService::ERASED_USER], ['g2-fl2', self::O]], self::values('files', ['uploaded_by']));
        $this->assertSame([['g2-nw1', ArchiveService::ERASED_USER]], self::values('news', ['created_by']));
        $this->assertSame([['g2-y1', null]], self::values('youtube_imports', ['cancelled_by']));
        $this->assertSame([['g2-no1', null], ['g2-no2', self::O]], self::values('notes', ['updated_by']));
        $this->assertSame([['g2-no3', null]], self::values('notes_archive', ['deleted_by']));
        $this->assertSame([['g2-st0', self::O, null, null]], self::values('support_tickets', ['created_by', 'assigned_to', 'resolved_by']));
    }

    /**
     * Tables of another module's own purge, made up (the letters module's and the parcels module's): no entry of
     * config/archive.php names them, so the tests of what a purge leaves to another one (leftElsewhere()) do not
     * change with the modules' entries. Until 2026-12-22 they pinned the live entries' tables and reasons word for
     * word, and failed whenever a module got its own purge.
     */
    protected function probeTables(): array
    {
        if (! in_array($this->name(), ['test_a_row_left_to_another_purge_makes_the_purge_incomplete', 'test_every_table_left_to_another_purge_is_named_with_its_rows'], true)) {
            return [];
        }
        $columns = fn (string $key): \Closure => function (Blueprint $table) use ($key): void {
            $table->string($key, 36)->primary();
            $table->string('sent_by', 36)->nullable();
            $table->string('sent_to', 36)->nullable();
        };

        return [
            'g2_letters' => $columns('record_id'), 'g2_letters_archive' => $columns('original_record_id'),
            'g2_stamps' => $columns('record_id'), 'g2_parcels' => $columns('record_id'),
        ];
    }

    /** The configuration's tables left to another purge, for this test: the made-up ones only (probeTables()). */
    private static function leftElsewhere(): void
    {
        config(['archive.gdpr.elsewhere' => [
            ['reason' => 'the parcels module: no purge yet', 'tables' => ['g2_parcels' => ['sent_by']]],
            ['reason' => 'the letters module purges its own', 'tables' => ['g2_stamps' => ['sent_by'], 'g2_letters' => ['sent_by', 'sent_to']]],
        ]]);
    }

    /**
     * A row naming the user in a table this purge does not reach (another module's own purge does) makes the purge
     * answer incomplete, naming the table and why; what it reaches goes all the same. Without such a row it
     * answers success.
     */
    #[Test]
    public function test_a_row_left_to_another_purge_makes_the_purge_incomplete(): void
    {
        self::leftElsewhere();
        $this->buildRow('g2_parcels', ['record_id' => 'g2-pa1', 'sent_by' => self::T]);
        $this->buildRow('notes', ['record_id' => 'g2-no4', 'created_by' => self::T]);
        $this->buildRow('notes', ['record_id' => 'g2-no5', 'created_by' => self::O]);

        $this->assertSame([false, 1, 0, 0, 'GDPR purge by user incomplete: rows that name the user remain where this purge does not reach: '
            .'g2_parcels: 1 (the parcels module: no purge yet)'],
            self::answer(app(ArchiveService::class)->gdprPurgeByUser(self::T)));
        $this->assertSame([['g2-pa1'], ['g2-no5']], array_map(self::ids(...), ['g2_parcels', 'notes']));

        $this->assertSame([true, 1, 0, 0, self::DONE], self::answer(app(ArchiveService::class)->gdprPurgeByUser(self::O)));
    }

    /**
     * Every table left to another purge is named, in the configuration's order, with its reason and all of its rows
     * that name the user, live and archived, by any of its columns (a letter from the user, one to the user, one
     * both, an archived one: 4; the other user's not counted); a table with no such row (stamps) is not named; and
     * GdprPurgeResult::$remaining gives each table's rows. None of them changes.
     */
    #[Test]
    public function test_every_table_left_to_another_purge_is_named_with_its_rows(): void
    {
        self::leftElsewhere();
        $this->buildRow('g2_letters', ['record_id' => 'g2-l1', 'sent_by' => self::T, 'sent_to' => self::O]);
        $this->buildRow('g2_letters', ['record_id' => 'g2-l2', 'sent_by' => self::O, 'sent_to' => self::T]);
        $this->buildRow('g2_letters', ['record_id' => 'g2-l3', 'sent_by' => self::T, 'sent_to' => self::T]);
        $this->buildRow('g2_letters', ['record_id' => 'g2-l4', 'sent_by' => self::O, 'sent_to' => self::O]);
        $this->buildRow('g2_letters_archive', ['original_record_id' => 'g2-l5', 'sent_by' => self::T]);
        $this->buildRow('g2_letters_archive', ['original_record_id' => 'g2-l6', 'sent_by' => self::O]);
        $this->buildRow('g2_stamps', ['record_id' => 'g2-sp1', 'sent_by' => self::O]);
        $this->buildRow('g2_parcels', ['record_id' => 'g2-pa2', 'sent_by' => self::T]);

        $result = app(ArchiveService::class)->gdprPurgeByUser(self::T);

        $this->assertSame([false, 0, 0, 0, 'GDPR purge by user incomplete: rows that name the user remain where this purge does not reach: '
            .'g2_parcels: 1 (the parcels module: no purge yet); g2_letters: 4 (the letters module purges its own)'], self::answer($result));
        $this->assertSame(['g2_parcels' => 1, 'g2_letters' => 4], $result->remaining);
        $this->assertSame([['g2-l1', self::T, self::O], ['g2-l2', self::O, self::T], ['g2-l3', self::T, self::T], ['g2-l4', self::O, self::O]], self::values('g2_letters', ['sent_by', 'sent_to']));
        $this->assertSame([['g2-l5', self::T], ['g2-l6', self::O]], self::values('g2_letters_archive', ['sent_by']));
    }

    /**
     * The same of config/archive.php's own entries, whichever they are (a module that gets a purge takes its tables
     * out of them): with one row naming the user in each table left to another purge, by the first of its columns,
     * every one is left and named once, in the configuration's order. An entry that another rule also deletes or
     * empties (user_rows, user_refs) would be missing here.
     */
    #[Test]
    public function test_every_table_the_configuration_leaves_to_another_purge_is_named(): void
    {
        $this->buildRow('identity_users', ['record_id' => self::T]);
        $left = [];
        foreach ((array) config('archive.gdpr.elsewhere') as $group) {
            foreach ((array) $group['tables'] as $table => $columns) {
                $this->buildRow($table, [$columns[0] => self::T]);
                $left[$table] = 1;
            }
        }

        $result = app(ArchiveService::class)->gdprPurgeByUser(self::T);

        $this->assertSame($left, $result->remaining);
        $this->assertSame($left === [], $result->success);
    }

    /** What a user's purge writes for a reference it empties: NULL, or the erased-user id in a NOT NULL column. */
    private static function erased(string $table, string $column): ?string
    {
        foreach (DB::getSchemaBuilder()->getColumns($table) as $c) {
            if ($c['name'] === $column) {
                return $c['nullable'] ? null : ArchiveService::ERASED_USER;
            }
        }
        throw new \LogicException("{$table}.{$column} is not on the schema");
    }

    /**
     * bottles' rows that bottles' own clean-up never purges (C-GDPR round 3, REVIEW-GDPR HIGH-2: they stayed listed as
     * "elsewhere", so a typical bottles user's erasure stayed pending for good): a block either way goes (user_rows);
     * the bottle the user found, a gift code the user redeemed, a report the user made or reviewed, a proposal the
     * user reviewed and a connection the user ended keep their data, unnamed; what an admin made for everyone, and
     * who granted another user's achievement or transaction, stays unnamed (user_refs: NULL, or the erased-user id
     * where NOT NULL). With nothing else naming the user the purge is done. Nobody else's block or reference changes.
     */
    #[Test]
    public function test_bottles_rows_its_clean_up_never_purges_are_this_purges(): void
    {
        $this->buildRow('user_blocks', ['record_id' => 'g3-ub1', 'blocker_user_id' => self::T, 'blocked_user_id' => self::O]);
        $this->buildRow('user_blocks', ['record_id' => 'g3-ub2', 'blocker_user_id' => self::O, 'blocked_user_id' => self::T]);
        $this->buildRow('user_blocks', ['record_id' => 'g3-ub3', 'blocker_user_id' => self::O, 'blocked_user_id' => 'g3-third']);
        $this->buildRow('bottles', ['record_id' => 'g3-b1', 'created_by' => self::O, 'found_by' => self::T]);
        $this->buildRow('bottles', ['record_id' => 'g3-b2', 'created_by' => self::O, 'found_by' => 'g3-third']);
        $this->buildRow('bottle_gift_codes', ['record_id' => 'g3-gc1', 'created_by' => self::O, 'redeemed_by' => self::T]);
        $this->buildRow('moderation_queue', ['record_id' => 'g3-mq1', 'user_id' => self::O, 'reported_by_user_id' => self::T, 'reviewed_by' => self::T]);
        $this->buildRow('community_proposals', ['record_id' => 'g3-cp1', 'reviewed_by' => self::T]);
        $this->buildRow('pen_pal_connections', ['record_id' => 'g3-pp1', 'user_a_id' => self::O, 'user_b_id' => 'g3-third', 'initiated_by' => self::O, 'ended_by' => self::T]);
        $admin = ['achievements', 'bottle_designs', 'bottle_prompts', 'bottle_weekly_themes', 'community_plans', 'mental_health_resources',
            'paper_designs', 'seal_designs', 'seasonal_events', 'bottle_gift_codes'];
        foreach ($admin as $i => $table) {
            $this->buildRow($table, ['record_id' => "g3-ad{$i}", 'created_by' => self::T]);
        }
        $this->buildRow('user_achievements', ['record_id' => 'g3-ua1', 'user_id' => self::O, 'created_by' => self::T]);
        $this->buildRow('bottle_transactions', ['record_id' => 'g3-bt1', 'user_id' => self::O, 'created_by' => self::T]);

        $result = app(ArchiveService::class)->gdprPurgeByUser(self::T);

        $this->assertSame([true, 0, 0, 2, self::DONE], self::answer($result));
        $this->assertSame(['g3-ub3'], self::ids('user_blocks'));
        $this->assertSame([['g3-b1', null], ['g3-b2', 'g3-third']], array_values(array_filter(self::values('bottles', ['found_by']), fn (array $r): bool => in_array($r[0], ['g3-b1', 'g3-b2'], true))));
        $this->assertSame([['g3-gc1', null]], array_values(array_filter(self::values('bottle_gift_codes', ['redeemed_by']), fn (array $r): bool => $r[0] === 'g3-gc1')));
        $this->assertSame([['g3-mq1', self::O, null, null]], self::values('moderation_queue', ['user_id', 'reported_by_user_id', 'reviewed_by']));
        $this->assertSame([['g3-cp1', null]], self::values('community_proposals', ['reviewed_by']));
        $this->assertSame([['g3-pp1', self::O, null]], self::values('pen_pal_connections', ['initiated_by', 'ended_by']));
        foreach ($admin as $i => $table) {
            $this->assertSame([["g3-ad{$i}", self::erased($table, 'created_by')]],
                array_values(array_filter(self::values($table, ['created_by']), fn (array $r): bool => $r[0] === "g3-ad{$i}")), $table);
        }
        $this->assertSame([['g3-ua1', self::O, null]], self::values('user_achievements', ['user_id', 'created_by']));
        $this->assertSame([['g3-bt1', self::O, null]], self::values('bottle_transactions', ['user_id', 'created_by']));
    }

    /**
     * Rows that name the user by an id beside its type (C-GDPR round 3, REVIEW-GDPR MEDIUM-1; archive.gdpr.user_rows_of_type):
     * a broadcast and a login banner shown to the user alone (target_type 'user'), live and archived, and the user's
     * own settings (scope 'user'), whoever wrote them, go; the same id under another type (a group's, a partition's)
     * and another user's rows stay. Until then they stayed and the purge answered success.
     */
    #[Test]
    public function test_rows_addressed_to_the_user_alone_go(): void
    {
        $this->buildRow('broadcast_messages', ['record_id' => 'g3-bc1', 'created_by' => self::O, 'target_type' => 'user', 'target_id' => self::T]);
        $this->buildRow('broadcast_messages', ['record_id' => 'g3-bc2', 'created_by' => self::O, 'target_type' => 'user', 'target_id' => self::O]);
        $this->buildRow('broadcast_messages', ['record_id' => 'g3-bc3', 'created_by' => self::O, 'target_type' => 'group', 'target_id' => self::T]);
        $this->buildRow('broadcast_messages_archive', ['original_record_id' => 'g3-bc4', 'created_by' => self::O, 'target_type' => 'user', 'target_id' => self::T]);
        $this->buildRow('login_banners', ['record_id' => 'g3-lb1', 'created_by' => self::O, 'target_type' => 'user', 'target_id' => self::T]);
        $this->buildRow('login_banners', ['record_id' => 'g3-lb2', 'created_by' => self::O, 'target_type' => 'group', 'target_id' => self::T]);
        $this->buildRow('registry_settings', ['record_id' => 'g3-rs1', 'key' => 'ui.theme', 'value' => 'dark', 'scope' => 'user', 'scope_id' => self::T, 'created_by' => self::O]);
        $this->buildRow('registry_settings', ['record_id' => 'g3-rs2', 'key' => 'ui.theme', 'value' => 'light', 'scope' => 'user', 'scope_id' => self::O, 'created_by' => self::O]);
        $this->buildRow('registry_settings', ['record_id' => 'g3-rs3', 'key' => 'ui.theme', 'value' => 'blue', 'scope' => 'partition', 'scope_id' => self::T, 'created_by' => self::O]);

        $result = app(ArchiveService::class)->gdprPurgeByUser(self::T);

        $this->assertSame([true, 0, 0, 4, self::DONE], self::answer($result));
        $this->assertSame([['g3-bc2', 'g3-bc3'], [], ['g3-lb2'], ['g3-rs2', 'g3-rs3']],
            array_map(self::ids(...), ['broadcast_messages', 'broadcast_messages_archive', 'login_banners', 'registry_settings']));
    }

    /**
     * System content the user made stays for the others who see it, no longer naming the user (C-GDPR round 3, the
     * coordinator's ruling after the owner's rule for rooms; archive.tables.<table>.kept; BACKLOG 6 of round 2): the
     * system's, a partition's and another user's settings, a broadcast, a login banner, a system tag and a public tag,
     * live and archived (created_by NULL, or the erased-user id where NOT NULL); the user's private tag and own
     * setting go. Until then the admin's erasure deleted them all.
     */
    #[Test]
    public function test_system_content_the_user_made_stays_unnamed(): void
    {
        $this->buildRow('registry_settings', ['record_id' => 'g3-rs4', 'key' => 'system.registration.enabled', 'value' => 'false', 'scope' => 'system', 'created_by' => self::T]);
        $this->buildRow('registry_settings', ['record_id' => 'g3-rs5', 'key' => 'ui.motd', 'value' => 'hi', 'scope' => 'partition', 'created_by' => self::T]);
        $this->buildRow('registry_settings', ['record_id' => 'g3-rs6', 'key' => 'ui.theme', 'value' => 'dark', 'scope' => 'user', 'scope_id' => self::O, 'created_by' => self::T]);
        $this->buildRow('registry_settings', ['record_id' => 'g3-rs7', 'key' => 'ui.theme', 'value' => 'dark', 'scope' => 'user', 'scope_id' => self::T, 'created_by' => self::T]);
        $this->buildRow('broadcast_messages', ['record_id' => 'g3-bc5', 'created_by' => self::T, 'target_type' => 'all']);
        $this->buildRow('login_banners', ['record_id' => 'g3-lb3', 'created_by' => self::T]);
        $this->buildRow('tags', ['record_id' => 'g3-tg1', 'name' => 'g3 system', 'created_by' => self::T, 'is_system' => true, 'is_public' => false]);
        $this->buildRow('tags', ['record_id' => 'g3-tg2', 'name' => 'g3 public', 'created_by' => self::T, 'is_system' => false, 'is_public' => true]);
        $this->buildRow('tags', ['record_id' => 'g3-tg3', 'name' => 'g3 private', 'created_by' => self::T, 'is_system' => false, 'is_public' => false]);
        $this->buildRow('tags_archive', ['original_record_id' => 'g3-tg4', 'name' => 'g3 old public', 'created_by' => self::T, 'is_system' => false, 'is_public' => true]);
        $this->buildRow('tags_archive', ['original_record_id' => 'g3-tg5', 'name' => 'g3 old private', 'created_by' => self::T, 'is_system' => false, 'is_public' => false]);

        $result = app(ArchiveService::class)->gdprPurgeByUser(self::T);

        // deleted: g3-tg3 (main), g3-tg5 (archive), g3-rs7 (the user's own setting, kept then gone as user_rows_of_type)
        $this->assertSame([true, 1, 1, 1, self::DONE], self::answer($result));
        $this->assertSame([['g3-rs4', null], ['g3-rs5', null], ['g3-rs6', null]], self::values('registry_settings', ['created_by']));
        $this->assertSame([['g3-bc5', self::erased('broadcast_messages', 'created_by')]], self::values('broadcast_messages', ['created_by']));
        $this->assertSame([['g3-lb3', self::erased('login_banners', 'created_by')]], self::values('login_banners', ['created_by']));
        $erased = self::erased('tags', 'created_by');
        $this->assertSame([['g3-tg1', $erased], ['g3-tg2', $erased]], self::values('tags', ['created_by']));
        $this->assertSame([['g3-tg4', self::erased('tags_archive', 'created_by')]], self::values('tags_archive', ['created_by']));
    }

    /**
     * After a user's purge no table, live or archived, names the user in updated_by, deleted_by or archived_by, nor in
     * lead_investigator_id, which only investigations (and its archive) have (C-GDPR round 3, REVIEW-GDPR LOW-3): what
     * identity's gdpr:purge --delete-user emptied itself after this purge, until then, touched no row, and went.
     */
    #[Test]
    public function test_no_table_names_the_user_in_an_audit_column_after_the_purge(): void
    {
        $this->buildRow('notes', ['record_id' => 'g3-no1', 'created_by' => self::O, 'updated_by' => self::T, 'deleted_by' => self::T]);
        $this->buildRow('notes_archive', ['original_record_id' => 'g3-no2', 'created_by' => self::O, 'updated_by' => self::T]);
        $this->buildRow('tasks', ['record_id' => 'g3-t1', 'created_by' => self::O, 'deleted_by' => self::T]);
        $this->buildRow('registry_settings', ['record_id' => 'g3-rs8', 'key' => 'g3.k', 'value' => 'v', 'scope' => 'system', 'created_by' => self::O, 'updated_by' => self::T]);
        $this->buildRow('investigations', ['record_id' => 'g3-i1', 'created_by' => self::O, 'lead_investigator_id' => self::T]);
        $this->buildRow('investigations_archive', ['original_record_id' => 'g3-i2', 'created_by' => self::O, 'lead_investigator_id' => self::T]);

        $this->assertTrue(app(ArchiveService::class)->gdprPurgeByUser(self::T)->success);

        $naming = [];
        $leads = [];
        foreach (self::catalogueColumns() as $c) {
            if ($c['column'] === 'lead_investigator_id') {
                $leads[] = $c['table'];
            }
            if (in_array($c['column'], ['updated_by', 'deleted_by', 'archived_by', 'lead_investigator_id'], true)
                && DB::table($c['table'])->where($c['column'], self::T)->exists()) {
                $naming[] = "{$c['table']}.{$c['column']}";
            }
        }
        sort($leads);
        $this->assertSame([], $naming);
        $this->assertSame(['investigations', 'investigations_archive'], $leads);
        $this->assertSame([['g3-no1', self::O, null, null]], self::values('notes', ['created_by', 'updated_by', 'deleted_by']));
    }
}
