<?php

namespace NewSolari\Core\Tests\Feature\Entity;

require_once __DIR__.'/../../Support/WindowWorld.php';

use Illuminate\Database\QueryException;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Entity\Models\RecordShare;
use NewSolari\Core\Tests\Support\WindowWorld;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Shareable::shareWith() and unshareWith() and HasUnifiedRelationships::attachEntity() are transactions
 * that read first: the recipient's share rows, the share to revoke, the link in either direction (their
 * SELECT ... FOR UPDATE, nothing on SQLite), then the write. On a FILE SQLite database with production's
 * settings (SqliteWriteWindow) each takes the write lock first (WriteLock::transaction), so another
 * connection's commit right after that read cannot happen (it waits) and the share or link is stored.
 * Without it the other connection committed and the write failed at once ("database is locked").
 */
#[RequiresPhpExtension('pdo_sqlite')]
class ShareAndLinkTakeTheWriteLockFirstTest extends TestCase
{
    use WindowWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSqliteWindow('sl');
        $this->windowWorld();
    }

    #[Test]
    public function test_a_share_is_stored_while_another_connection_writes_after_its_lookup(): void
    {
        $note = $this->windowNote();
        $this->commitFromAnotherConnectionAfter('select * from "record_shares"');

        $outcome = $this->outcome(fn (): string => $note->shareWith($this->windowMember(), $this->windowOwner())::class);

        $this->assertSame(
            [RecordShare::class, 1, 'waits for the lock', ['after']],
            [$outcome, $this->otherSqliteConnection()->table('record_shares')->where('deleted', false)->count(), $this->otherConnectionsWrite(), $this->otherConnectionWritesAfter()],
        );
    }

    #[Test]
    public function test_a_revocation_is_stored_while_another_connection_writes_after_its_lookup(): void
    {
        $note = $this->windowNote();
        $note->shareWith($this->windowMember(), $this->windowOwner());
        $this->commitFromAnotherConnectionAfter('select * from "record_shares"');

        $outcome = $this->outcome(fn (): string => $note->unshareWith($this->windowMember(), $this->windowOwner()) ? 'revoked' : 'not revoked');

        $this->assertSame(
            ['revoked', 0, 'waits for the lock', ['after']],
            [$outcome, $this->otherSqliteConnection()->table('record_shares')->where('deleted', false)->count(), $this->otherConnectionsWrite(), $this->otherConnectionWritesAfter()],
        );
    }

    #[Test]
    public function test_a_link_is_stored_while_another_connection_writes_after_its_lookup(): void
    {
        $note = $this->windowNote('From');
        $target = $this->windowNote('To');
        $this->commitFromAnotherConnectionAfter('select * from "entity_relationships"');

        $outcome = $this->outcome(fn (): string => $note->attachEntity($target, 'related_to', [], ['created_by' => self::WINDOW_OWNER])::class);

        $this->assertSame(
            [EntityRelationship::class, 1, 'waits for the lock', ['after']],
            [$outcome, $this->otherSqliteConnection()->table('entity_relationships')->count(), $this->otherConnectionsWrite(), $this->otherConnectionWritesAfter()],
        );
    }

    /** @param \Closure(): string $act */
    private function outcome(\Closure $act): string
    {
        try {
            return $act();
        } catch (QueryException $e) {
            return str_contains($e->getMessage(), 'database is locked') ? 'database is locked' : $e->getMessage();
        }
    }
}
