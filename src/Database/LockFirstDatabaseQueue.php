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
 *   framework's own transaction (pop() is not wrapped: its catch, which fails the job, runs outside it, and
 *   in a wrapper of ours would be rolled back); an empty queue's poll ends before, on a read (pop(), below).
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

    /**
     * On SQLite, outside a transaction, a poll first reads whether the queue has a job to take; an empty one ends
     * there, with no write lock (W8A CORE, 2026-12-21; BACKLOG "SQLite: core's LockFirstDatabaseQueue takes the
     * write lock on every poll"). Measured before, a writer in a loop beside empty-queue workers: at the stack's
     * --sleep=3 the writer's throughput and 99th percentile were unchanged within noise, but its worst commit took
     * 141-229 ms (45-62 ms with the framework's read-first pop), a poll's 99th percentile 1 to 1.8 s with 4 to 16
     * workers (43-58 ms), and 6 polls of 64 workers failed "database is locked" after busy_timeout; at --sleep=0
     * the writer's 14,600 a second alone fell to 2,300 with 4 workers (12,150 read first) and with 16 from the
     * read-first pop's 3,950 to 1,070. A job found goes to the framework's pop(), which reads the queue again under
     * the lock (getNextAvailableJob() above): a job another worker took in between is not there any more, so no job
     * is taken twice. Nested in a transaction, or on any other driver, pop() is the framework's (there a read
     * before the lock would open the snapshot the lock cures; MySQL's pop locks with FOR UPDATE SKIP LOCKED).
     *
     * @param  string|null  $queue
     * @return \Illuminate\Contracts\Queue\Job|null
     */
    public function pop($queue = null)
    {
        if ($this->database->getDriverName() === 'sqlite' && $this->database->transactionLevel() === 0 && ! $this->hasJobToTake($queue)) {
            return null;
        }

        return parent::pop($queue);
    }

    /** What getNextAvailableJob() would find, as a read alone: an available job, or a reserved one whose reservation expired. */
    private function hasJobToTake(?string $queue): bool
    {
        return $this->database->table($this->table)
            ->where('queue', $this->getQueue($queue))
            ->where(function (\Illuminate\Database\Query\Builder $query): void {
                $this->isAvailable($query);
                $this->isReservedButExpired($query);
            })
            ->exists();
    }
}
