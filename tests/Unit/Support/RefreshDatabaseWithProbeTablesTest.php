<?php

namespace NewSolari\Core\Tests\Unit\Support;

require_once __DIR__.'/../../Support/RefreshDatabaseWithProbeTables.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Tests\Support\RefreshDatabaseWithProbeTables;
use PHPUnit\Framework\Attributes\Depends;
use Tests\TestCase;

/**
 * RefreshDatabaseWithProbeTables (Q8): a test with tables of its own runs inside its transaction on
 * MySQL too - its tables made before the transaction, a savepoint's rollback undoing what it wrote (on
 * MySQL with the table made inside the transaction it failed, "SAVEPOINT trans2 does not exist") - and
 * the next test finds the database as migrated (RefreshDatabase does not migrate it afresh), without the
 * tables and without the rows.
 *
 * The second test depends on the first: it reads what the first left (run alone, it is skipped).
 */
class RefreshDatabaseWithProbeTablesTest extends TestCase
{
    use RefreshDatabaseWithProbeTables;

    private const TABLE = 'fixture_probe_rows';

    private const ROW = 'fixture-probe-cache-row';

    /** RefreshDatabaseState::$migrated when the starting test's refresh began */
    private static ?bool $migratedAtRefresh = null;

    protected function beforeRefreshingDatabase(): void
    {
        self::$migratedAtRefresh = RefreshDatabaseState::$migrated;
    }

    protected function probeTables(): array
    {
        if ($this->name() !== 'test_a_test_runs_inside_its_transaction_with_its_tables_made_before_it') {
            return [];
        }

        return [
            self::TABLE => function (Blueprint $table): void {
                $table->string('id')->primary();
            },
            self::TABLE.'_children' => function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('row_id');
                $table->foreign('row_id')->references('id')->on(self::TABLE);
            },
        ];
    }

    public function test_a_test_runs_inside_its_transaction_with_its_tables_made_before_it(): void
    {
        $connection = DB::connection();
        $this->assertTrue(Schema::hasTable(self::TABLE) && Schema::hasTable(self::TABLE.'_children'), 'made in order (the child names its parent)');
        $this->assertTrue($connection->getPdo()->inTransaction(), 'the test\'s transaction is open: no DDL committed it');
        $this->assertSame(1, $connection->transactionLevel());

        DB::table(self::TABLE)->insert(['id' => 'kept']);
        DB::table('cache')->insert(['key' => self::ROW, 'value' => 'x', 'expiration' => 0]);
        try {
            DB::transaction(function (): void {
                DB::table(self::TABLE)->insert(['id' => 'undone']);

                throw new \RuntimeException('refused inside');
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('refused inside', $e->getMessage(), 'the savepoint was rolled back (not PDOException 1305)');
        }

        $this->assertSame(['kept'], DB::table(self::TABLE)->pluck('id')->all(), 'the savepoint\'s row undone, the test\'s own kept');
    }

    #[Depends('test_a_test_runs_inside_its_transaction_with_its_tables_made_before_it')]
    public function test_the_next_test_finds_the_database_as_migrated_without_the_tables_or_the_rows(): void
    {
        $this->assertTrue(self::$migratedAtRefresh, 'RefreshDatabase found the database as migrated: it did not migrate it afresh');
        $this->assertFalse(Schema::hasTable(self::TABLE), 'dropped');
        $this->assertFalse(Schema::hasTable(self::TABLE.'_children'), 'dropped (first: it names the other)');
        $this->assertSame(0, DB::table('cache')->where('key', self::ROW)->count(), 'the first test\'s row was rolled back');
    }
}
