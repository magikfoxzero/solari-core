<?php

namespace NewSolari\Core\Tests\Property\Support;

use Illuminate\Support\Facades\DB;

/**
 * Each iteration of a database property in a savepoint of RefreshDatabase's transaction, rolled
 * back and released after it: every iteration starts from the rows the test set up, and the code's
 * own DB::transaction()s go with the rollback. For a property whose code under test opens
 * DB::transaction() over many iterations, where the code's commits need not really happen (its
 * after-commit callbacks do not run: nothing commits). Otherwise use
 * PropertyRunsOutsideTestTransaction.
 *
 * Why: inside RefreshDatabase's transaction each nested transaction is kept until the outer one
 * ends (no savepoint is released; the DatabaseTransactionsManager keeps every committed child), so
 * thousands of iterations grow memory and time without bound. Rolling an iteration back drops its
 * children from the manager, and the savepoint itself is released: SQLite and MySQL keep a
 * savepoint rolled back to open until it is released, and iap's webhook properties had stacked
 * thousands of them (1.57 GB, about 15 times slower; 60 MB with the release, 2026-11-30).
 *
 * Usage: `use PropertyIterationsRollBack;` then, in then(): self::rolledBack(fn () => ...).
 */
trait PropertyIterationsRollBack
{
    /**
     * @template T
     *
     * @param  callable(): T  $iteration
     * @return T
     */
    protected static function rolledBack(callable $iteration): mixed
    {
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            return $iteration();
        } finally {
            DB::rollBack($level);
            if ($level > 0) {
                // ROLLBACK TO keeps the savepoint open: release it, or the next one stacks on it
                DB::unprepared('RELEASE SAVEPOINT trans'.($level + 1));
            }
        }
    }
}
