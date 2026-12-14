<?php

namespace NewSolari\Core\Tests\Feature\Entity;

require_once __DIR__.'/../../Support/ContractUser.php';

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\Models\RecordShare;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;
use Tests\TestCase;

/**
 * Sharing and unsharing read the recipient's rows of the record locked for update, inside their
 * transaction, on a database that has row locks (Shareable::shareWith() and unshareWith();
 * MUT8-CORE, 2026-12-08: their lock survivors), so two shares to one user at once cannot both find
 * no row and both insert one, and an unshare cannot revoke a row another request is changing. SQLite
 * has no row locks: the code asks for the lock unless the default connection is named 'sqlite'.
 *
 * On MySQL the SQL itself must end "for update". On SQLite the test serves a default connection
 * named 'mysql' from the test database, with a grammar that records each lock a query asks for (as
 * MySQL's grammar would compile it into the SQL), and gives the name back afterwards.
 */
class ShareLocksRecipientRowsTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'p-share-locks';

    private const OWNER = 'u-locks-owner';

    private const R1 = 'u-locks-r1';

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => self::P, 'name' => 'Share locks']);
        foreach ([self::OWNER, self::R1] as $id) {
            IdentityUser::create([
                'record_id' => $id, 'partition_id' => self::P, 'username' => str_replace('-', '_', substr($id, 2)),
                'email' => $id.'@example.com', 'password_hash' => 'password', 'is_active' => true,
            ]);
        }
    }

    public function test_sharing_reads_the_recipients_rows_locked_for_update_where_the_database_has_row_locks(): void
    {
        $note = $this->note();

        [$locks, $share] = $this->locksAsked(fn (): RecordShare => $note->shareWith($this->recipient(), $this->owner()));

        $this->assertSame([['record_shares', true]], $locks, 'one read, of record_shares, locked for update');
        $this->assertSame(self::R1, $share->shared_with_user_id, 'and the share is made');
    }

    public function test_unsharing_reads_the_recipients_live_row_locked_for_update_where_the_database_has_row_locks(): void
    {
        $note = $this->note();
        $share = $note->shareWith($this->recipient(), $this->owner());

        [$locks, $revoked] = $this->locksAsked(fn (): bool => $note->unshareWith($this->recipient(), $this->owner()));

        $this->assertSame([['record_shares', true]], $locks, 'one read, of record_shares, locked for update');
        $this->assertTrue($revoked);
        $this->assertTrue((bool) RecordShare::withoutGlobalScopes()->findOrFail($share->record_id)->deleted, 'and the share is revoked');
    }

    /**
     * Run $act and list the locks its queries asked for: [table, lock] (true: for update).
     *
     * @template T
     *
     * @param  callable(): T  $act
     * @return array{0: list<array{0: mixed, 1: mixed}>, 1: T}
     */
    private function locksAsked(callable $act): array
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $locks = [];
            DB::listen(function (QueryExecuted $query) use (&$locks): void {
                $sql = strtolower($query->sql);
                if (str_starts_with($sql, 'select') && str_ends_with($sql, 'for update')
                    && preg_match('/ from `([^`]+)`/', $sql, $m) === 1) {
                    $locks[] = [$m[1], true];
                }
            });
            $result = $act();

            return [$locks, $result];
        }

        $this->assertSame('sqlite', config('database.default'));
        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $recorded = new \ArrayObject;
        $connection->setQueryGrammar(new LockRecordingGrammar($connection, $recorded));
        $this->app['db']->extend('mysql', fn (): Connection => $connection);
        config(['database.default' => 'mysql']);
        try {
            $result = $act();
        } finally {
            config(['database.default' => 'sqlite']);
            $connection->setQueryGrammar($grammar);
        }

        return [array_values($recorded->getArrayCopy()), $result];
    }

    private function note(): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::P, 'created_by' => self::OWNER,
            'title' => 'Locked', 'content' => 'body', 'is_public' => false,
        ])->save();

        return $note;
    }

    private function recipient(): ContractUser
    {
        return new ContractUser(self::R1, self::P);
    }

    private function owner(): ContractUser
    {
        return new ContractUser(self::OWNER, self::P);
    }
}

/** SQLite's grammar, recording the lock each query asks for (SQLite compiles none into the SQL). */
class LockRecordingGrammar extends SQLiteGrammar
{
    /** @param \ArrayObject<int, array{0: mixed, 1: mixed}> $locks */
    public function __construct(Connection $connection, private \ArrayObject $locks)
    {
        parent::__construct($connection);
    }

    /**
     * @param  bool|string  $value
     * @return string
     */
    protected function compileLock(Builder $query, $value)
    {
        $this->locks[] = [$query->from, $value];

        return parent::compileLock($query, $value);
    }
}
