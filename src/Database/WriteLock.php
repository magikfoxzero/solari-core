<?php

namespace NewSolari\Core\Database;

use Illuminate\Database\Eloquent\Model;

/**
 * Takes the database's write lock for the current transaction now, before it reads what it will write:
 * on SQLite, with a write that changes nothing; on any other driver it does nothing (there the read is a
 * SELECT ... FOR UPDATE, which locks the row). REVIEW8C-D F1, DECISIONS-8C, SQLITE-SWEEP-PLAN.
 *
 * Why: SQLite (WAL, DEFERRED: SqliteSettings) compiles no FOR UPDATE, so a transaction's first read
 * takes no lock, it opens a read snapshot; a commit by another connection before the transaction's first
 * write makes that write fail at once ("database is locked", SQLITE_BUSY_SNAPSHOT; busy_timeout does not
 * wait for it). Once the transaction holds the write lock no other connection can commit, so what it
 * reads stays current; a writer that comes later waits for it under busy_timeout, as a second FOR UPDATE
 * waits on MySQL. The write is `UPDATE <table> SET <key> = <key> WHERE 0 = 1`: no row matches, so no row
 * changes, no trigger fires, and it goes past Eloquent. Only as the FIRST statement: after a read, the
 * snapshot is open and this write fails as the later one would have.
 *
 * THE RULE (uniform, SQLITE-SWEEP-PLAN Q1a; verification/bin/check_sqlite_write_lock.py): every
 * transaction that opens in core or module src starts with the write lock - WriteLock::transaction()
 * for DB::transaction(), WriteLock::begin() for DB::beginTransaction(), or takeFirst(), takeFirstOn()
 * or lockIfLive() (SoftDeletes; it calls takeFirst() first) as its first statement - or is ACCOUNTED in
 * the guard with a reason. Write-first ones too: one no-op UPDATE, and nesting needs no analysis (when
 * every outermost transaction locks first, no inner one sits behind a read). Not a cure: a retry (Laravel
 * retries only the outermost, and repeats the callback). Nor the config's transaction_mode, though PHP 8.5
 * makes it work: Laravel reads it from PHP 8.4 (`BEGIN IMMEDIATE TRANSACTION`), and IMMEDIATE does end the
 * read-then-write failure. Measured with two processes on PHP 8.5.14 (2026-12-23), it stays DEFERRED because
 * IMMEDIATE
 *   - locks for every transaction, one that only reads too: another connection's write waited 530 ms for a
 *     500 ms read-only transaction, 2 ms under DEFERRED;
 *   - fails at the BEGIN when busy_timeout runs out, before the callback, as a bare PDOException: no
 *     QueryException, and $attempts does not retry it, where the failure of this lock's UPDATE is retried;
 *   - is Laravel's alone: a transaction PDO begins (PDO::beginTransaction()) stays DEFERRED;
 *   - and says nothing at the site, where the rule below can be checked.
 *
 * It relies on SQLite taking its write lock for an UPDATE whose WHERE is constant false (a write
 * statement starts a write transaction; nothing promises one that can match no row is never optimised
 * away): LockIfLiveTakesTheWriteLockFirstTest, WriteLockTransactionTest and every SqliteWriteWindow probe
 * pin it on the SQLite the suites run, so a SQLite upgrade that changed it fails them, not production.
 */
final class WriteLock
{
    public static function takeFirst(Model $model): void
    {
        self::takeFirstOn($model->getConnection(), $model->getTable(), $model->getKeyName());
    }

    /**
     * Run $callback in a transaction on $on's connection whose first statement is the write lock: what
     * DB::transaction($callback, $attempts) does, with takeFirst() first. $callback gets the connection,
     * as Laravel's does. A retry ($attempts > 1: Laravel retries only the outermost transaction, on a
     * concurrency error) takes the lock again first.
     *
     * $on only names a table for the no-op write: SQLite's write lock is the whole database's, so any
     * model or model class on the transaction's connection takes the same lock. Pass the model the
     * transaction writes first where there is one; with no model at hand, transactionOn() names the
     * table the transaction writes (core's archive batch, record purge and user purge, ArchiveService:
     * the user purge names the first table it purges, found before it starts). Core's EntityRelationship
     * stands in for a table the transaction may not write at one site only, where no table is known
     * before it starts: the "recently deleted" restore (RecentlyDeletedController::restore(): the
     * record's type is resolved inside it). Every migrated database has entity_relationships; on one
     * without core's migrations that one fails at the lock ("no such table").
     *
     * @template TReturn
     *
     * @param  Model|class-string<Model>  $on
     * @param  \Closure(\Illuminate\Database\Connection): TReturn  $callback
     * @param  int<1, max>  $attempts
     * @return TReturn
     */
    public static function transaction(Model|string $on, \Closure $callback, int $attempts = 1): mixed
    {
        $model = self::model($on);

        return $model->getConnection()->transaction(static function (\Illuminate\Database\Connection $connection) use ($model, $callback): mixed {
            self::takeFirst($model);

            return $callback($connection);
        }, $attempts);
    }

    /**
     * transaction() for code with no model at hand that writes a table it names (core's archive moves
     * rows of whatever table it archives; a record's GDPR purge deletes from the table it is given): the
     * no-op write names $table and its column $key, as takeFirstOn()'s does. Prefer it to naming an
     * unrelated model: the table the transaction writes cannot be missing, where an unrelated model's
     * table can be (a database the code runs on without core's migrations, as the archive's property
     * test does).
     *
     * @template TReturn
     *
     * @param  \Closure(\Illuminate\Database\Connection): TReturn  $callback
     * @param  int<1, max>  $attempts
     * @return TReturn
     */
    public static function transactionOn(\Illuminate\Database\Connection $connection, string $table, string $key, \Closure $callback, int $attempts = 1): mixed
    {
        return $connection->transaction(static function (\Illuminate\Database\Connection $connection) use ($table, $key, $callback): mixed {
            self::takeFirstOn($connection, $table, $key);

            return $callback($connection);
        }, $attempts);
    }

    /**
     * DB::beginTransaction() on $on's connection, then the write lock as the transaction's first
     * statement ($on as for transaction()). When the lock fails (SQLite still busy after busy_timeout)
     * the transaction begun here is rolled back before the exception leaves: the usual
     * `begin(); try { ... commit(); } catch { rollBack(); }` has its try after the begin, and would leave
     * it open.
     *
     * So a lock failure leaves from begin() itself, BEFORE the site's try: a site that maps its errors in
     * that catch (its own error response, a logged message, a domain exception) never sees it, and the
     * request ends in the framework's handler (a 500, its message blanked in production). Where the catch
     * must handle a busy database too, put begin() inside the try - but only where begin() opens the
     * OUTERMOST transaction: the catch's rollBack() then finds level 0 (begin() rolled its own back) and
     * does nothing. Nested in another transaction, that rollBack() would roll back the enclosing level
     * too; there leave begin() before the try, or catch around begin() alone. Otherwise accept the 500
     * for a database still busy after busy_timeout. (REVIEW-SCORE L3; d8c-d/HELPER.md rule 1.)
     *
     * @param  Model|class-string<Model>  $on
     */
    public static function begin(Model|string $on): void
    {
        $model = self::model($on);
        $connection = $model->getConnection();
        $connection->beginTransaction();
        try {
            self::takeFirst($model);
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
    }

    /**
     * takeFirst() without a model: the no-op write names $table and its column $key (the framework's
     * cache and jobs tables: LockFirstDatabaseStore, LockFirstDatabaseQueue). The one place the lock
     * statement is built: takeFirst() passes its model's connection, table and key name here.
     */
    public static function takeFirstOn(\Illuminate\Database\Connection $connection, string $table, string $key): void
    {
        if ($connection->getDriverName() !== 'sqlite') {
            return;
        }
        $grammar = $connection->getQueryGrammar();
        $column = $grammar->wrap($key);
        $connection->update('update '.$grammar->wrapTable($table).' set '.$column.' = '.$column.' where 0 = 1');
    }

    /**
     * For code that opens its OWN transaction, reads first, and cannot be edited (the framework's
     * database cache store and queue, SQLITE-SWEEP-PLAN Q3a): on SQLite $work runs inside a transaction
     * whose first statement is the write lock (its own transaction is then a savepoint of that one); on
     * any other driver $work runs as it is, with no transaction around it - MySQL's FOR UPDATE locks
     * already, and a nested transaction there would turn a deadlock's QueryException into Laravel's
     * DeadlockException.
     *
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $work
     * @return TReturn
     */
    public static function around(\Illuminate\Database\Connection $connection, string $table, string $key, \Closure $work): mixed
    {
        if ($connection->getDriverName() !== 'sqlite') {
            return $work();
        }

        return $connection->transaction(static function () use ($connection, $table, $key, $work): mixed {
            self::takeFirstOn($connection, $table, $key);

            return $work();
        });
    }

    /**
     * @param  Model|class-string<Model>  $on
     */
    private static function model(Model|string $on): Model
    {
        return $on instanceof Model ? $on : new $on;
    }
}
