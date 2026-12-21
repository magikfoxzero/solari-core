<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Support/WindowWorld.php';

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Tests\Support\WindowWorld;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The archive's move of a record (ArchiveService::archiveBatch()'s transaction,
 * WriteLock::transactionOn(DB::connection(), $sourceTable, 'record_id', ...)) starts with the write lock
 * on the table it archives, naming record_id, the column the move's own delete names. Then the row's
 * re-read (ArchiveService::stillSelected(), since REVIEW-SCORE2 round 5: the row as it is now, still as
 * the batch selected it), then the archive copy's INSERT. This pins the statements, as
 * GdprPurgeLocksThePurgedTableTest pins the record purge's. With a plain DB::transaction there the
 * transaction's first statement is that re-read (round 4: the INSERT) (REVIEW-SCORE2 M1, 2026-12-20:
 * until this test nothing checked the batch's lock). On the probe's SQLite file (SqliteWriteWindow)
 * under either suite; on MySQL the lock is no statement (WriteLockTransactionTest). coverage/core.md
 * CORE-96, CORE-97.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class ArchiveMoveLocksTheArchivedTableTest extends TestCase
{
    use WindowWorld;

    #[Test]
    public function test_a_records_move_to_the_archive_starts_with_the_lock_on_the_table_it_archives(): void
    {
        $this->openSqliteWindow('am');
        $this->windowWorld();
        $note = $this->windowNote();
        $note->delete();
        $inTransaction = [];
        DB::listen(function (QueryExecuted $query) use (&$inTransaction): void {
            if ($query->connectionName === 'am_a' && $query->connection->transactionLevel() >= 1) {
                $inTransaction[] = $query->sql;
            }
        });

        $result = app(ArchiveService::class)->archiveTable('notes', self::WINDOW_PARTITION, true);

        // [archived, the row left in notes, its archive copies, the move's first statement: the lock,
        // on notes; its second: the row's re-read; its third: the archive copy]
        $this->assertSame(
            [1, 0, 1, 'update "notes" set "record_id" = "record_id" where 0 = 1', true, true],
            [
                $result->archived,
                DB::table('notes')->where('record_id', $note->record_id)->count(),
                DB::table('notes_archive')->where('original_record_id', $note->record_id)->count(),
                $inTransaction[0] ?? null,
                str_starts_with($inTransaction[1] ?? '', 'select * from "notes" where "record_id" = ?'),
                str_starts_with($inTransaction[2] ?? '', 'insert into "notes_archive"'),
            ],
            $result->message.' | '.implode(' ; ', array_slice($inTransaction, 0, 3)),
        );
    }
}
