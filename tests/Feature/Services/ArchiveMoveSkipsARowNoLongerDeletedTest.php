<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The archive moves a row only while it is still a deleted row of its table (REVIEW-SCORE2 L3,
 * 2026-12-20; coverage/core.md CORE-97). archiveTable() reads its batch of deleted rows outside any
 * transaction and moves each record in a transaction of its own (archiveBatch()). A row that is no
 * longer deleted - restored since the read, or gone - fails the move's re-read under its lock (round 5,
 * below; the delete's `deleted`, round 4's check, stays as a safeguard), so the move rolls back and the
 * record is skipped, not failed. Before, the delete named record_id only: a record restored between the
 * read and its move was archived anyway, its live row deleted and the batch's copy archived (the
 * reviewer's probe answered [true, 0, 1, 1]), and a row another run had archived counted as failed.
 * The other request's restore, the other run's archive and a failing copy are simulated on the same
 * connection (query listeners, right after the statement they follow), so the same on SQLite and MySQL.
 *
 * Round 5 (the coordinator's ruling (c), 2026-12-20): the move reads each row again inside its
 * transaction, after the write lock (ArchiveService::stillSelected(), locked for update on MySQL), still
 * as the batch selected it - deleted, in the partition it was read in, past retention if it was, an
 * orphan's parent still gone - and archives that fresh row. A record restored, edited and deleted again
 * after the read waits for its new retention; an edit made after the read reaches the archive; a record
 * moved to another partition, or an orphan whose parent is back, is skipped. archive:records shows the
 * skipped count beside archived and failed.
 */
class ArchiveMoveSkipsARowNoLongerDeletedTest extends TestCase
{
    use RefreshDatabase;

    private const PART = 'part-archive-move-0000-00000000000a';

    private const OTHER = 'part-archive-move-0000-00000000000b';

    private string $owner;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::PART, 'name' => 'Archive move']);
        $user = new IdentityUser;
        $user->forceFill([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::PART, 'username' => 'archive_move',
            'email' => 'archive_move@example.com', 'password_hash' => 'password', 'is_active' => true, 'is_system_user' => false,
        ])->save();
        $this->owner = $user->record_id;
    }

    private function deletedNote(string $title): string
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::PART, 'created_by' => $this->owner,
            'title' => $title, 'content' => "{$title} body", 'is_public' => false,
        ])->save();
        $note->delete();

        return $note->record_id;
    }

    /** Runs $then once, right after the archive's batch read of deleted notes (archiveTable()'s select). */
    private function afterTheBatchRead(\Closure $then): void
    {
        $read = DB::table('notes')->where('deleted', true)->toSql();
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $read, $then): void {
            if (! $done && str_starts_with($query->sql, $read)) {
                $done = true;
                $then();
            }
        });
    }

    /**
     * Where a note is: [in notes and deleted, in notes and live, its copies in notes_archive].
     *
     * @return list<int>
     */
    private function whereIs(string $id): array
    {
        return [
            DB::table('notes')->where('record_id', $id)->where('deleted', true)->count(),
            DB::table('notes')->where('record_id', $id)->where('deleted', false)->count(),
            DB::table('notes_archive')->where('original_record_id', $id)->count(),
        ];
    }

    #[Test]
    public function test_a_record_restored_after_the_batch_read_stays_live_and_the_other_is_archived_once(): void
    {
        $restored = $this->deletedNote('Restored');
        $other = $this->deletedNote('Still deleted');
        $this->afterTheBatchRead(function () use ($restored): void {
            // another request restores it now, after the archive read it
            DB::table('notes')->where('record_id', $restored)->update(['deleted' => false, 'updated_at' => now()]);
        });

        $first = app(ArchiveService::class)->archiveTable('notes', self::PART, true);
        $second = app(ArchiveService::class)->archiveTable('notes', self::PART, true);

        // [first run: archived, skipped, failed], the restored one live and not archived, the other
        // archived exactly once (after two runs), [second run], the first run's message
        $this->assertSame(
            [[1, 1, 0], [0, 1, 0], [0, 0, 1], [0, 0, 0], 'Archive completed successfully'],
            [
                [$first->archived, $first->skipped, $first->failed],
                $this->whereIs($restored),
                $this->whereIs($other),
                [$second->archived, $second->skipped, $second->failed],
                $first->message,
            ],
        );
    }

    #[Test]
    public function test_a_record_gone_after_the_batch_read_is_skipped_and_one_whose_copy_fails_is_rolled_back_and_failed(): void
    {
        $gone = $this->deletedNote('Gone');
        $failing = $this->deletedNote('Failing copy');
        $this->afterTheBatchRead(function () use ($gone): void {
            // another run archives it now (or a GDPR purge removes it): it is no longer in notes
            DB::table('notes')->where('record_id', $gone)->delete();
        });
        DB::listen(function (QueryExecuted $query) use ($failing): void {
            if (str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'notes_archive')
                && in_array($failing, $query->bindings, true)) {
                throw new \RuntimeException('the archive copy failed');
            }
        });

        $result = app(ArchiveService::class)->archiveTable('notes', self::PART, true);

        // [archived, skipped (the gone one), failed (the failing copy)], the gone one copied nowhere,
        // the failing one still a deleted row with no copy (its move rolled back)
        $this->assertSame(
            [[0, 1, 1], [0, 0, 0], [1, 0, 0]],
            [[$result->archived, $result->skipped, $result->failed], $this->whereIs($gone), $this->whereIs($failing)],
            $result->message,
        );
    }

    #[Test]
    public function test_a_record_restored_edited_and_deleted_again_after_the_batch_read_waits_for_its_new_retention(): void
    {
        $id = $this->deletedNote('Before');
        DB::table('notes')->where('record_id', $id)->update(['updated_at' => now()->subDays(400)]);
        $this->afterTheBatchRead(function () use ($id): void {
            // another request restores it, edits it and deletes it again, after the archive read it
            DB::table('notes')->where('record_id', $id)->update(['deleted' => false, 'updated_at' => now()]);
            DB::table('notes')->where('record_id', $id)->update(['title' => 'After', 'updated_at' => now()]);
            DB::table('notes')->where('record_id', $id)->update(['deleted' => true, 'updated_at' => now()]);
        });

        // a run that keeps retention (the nightly archive:records)
        $result = app(ArchiveService::class)->archiveTable('notes', self::PART, false);

        // [archived, skipped, failed], where it is (a deleted row of notes, no copy), its title there
        $this->assertSame(
            [[0, 1, 0], [1, 0, 0], 'After'],
            [
                [$result->archived, $result->skipped, $result->failed],
                $this->whereIs($id),
                DB::table('notes')->where('record_id', $id)->value('title'),
            ],
            $result->message,
        );
    }

    #[Test]
    public function test_a_deleted_record_edited_after_the_batch_read_is_archived_as_it_is_now(): void
    {
        $id = $this->deletedNote('As read');
        $this->afterTheBatchRead(function () use ($id): void {
            // another request edits the deleted row in place, after the archive read it
            DB::table('notes')->where('record_id', $id)->update(['title' => 'Edited', 'content' => 'Edited body']);
        });

        $result = app(ArchiveService::class)->archiveTable('notes', self::PART, true);
        $copy = DB::table('notes_archive')->where('original_record_id', $id)->first();

        // [archived, skipped, failed], where it is, the archive copy's title and content
        $this->assertSame(
            [[1, 0, 0], [0, 0, 1], ['Edited', 'Edited body']],
            [
                [$result->archived, $result->skipped, $result->failed],
                $this->whereIs($id),
                [$copy->title ?? null, $copy->content ?? null],
            ],
            $result->message,
        );
    }

    #[Test]
    public function test_a_record_moved_to_another_partition_after_the_batch_read_stays_out_of_a_run_limited_to_its_old_one(): void
    {
        IdentityPartition::create(['record_id' => self::OTHER, 'name' => 'Archive move, other']);
        $id = $this->deletedNote('Moved');
        $this->afterTheBatchRead(function () use ($id): void {
            DB::table('notes')->where('record_id', $id)->update(['partition_id' => self::OTHER]);
        });

        $result = app(ArchiveService::class)->archiveTable('notes', self::PART, true);

        // [archived, skipped, failed], where it is (still a deleted row, no copy), its partition
        $this->assertSame(
            [[0, 1, 0], [1, 0, 0], self::OTHER],
            [
                [$result->archived, $result->skipped, $result->failed],
                $this->whereIs($id),
                DB::table('notes')->where('record_id', $id)->value('partition_id'),
            ],
            $result->message,
        );
    }

    #[Test]
    public function test_an_orphan_whose_parent_is_back_after_the_orphan_read_is_not_archived(): void
    {
        $taskId = (string) Str::uuid();
        $item = (string) Str::uuid();
        // an orphaned checklist item: deleted, its task gone (inserted with its foreign key unchecked)
        $this->withoutForeignKeyChecks(function () use ($taskId, $item): void {
            DB::table('task_checklists')->insert([
                'record_id' => $item, 'task_id' => $taskId, 'title' => 'Orphaned item', 'created_by' => $this->owner,
                'deleted' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $read = DB::table('task_checklists')->toSql().' where not exists';
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $read, $taskId): void {
            if (! $done && str_starts_with($query->sql, $read)) {
                $done = true;
                // its task is back (as a restore from the archive would bring it) after the orphan read
                DB::table('tasks')->insert([
                    'record_id' => $taskId, 'title' => 'Back', 'partition_id' => self::PART,
                    'created_by' => $this->owner, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $result = app(ArchiveService::class)->archiveTable('tasks', null, true);

        // [archived, skipped, failed], the item still in task_checklists, its archive copies
        $this->assertSame(
            [[0, 1, 0], 1, 0],
            [
                [$result->archived, $result->skipped, $result->failed],
                DB::table('task_checklists')->where('record_id', $item)->count(),
                DB::table('task_checklists_archive')->where('original_record_id', $item)->count(),
            ],
            $result->message,
        );
    }

    #[Test]
    public function test_the_re_read_locks_the_row_for_update_on_mysql_and_is_a_plain_select_on_sqlite(): void
    {
        $id = $this->deletedNote('Locked');
        $reread = DB::table('notes')->where('record_id', $id)->toSql();
        $seen = [];
        DB::listen(function (QueryExecuted $query) use (&$seen, $reread): void {
            if (str_starts_with($query->sql, $reread)) {
                $seen[] = $query->sql;
            }
        });

        app(ArchiveService::class)->archiveTable('notes', self::PART, true);

        // the re-read's end: MySQL's grammar adds FOR UPDATE, SQLite's no lock clause (the write lock holds)
        $this->assertSame(
            [DB::getDriverName() === 'mysql' ? 'limit 1 for update' : 'limit 1'],
            array_map(static fn (string $sql): string => substr($sql, (int) strrpos($sql, 'limit 1')), $seen),
            implode(' ; ', $seen),
        );
    }

    #[Test]
    public function test_archive_records_shows_the_skipped_count_beside_archived_and_failed(): void
    {
        $restored = $this->deletedNote('Restored');
        $this->deletedNote('Archived');
        $this->afterTheBatchRead(function () use ($restored): void {
            DB::table('notes')->where('record_id', $restored)->update(['deleted' => false, 'updated_at' => now()]);
        });

        $exit = Artisan::call('archive:records', [
            '--table' => 'notes', '--partition' => self::PART, '--ignore-retention' => true, '--force' => true,
        ]);
        $output = Artisan::output();
        // the results table's row: | notes | archived | skipped | failed | status |
        preg_match('/^\|\s*notes\s*\|\s*(\d+)\s*\|\s*(\d+)\s*\|\s*(\d+)\s*\|\s*(\S+)\s*\|\s*$/m', $output, $row);

        $this->assertSame(
            [0, ['1', '1', '0', 'OK'], true],
            [$exit, array_slice($row, 1), str_contains($output, 'Total skipped: 1')],
            $output,
        );
    }

    /** Runs $insert with the connection's foreign key checks off (SQLite: deferred to a commit that never comes). */
    private function withoutForeignKeyChecks(\Closure $insert): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA defer_foreign_keys = ON');
            $insert();

            return;
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $insert();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
}
