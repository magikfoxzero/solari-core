<?php

namespace NewSolari\Core\Tests\Property\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * RefreshDatabase without its transaction around the test, for a property whose code under test
 * opens DB::transaction() and must really commit (after-commit callbacks, a commit's own effects),
 * over many iterations in one test method. Use it instead of `use RefreshDatabase;`.
 *
 * Why: inside RefreshDatabase's transaction every DB::transaction() of the code is a nested one,
 * and Laravel keeps each of them until the outer transaction ends: ManagesTransactions::commit()
 * releases no savepoint (it commits only at level 1; SQLite stacks the savepoints), and the
 * DatabaseTransactionsManager keeps every committed child, copying that list on each commit.
 * A deep run's thousands of iterations then grow without bound - event-planning's recurring events
 * (2026-11-30): 184 -> 692 MB and 23.5 -> 67 s per 500 iterations at 3,000; at 15,000, 1.9 GB and
 * killed after 1 h 30 min. Without the wrapping transaction: flat at 83 MB, 21 s per 500.
 *
 * What it costs: nothing rolls back. Each iteration deletes what it wrote (or uses ids no other
 * iteration uses), rows made in setUp() stay for the test, and the next test migrates a fresh
 * database (RefreshDatabaseState::$migrated is cleared when this test's application goes).
 * When the code's commits need not happen, PropertyIterationsRollBack is simpler: the iteration in
 * a savepoint of the test's transaction, rolled back and released.
 *
 * It also never seeds: Eris keeps its random seed in $seed, which RefreshDatabase reads as "seed
 * the database" (migrate:fresh --seed looked for a DatabaseSeeder the services do not have).
 */
trait PropertyRunsOutsideTestTransaction
{
    use RefreshDatabase;

    /** No transaction around the test; the next test starts from a freshly migrated database. */
    public function beginDatabaseTransaction()
    {
        $this->beforeApplicationDestroyed(static function (): void {
            RefreshDatabaseState::$migrated = false;
        });
    }

    protected function shouldSeed()
    {
        return false;
    }
}
