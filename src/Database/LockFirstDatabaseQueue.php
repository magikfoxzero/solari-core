<?php

namespace NewSolari\Core\Database;

use Illuminate\Queue\DatabaseQueue;

/**
 * The framework's database queue, whose transactions take SQLite's write lock first (SQLITE-SWEEP-PLAN
 * finding 3 and Q3a; WriteLock). Made by LockFirstDatabaseConnector, which CoreServiceProvider registers
 * for the driver 'database' (QUEUE_CONNECTION=database, webos/.env.example).
 *
 * DatabaseQueue's three transactions read first: pop() selects the next job and then reserves it;
 * deleteReserved() and deleteAndRelease() find the job and then delete it. On SQLite a commit by another
 * connection in between made the write fail at once ("database is locked"); in pop() the framework then
 * marks the job it had read as FAILED (its catch for an invalid job, #58978), so a sound job was lost to a
 * write elsewhere. On any other driver nothing changes.
 *
 * - pop(): its transaction's first statement is getNextAvailableJob(), so the lock goes there, inside the
 *   framework's own transaction. pop() is not wrapped: its catch (which fails the job) runs outside its
 *   transaction, and inside a wrapper of ours that work would be rolled back with it.
 * - deleteReserved(), deleteAndRelease(): no such hook, and no catch: each runs inside WriteLock::around()
 *   (SQLite only; the framework's transaction becomes a savepoint of ours).
 */
final class LockFirstDatabaseQueue extends DatabaseQueue
{
    /**
     * @param  string|null  $queue
     * @return \Illuminate\Queue\Jobs\DatabaseJobRecord|null
     */
    protected function getNextAvailableJob($queue)
    {
        WriteLock::takeFirstOn($this->database, $this->table, 'id');

        return parent::getNextAvailableJob($queue);
    }

    /**
     * @param  string  $queue
     * @param  string  $id
     * @return void
     */
    public function deleteReserved($queue, $id)
    {
        WriteLock::around($this->database, $this->table, 'id', fn () => parent::deleteReserved($queue, $id));
    }

    /**
     * @param  string  $queue
     * @param  \Illuminate\Queue\Jobs\DatabaseJob  $job
     * @param  int  $delay
     * @return void
     */
    public function deleteAndRelease($queue, $job, $delay)
    {
        WriteLock::around($this->database, $this->table, 'id', fn () => parent::deleteAndRelease($queue, $job, $delay));
    }
}
