<?php

namespace NewSolari\Core\Tests\Feature\Deletion;

require_once __DIR__.'/../../Support/WindowWorld.php';

use NewSolari\Core\Tests\Support\WindowWorld;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * POST /api/recently-deleted/{type}/{id}/restore restores inside one transaction of its controller
 * (RecentlyDeletedController::restore), which reads first: whether the type opens to the caller, then
 * the record under its row lock (nothing on SQLite), and only then the restore writes. The record's own
 * restore (DeletionLedger::restoring) is nested in it, so its lock comes too late: the controller's
 * transaction takes the write lock first (WriteLock::transaction). On a FILE SQLite database with
 * production's settings (SqliteWriteWindow) another connection's commit right after the first read
 * cannot happen (it waits), and the restore answers 200. Without it the other connection committed, the
 * restore's write failed at once ("database is locked") and the route answered 500 'Failed to restore
 * the record'.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class RecentlyDeletedRestoreTakesTheWriteLockFirstTest extends TestCase
{
    use WindowWorld;

    #[Test]
    public function test_a_restore_through_its_route_is_stored_while_another_connection_writes_after_its_first_read(): void
    {
        $this->openSqliteWindow('rd');
        $owner = $this->windowWorld();
        $note = $this->windowNote();
        $this->assertTrue($note->delete());
        $this->commitFromAnotherConnectionAfter(self::firstRead());

        $response = $this->authenticateAs($owner)->postJson('/api/recently-deleted/notes/'.$note->record_id.'/restore');

        $this->assertSame(
            [200, false, 'waits for the lock', ['after']],
            [
                $response->getStatusCode(),
                (bool) $this->otherSqliteConnection()->table('notes')->where('record_id', $note->record_id)->value('deleted'),
                $this->otherConnectionsWrite(),
                $this->otherConnectionWritesAfter(),
            ],
            (string) $response->getContent(),
        );
    }
}
