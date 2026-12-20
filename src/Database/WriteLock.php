<?php

namespace NewSolari\Core\Database;

use Illuminate\Database\Eloquent\Model;

/**
 * Takes the database's write lock for the current transaction now, before it reads what it will write:
 * on SQLite, with a write that changes nothing; on any other driver it does nothing (there the read is a
 * SELECT ... FOR UPDATE, which locks the row).
 *
 * Why: SQLite (WAL, DEFERRED: config/database.php) compiles no FOR UPDATE, so a transaction's first read
 * takes no lock, it opens a read snapshot; a commit by another connection before the transaction's first
 * write makes that write fail at once ("database is locked", SQLITE_BUSY_SNAPSHOT; busy_timeout does not
 * wait for it). Once the transaction holds the write lock no other connection can commit, so what it
 * reads stays current; a writer that comes later waits for it under busy_timeout, as a second
 * FOR UPDATE waits on MySQL. The write is `UPDATE <table> SET <key> = <key> WHERE 0 = 1`: no row
 * matches, so no row changes, no trigger fires, and it goes past Eloquent (no event, no timestamp).
 * REVIEW8C-D F1, DECISIONS-8C.
 *
 * The cure relies on one behaviour of SQLite: that it takes its write lock for an UPDATE whose WHERE is
 * constant false. Its documentation says that a write statement starts a write transaction; it does not
 * promise that one which can match no row is never optimised into a no-op. Core's
 * LockIfLiveTakesTheWriteLockFirstTest pins it on the SQLite the suites run (outermost and nested: the
 * other connection's write must wait for the lock, and the update must be stored), and so does folders'
 * FolderRenameTakesTheWriteLockFirstTest; a SQLite upgrade that changed it fails those tests, not
 * production.
 *
 * It helps only as the transaction's FIRST statement: after a read, the snapshot is already open, and
 * this write fails the way the later one would have. SoftDeletes::lockIfLive() starts with it, so a
 * transaction whose first statement is lockIfLive() (MiniAppBase::updateDataItem()'s backstop, nested
 * or not) needs nothing more. A transaction that must read first with a locking read of its own calls
 * this first.
 */
final class WriteLock
{
    public static function takeFirst(Model $model): void
    {
        $connection = $model->getConnection();
        if ($connection->getDriverName() !== 'sqlite') {
            return;
        }
        $grammar = $connection->getQueryGrammar();
        $key = $grammar->wrap($model->getKeyName());
        $connection->update('update '.$grammar->wrapTable($model->getTable()).' set '.$key.' = '.$key.' where 0 = 1');
    }
}
