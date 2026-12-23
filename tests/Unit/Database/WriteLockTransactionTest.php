<?php

namespace NewSolari\Core\Tests\Unit\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Database\WriteLock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * WriteLock::transaction() / begin() / around() on a FILE SQLite database with production's settings
 * (Testing\SqliteWriteWindow): the write lock is the transaction's first statement, so after the
 * transaction's first read another connection cannot commit (it waits: here it gives up after its own
 * 100 ms) and the transaction's write is stored. Without the lock the read only opened a snapshot, the
 * other connection committed, and the write failed at once ("database is locked"). The API of the uniform
 * rule (SQLITE-SWEEP-PLAN Q1a): its mutants are killed here once, not at each converted site.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class WriteLockTransactionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->openSqliteWindow('wlt', migrate: false);
        Schema::connection('wlt_a')->create('wlt_items', function (Blueprint $t): void {
            $t->string('record_id')->primary();
            $t->string('name');
        });
        DB::connection('wlt_a')->table('wlt_items')->insert(['record_id' => 'i1', 'name' => 'Original']);
    }

    /** @return array<string, array{0: string}> [how the lock is named: a model instance, a model class, a class nested in an outer WriteLock::transaction, a table (transactionOn())] */
    public static function shapes(): array
    {
        return [
            'outermost, a model' => ['instance'],
            'outermost, a model class' => ['class'],
            'nested in WriteLock::transaction' => ['nested'],
            'outermost, a table (transactionOn)' => ['table'],
        ];
    }

    #[Test]
    #[DataProvider('shapes')]
    public function test_transaction_takes_the_lock_before_its_first_read_and_its_write_is_stored(string $shape): void
    {
        $this->commitFromAnotherConnectionAfter('select * from "wlt_items"');
        $work = function (Connection $connection): string {
            $item = WltItem::query()->findOrFail('i1');   // the read: the window opens here
            $item->setAttribute('name', 'Renamed');
            $item->save();

            return $connection->getName() ?? '';
        };
        $rename = fn (): string => match ($shape) {
            'instance' => WriteLock::transaction(new WltItem, $work),
            'table' => WriteLock::transactionOn(DB::connection('wlt_a'), 'wlt_items', 'record_id', $work),
            default => WriteLock::transaction(WltItem::class, $work),
        };

        try {
            $result = $shape === 'nested' ? WriteLock::transaction(WltItem::class, $rename) : $rename();
        } catch (QueryException $e) {
            $result = str_contains($e->getMessage(), 'database is locked') ? 'database is locked' : $e->getMessage();
        }

        $this->assertSame(
            ['wlt_a', 'Renamed', 'waits for the lock', ['after']],
            [$result, $this->otherSqliteConnection()->table('wlt_items')->value('name'), $this->otherConnectionsWrite(), $this->otherConnectionWritesAfter()],
        );
    }

    #[Test]
    public function test_a_retried_transaction_takes_the_lock_again_first(): void
    {
        $locks = 0;
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if ($query->sql === 'update "wlt_items" set "record_id" = "record_id" where 0 = 1') {
                $locks++;
            }
        });
        $attempt = 0;

        $result = WriteLock::transaction(WltItem::class, function () use (&$attempt): int {
            $attempt++;
            if ($attempt === 1) {
                // a concurrency error: Laravel retries the outermost transaction
                throw new QueryException('wlt_a', 'update', [], new \PDOException('database is locked'));
            }

            return $attempt;
        }, 2);

        $this->assertSame([2, 2], [$result, $locks]);
    }

    /** @return array<string, array{0: string}> */
    public static function withDefaultAttempts(): array
    {
        return ['transaction()' => ['transaction'], 'transactionOn()' => ['transactionOn']];
    }

    /** Without $attempts a transaction is tried once, as DB::transaction()'s: a concurrency error is not retried. */
    #[Test]
    #[DataProvider('withDefaultAttempts')]
    public function test_by_default_a_concurrency_error_is_not_retried(string $method): void
    {
        $attempt = 0;
        $work = function () use (&$attempt): never {
            $attempt++;

            throw new QueryException('wlt_a', 'update', [], new \PDOException('database is locked'));
        };
        try {
            if ($method === 'transaction') {
                WriteLock::transaction(WltItem::class, $work);
            } else {
                WriteLock::transactionOn(DB::connection('wlt_a'), 'wlt_items', 'record_id', $work);
            }
            $failed = 'no exception';
        } catch (QueryException $e) {
            $failed = $e->getPrevious()?->getMessage() ?? $e->getMessage();
        }

        $this->assertSame(['database is locked', 1], [$failed, $attempt]);
    }

    #[Test]
    public function test_begin_takes_the_lock_first_and_the_callers_commit_stores_the_write(): void
    {
        $this->commitFromAnotherConnectionAfter('select * from "wlt_items"');
        $connection = DB::connection('wlt_a');

        WriteLock::begin(WltItem::class);
        $item = WltItem::query()->findOrFail('i1');
        $item->setAttribute('name', 'Begun');
        try {
            $item->save();
            $connection->commit();
            $stored = 'stored';
        } catch (QueryException $e) {
            $connection->rollBack();
            $stored = str_contains($e->getMessage(), 'database is locked') ? 'database is locked' : $e->getMessage();
        }

        $this->assertSame(
            ['stored', 'Begun', 'waits for the lock', ['after'], 0],
            [$stored, $this->otherSqliteConnection()->table('wlt_items')->value('name'), $this->otherConnectionsWrite(), $this->otherConnectionWritesAfter(), $connection->transactionLevel()],
        );
    }

    #[Test]
    public function test_when_begins_lock_fails_the_transaction_it_began_is_rolled_back(): void
    {
        // wlt_a holds the write lock; begin() on wlt_b (busy_timeout 100) cannot take it
        $holder = DB::connection('wlt_a');
        $holder->beginTransaction();
        $holder->table('wlt_items')->insert(['record_id' => 'held', 'name' => 'Held']);
        DB::setDefaultConnection('wlt_b');
        try {
            WriteLock::begin(WltItem::class);
            $failed = 'no exception';
        } catch (QueryException $e) {
            $failed = str_contains($e->getMessage(), 'database is locked') ? 'database is locked' : $e->getMessage();
        } finally {
            DB::setDefaultConnection('wlt_a');
            $holder->rollBack();
        }

        $this->assertSame(['database is locked', 0], [$failed, DB::connection('wlt_b')->transactionLevel()]);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> [table, key column, SQLite's error] */
    public static function misspeltLocks(): array
    {
        return [
            'a misspelt table' => ['wlt_itmes', 'record_id', 'no such table: wlt_itmes'],
            'a misspelt key column' => ['wlt_items', 'recordid', 'no such column: recordid'],
        ];
    }

    /**
     * transactionOn() names its table by a string: a typo must not leave the transaction without its
     * lock. On SQLite the lock statement fails at once (before the callback runs, the transaction rolled
     * back); nothing checks for the table first and skips the lock. (On MySQL the lock is no statement:
     * the SQLite suite is where a typo shows.)
     */
    #[Test]
    #[DataProvider('misspeltLocks')]
    public function test_a_lock_that_names_a_missing_table_or_column_fails_loudly_before_its_work_runs(string $table, string $key, string $error): void
    {
        $ran = false;
        try {
            WriteLock::transactionOn(DB::connection('wlt_a'), $table, $key, function () use (&$ran): void {
                $ran = true;
            });
            $failed = 'no exception';
        } catch (QueryException $e) {
            $failed = str_contains($e->getMessage(), $error) ? $error : $e->getMessage();
        }

        $this->assertSame([$error, false, 0], [$failed, $ran, DB::connection('wlt_a')->transactionLevel()]);
    }

    #[Test]
    public function test_on_sqlite_the_lock_is_one_write_that_matches_no_row_before_anything_else_and_on_mysql_it_is_nothing(): void
    {
        $sqlite = array_column(DB::connection('wlt_a')->pretend(static function (): void {
            WriteLock::transaction(WltItem::class, static fn () => WltItem::query()->find('i1'));
            WriteLock::takeFirstOn(DB::connection('wlt_a'), 'cache', 'key');
            WriteLock::transactionOn(DB::connection('wlt_a'), 'jobs', 'id', static fn () => DB::connection('wlt_a')->table('wlt_items')->count());
        }), 'query');
        $mysql = $this->statementsOnMysql(static function (Connection $connection): void {
            WriteLock::transaction(WltItem::class, static fn () => WltItem::query()->lockForUpdate()->find('i1'));
            WriteLock::takeFirstOn($connection, 'cache', 'key');
            WriteLock::transactionOn($connection, 'jobs', 'id', static fn () => null);
        });

        // pretend() logs each statement with its bindings substituted
        $this->assertSame([
            'update "wlt_items" set "record_id" = "record_id" where 0 = 1',
            'select * from "wlt_items" where "wlt_items"."record_id" = \'i1\' limit 1',
            'update "cache" set "key" = "key" where 0 = 1',
            'update "jobs" set "id" = "id" where 0 = 1',
            'select count(*) as "aggregate" from "wlt_items"',
        ], $sqlite);
        $this->assertSame(['select * from `wlt_items` where `wlt_items`.`record_id` = \'i1\' limit 1 for update'], $mysql);
    }

    #[Test]
    public function test_around_wraps_its_work_in_a_lock_first_transaction_on_sqlite_and_runs_it_bare_elsewhere(): void
    {
        $sqlite = DB::connection('wlt_a');
        $statements = array_column($sqlite->pretend(static function (Connection $c) use (&$sqliteLevel): void {
            $sqliteLevel = WriteLock::around($c, 'jobs', 'id', static fn (): int => $c->transactionLevel());
        }), 'query');
        $mysqlLevel = null;
        $mysql = $this->statementsOnMysql(static function (Connection $c) use (&$mysqlLevel): void {
            $mysqlLevel = WriteLock::around($c, 'jobs', 'id', static fn (): int => $c->transactionLevel());
        });

        $this->assertSame(
            [1, ['update "jobs" set "id" = "id" where 0 = 1'], 0, []],
            [$sqliteLevel ?? null, $statements, $mysqlLevel, $mysql],
        );
    }
}

class WltItem extends Model
{
    protected $table = 'wlt_items';

    protected $primaryKey = 'record_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];
}
