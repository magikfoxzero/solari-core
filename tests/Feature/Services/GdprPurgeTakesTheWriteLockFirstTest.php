<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Support/WindowWorld.php';

use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Tests\Support\WindowWorld;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ArchiveService's GDPR purges are transactions that read first (RecordsPurging's listeners, the
 * cascade's and the schema's lookups), then delete. On a FILE SQLite database with production's settings
 * (SqliteWriteWindow) each takes the write lock first (WriteLock::transaction), so another connection's
 * commit right after the first read cannot happen (it waits) and the rows are gone. Without it the other
 * connection committed, the first DELETE failed at once ("database is locked"), and the purge answered
 * "GDPR purge failed" with the rows still there. (The archive's move, archiveBatch(), is not probed here:
 * ArchiveMoveLocksTheArchivedTableTest pins its statements - the lock, then the row's re-read, the copy.)
 */
#[RequiresPhpExtension('pdo_sqlite')]
class GdprPurgeTakesTheWriteLockFirstTest extends TestCase
{
    use WindowWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSqliteWindow('gp');
        $this->windowWorld();
    }

    #[Test]
    public function test_a_records_purge_is_done_while_another_connection_writes_after_its_first_read(): void
    {
        $note = $this->windowNote();
        $this->commitFromAnotherConnectionAfter(self::firstRead());

        $result = app(ArchiveService::class)->gdprPurge('notes', $note->record_id);

        $this->assertSame(
            [true, 0, 'waits for the lock', ['after']],
            [$result->success, $this->otherSqliteConnection()->table('notes')->where('record_id', $note->record_id)->count(), $this->otherConnectionsWrite(), $this->otherConnectionWritesAfter()],
            $result->message,
        );
    }

    #[Test]
    public function test_a_users_purge_is_done_while_another_connection_writes_after_its_first_read(): void
    {
        $this->windowNote('One');
        $this->windowNote('Two');
        $this->commitFromAnotherConnectionAfter(self::firstRead());

        $result = app(ArchiveService::class)->gdprPurgeByUser(self::WINDOW_OWNER);

        $this->assertSame(
            [true, 0, 'waits for the lock', ['after']],
            [$result->success, $this->otherSqliteConnection()->table('notes')->where('created_by', self::WINDOW_OWNER)->count(), $this->otherConnectionsWrite(), $this->otherConnectionWritesAfter()],
            $result->message,
        );
    }
}
