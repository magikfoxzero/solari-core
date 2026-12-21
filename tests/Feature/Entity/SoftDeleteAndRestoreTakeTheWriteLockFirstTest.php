<?php

namespace NewSolari\Core\Tests\Feature\Entity;

require_once __DIR__.'/../../Support/WindowWorld.php';

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Tests\Support\WindowWorld;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every soft delete and every restore is a transaction of core's DeletionLedger (deleting() and
 * restoring()), and its first statements are the record's listeners, which read: HasUnifiedRelationships'
 * and Shareable's 'deleting' listeners look up the record's links and shares before the delete writes; a
 * 'restoring' listener reads (tasks' lockForRestore()) before the restore writes. On a FILE SQLite
 * database with production's settings (SqliteWriteWindow) the ledger's transaction takes the write lock
 * first (WriteLock::transaction), so another connection's commit right after that read cannot happen (it
 * waits) and the delete or restore is stored. Without it the read only opened a snapshot, the other
 * connection committed, and the record's save failed at once ("database is locked"): a 500 for every
 * soft delete of a record with links or shares (SQLITE-SWEEP-PLAN finding 2).
 */
#[RequiresPhpExtension('pdo_sqlite')]
class SoftDeleteAndRestoreTakeTheWriteLockFirstTest extends TestCase
{
    use WindowWorld;

    private IdentityUser $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSqliteWindow('sd');
        $this->owner = $this->windowWorld();
    }

    #[Test]
    public function test_a_delete_through_its_route_is_stored_while_another_connection_writes_after_its_listeners_read(): void
    {
        $note = $this->windowNote();
        // the 'deleting' listeners' reads (HasUnifiedRelationships, Shareable), inside the delete's transaction
        $this->commitFromAnotherConnectionAfter(static fn (QueryExecuted $q): bool => str_starts_with($q->sql, 'select')
            && (str_contains($q->sql, 'from "entity_relationships"') || str_contains($q->sql, 'from "record_shares"')));

        $response = $this->authenticateAs($this->owner)->deleteJson('/api/notes/'.$note->record_id);

        $this->assertSame(
            [200, true, null, 'waits for the lock', ['after']],
            [
                $response->getStatusCode(),
                (bool) $this->otherSqliteConnection()->table('notes')->where('record_id', $note->record_id)->value('deleted'),
                $this->loggedError('Delete failed'),
                $this->otherConnectionsWrite(),
                $this->otherConnectionWritesAfter(),
            ],
        );
    }

    #[Test]
    public function test_a_restore_is_stored_while_another_connection_writes_after_a_restoring_listener_reads(): void
    {
        $note = $this->windowNote();
        $this->assertTrue($note->delete());
        // a 'restoring' listener that reads, as tasks' lockForRestore() does
        Note::restoring(static function (Note $restoring): void {
            DB::table('notes')->where('record_id', $restoring->record_id)->exists();
        });
        $this->commitFromAnotherConnectionAfter('select exists(select * from "notes"');

        try {
            $restored = $note->restore();
        } catch (QueryException $e) {
            $restored = str_contains($e->getMessage(), 'database is locked') ? 'database is locked' : $e->getMessage();
        }

        $this->assertSame(
            [true, false, 'waits for the lock', ['after']],
            [
                $restored,
                (bool) $this->otherSqliteConnection()->table('notes')->where('record_id', $note->record_id)->value('deleted'),
                $this->otherConnectionsWrite(),
                $this->otherConnectionWritesAfter(),
            ],
        );
    }
}
