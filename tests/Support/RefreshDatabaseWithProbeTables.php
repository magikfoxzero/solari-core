<?php

namespace NewSolari\Core\Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RefreshDatabase for a test class with tables of its own (probe tables): they are made BEFORE the
 * test's transaction begins and dropped after it is rolled back, so the test runs inside its
 * transaction on MySQL too (REVIEW8C-D F5, Q8; BACKLOG, owner 2026-12-13).
 *
 * MySQL commits the open transaction at any DDL (an implicit commit). A table made inside
 * RefreshDatabase's transaction (in setUp() or in a test) left the test running in autocommit: its
 * rows committed as they were written, a rollback to a savepoint failed ("SAVEPOINT trans2 does not
 * exist", PDOException 1305), and RefreshDatabase, finding no transaction to roll back, migrated the
 * database afresh for the next test (about 10 s a test on MySQL). SQLite's DDL is transactional, so
 * there it never showed.
 *
 * - probeTables(): table => its Blueprint callback, made in that order before the test's transaction
 *   (each dropped first, in case a stopped run left it) and dropped in reverse order after it; a class
 *   whose tests need different tables can ask $this->name().
 * - The test's transaction must still be open when the test ends: a commit while it ran (DDL in its
 *   body, on MySQL) fails the test (and RefreshDatabase then migrates afresh, as it does whenever it
 *   finds no transaction).
 * - After the drop a transaction is begun again for RefreshDatabase's own callback to roll back:
 *   finding none, it would take the database for changed and migrate it afresh for the next test
 *   (MiniAppUpdateLosesToADeleteTest's fixture of 2026-12-13 did that after each of its tests).
 *   As RefreshDatabase does for its own, the rollback and the begin fire no events.
 *
 * Used by (Q8's six, and the fixture it named): MiniAppWritesAreCheckedAndLoggedTest,
 * MiniAppPrivacyChangeDeniedTest, HierarchyRulesTest, PartitionScopeDecisionsTest,
 * ReadableRecordRefusalTest, ArchiveTablesFitTest; MiniAppUpdateLosesToADeleteTest. Pinned by
 * RefreshDatabaseWithProbeTablesTest.
 *
 * Not autoloaded (the core package's tests are not in webos's autoload-dev): require_once it.
 */
trait RefreshDatabaseWithProbeTables
{
    use RefreshDatabase {
        beginDatabaseTransaction as private beginTestTransaction;
    }

    /**
     * The tables the starting test needs, made before its transaction begins.
     *
     * @return array<string, \Closure(Blueprint): void>
     */
    abstract protected function probeTables(): array;

    public function beginDatabaseTransaction(): void
    {
        $tables = $this->probeTables();
        self::dropProbeTables($tables);
        foreach ($tables as $table => $definition) {
            Schema::create($table, $definition);
        }

        // Registered before RefreshDatabase's own callback, so it runs first: that one disconnects after
        // its rollback, and a schema call after it would connect again (on SQLite's in-memory database, to
        // a new and empty one).
        $this->beforeApplicationDestroyed(function () use ($tables): void {
            $connection = DB::connection();
            $dispatcher = $connection->getEventDispatcher();
            $connection->unsetEventDispatcher();
            try {
                $open = $connection->getPdo()->inTransaction();
                $connection->rollBack(0);
                self::dropProbeTables($tables);
                if ($open) {
                    $connection->beginTransaction();
                }
            } finally {
                $connection->setEventDispatcher($dispatcher);
            }
            if (! $open) {
                $this->fail('The test\'s transaction was committed while it ran (on MySQL, DDL commits it: make the '
                    .'test\'s tables in probeTables()); its rows were not rolled back.');
            }
        });

        $this->beginTestTransaction();
    }

    /** @param  array<string, mixed>  $tables */
    private static function dropProbeTables(array $tables): void
    {
        foreach (array_reverse(array_keys($tables)) as $table) {
            Schema::dropIfExists($table);
        }
    }
}
