<?php

namespace NewSolari\Core\Database;

use Illuminate\Database\Connection;
use Illuminate\Queue\Connectors\DatabaseConnector;

/**
 * The 'database' queue connector, as Laravel's DatabaseConnector::connect() (v12.74: the same arguments),
 * making LockFirstDatabaseQueue in place of DatabaseQueue. CoreServiceProvider registers it; the test
 * DatabaseDriversTakeTheWriteLockFirstTest compares what it makes with what the framework makes, so a
 * framework upgrade that changes connect() fails there. One difference, on purpose: a missing
 * after_commit is false here where the framework passes null; Queue::shouldDispatchAfterCommit() answers
 * false for both (isset() of null is false, and then it answers false).
 */
final class LockFirstDatabaseConnector extends DatabaseConnector
{
    /**
     * @param  array<array-key, mixed>  $config  the connection's entry of config/queue.php
     * @return LockFirstDatabaseQueue
     */
    public function connect(array $config)
    {
        /** @var array{connection?: string|null, table: string, queue: string, retry_after?: int|null, after_commit?: bool|null} $config as the framework reads it */
        /** @var Connection $connection the database manager's: an Illuminate connection */
        $connection = $this->connections->connection($config['connection'] ?? null);

        return new LockFirstDatabaseQueue(
            $connection,
            $config['table'],
            $config['queue'],
            $config['retry_after'] ?? 60,
            $config['after_commit'] ?? false
        );
    }
}
