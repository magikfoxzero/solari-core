<?php

namespace NewSolari\Core\Tests\Feature\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Connectors\DatabaseConnector;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Support\Facades\Queue;
use NewSolari\Core\Database\LockFirstDatabaseConnector;
use NewSolari\Core\Database\LockFirstDatabaseQueue;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The 'database' queue on a FILE SQLite database with production's settings (SqliteWriteWindow;
 * QUEUE_CONNECTION=database, webos/.env.example): pop, delete and release take the write lock before
 * their read, so another connection's commit in between cannot happen (it waits) and the job is
 * reserved, deleted or released. With the framework's DatabaseQueue the read only opened a snapshot, the
 * other connection committed, and the write failed at once ("database is locked"); in pop() the
 * framework then failed the job it had read (SQLITE-SWEEP-PLAN finding 3, Q3a).
 */
#[RequiresPhpExtension('pdo_sqlite')]
class DatabaseQueueTakesTheWriteLockFirstTest extends TestCase
{
    private const PAYLOAD = '{"uuid":"w-1","displayName":"WindowJob","job":"WindowJob","data":[],"attempts":0}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSqliteWindow('dq', migrate: [(string) realpath(__DIR__.'/../../../database/migrations')]);
        config(['queue.connections.database.connection' => 'dq_a', 'queue.connections.database.table' => 'jobs']);
    }

    #[Test]
    public function test_pop_takes_the_lock_before_it_reads_the_next_job_and_reserves_it(): void
    {
        $queue = Queue::connection('database');
        $queue->pushRaw(self::PAYLOAD, 'default');
        $this->commitFromAnotherConnectionAfter('select * from "jobs"');

        try {
            $job = $queue->pop('default');
            $popped = $job instanceof DatabaseJob ? 'popped' : 'nothing';
        } catch (QueryException $e) {
            $popped = str_contains($e->getMessage(), 'database is locked') ? 'database is locked' : $e->getMessage();
        }

        $this->assertSame(
            ['popped', 1, 'waits for the lock', ['after']],
            [$popped, $this->otherSqliteConnection()->table('jobs')->whereNotNull('reserved_at')->count(), $this->otherConnectionsWrite(), $this->otherConnectionWritesAfter()],
        );
    }

    /** @return array<string, array{0: string, 1: int}> [what the worker does with the popped job, the jobs left] */
    public static function finishes(): array
    {
        return ['delete (deleteReserved)' => ['delete', 0], 'release (deleteAndRelease)' => ['release', 1]];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('finishes')]
    public function test_delete_and_release_take_the_lock_before_they_find_the_job(string $action, int $left): void
    {
        $queue = Queue::connection('database');
        $queue->pushRaw(self::PAYLOAD, 'default');
        $job = $queue->pop('default');
        $this->assertInstanceOf(DatabaseJob::class, $job);
        $this->commitFromAnotherConnectionAfter('select * from "jobs" where "id" = ?');   // its find()

        try {
            $action === 'delete' ? $job->delete() : $job->release(0);
            $done = 'done';
        } catch (QueryException $e) {
            $done = str_contains($e->getMessage(), 'database is locked') ? 'database is locked' : $e->getMessage();
        }

        $this->assertSame(
            ['done', $left, 'waits for the lock', ['after']],
            [$done, $this->otherSqliteConnection()->table('jobs')->count(), $this->otherConnectionsWrite(), $this->otherConnectionWritesAfter()],
        );
    }

    /**
     * An empty queue's poll reads only (W8A CORE, 2026-12-21; BACKLOG "SQLite: core's LockFirstDatabaseQueue
     * takes the write lock on every poll"): no write lock, so it neither waits for a writer nor fails when
     * one holds the lock past busy_timeout. Before, every poll took the lock first: with another connection
     * holding it, the poll on <prefix>_b (busy_timeout 100) failed "database is locked". A job of another
     * queue does not make this one non-empty.
     */
    #[Test]
    public function test_an_empty_poll_takes_no_write_lock_so_a_writer_holding_it_neither_delays_nor_fails_it(): void
    {
        Queue::connection('database')->pushRaw(self::PAYLOAD, 'other');
        $queue = new LockFirstDatabaseQueue(\Illuminate\Support\Facades\DB::connection('dq_b'), 'jobs', 'default');
        $queue->setContainer(app());
        $writer = \Illuminate\Support\Facades\DB::connection('dq_a');
        $writer->beginTransaction();
        \NewSolari\Core\Database\WriteLock::takeFirstOn($writer, 'jobs', 'id'); // another request writing
        $statements = $this->statementsOn('dq_b');

        try {
            $popped = $queue->pop('default') === null ? 'nothing' : 'a job';
        } catch (QueryException $e) {
            $popped = str_contains($e->getMessage(), 'database is locked') ? 'database is locked' : $e->getMessage();
        } finally {
            $writer->rollBack();
        }

        $this->assertSame(['nothing', []], [$popped, array_values(array_filter($statements(), static fn (string $sql): bool => ! str_starts_with($sql, 'select')))]);
    }

    /**
     * A job another poller takes between this poll's read (it saw the job) and its locked pop is not taken
     * again: the pop reads the queue again under the lock and finds nothing. The job is reserved once.
     */
    #[Test]
    public function test_a_job_another_poller_takes_after_this_polls_read_is_not_taken_twice(): void
    {
        Queue::connection('database')->pushRaw(self::PAYLOAD, 'default');
        $mine = new LockFirstDatabaseQueue(\Illuminate\Support\Facades\DB::connection('dq_a'), 'jobs', 'default');
        $other = new LockFirstDatabaseQueue(\Illuminate\Support\Facades\DB::connection('dq_b'), 'jobs', 'default');
        $mine->setContainer(app());
        $other->setContainer(app());
        $theirs = 'not run';
        \Illuminate\Support\Facades\DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use ($other, &$theirs): void {
            if ($theirs === 'not run' && $query->connectionName === 'dq_a' && $query->connection->transactionLevel() === 0
                && str_contains($query->sql, 'from "jobs"')) {
                $theirs = $other->pop('default') instanceof DatabaseJob ? 'a job' : 'nothing';
            }
        });

        $ours = $mine->pop('default') instanceof DatabaseJob ? 'a job' : 'nothing';

        $row = $this->otherSqliteConnection()->table('jobs')->first(['attempts', 'reserved_at']);
        $this->assertSame(['a job', 'nothing', 1, true], [$theirs, $ours, (int) $row?->attempts, $row?->reserved_at !== null]);
    }

    /** A job whose reservation has expired (a worker died with it) is popped again, as the framework's pop does. */
    #[Test]
    public function test_a_job_whose_reservation_expired_is_popped_again(): void
    {
        $queue = Queue::connection('database');
        $queue->pushRaw(self::PAYLOAD, 'default');
        $retryAfter = config('queue.connections.database.retry_after');
        $this->assertIsInt($retryAfter);
        $this->otherSqliteConnection()->table('jobs')->update(['reserved_at' => time() - $retryAfter - 1, 'attempts' => 1]);

        $job = $queue->pop('default');

        $this->assertInstanceOf(DatabaseJob::class, $job);
        $this->assertSame(2, $job->attempts());
    }

    /**
     * Inside a caller's transaction the pop is the framework's, the lock first, with no read before it
     * (REVIEW-CORE LOW-2): there the pre-check's read would be the transaction's first statement and open its
     * snapshot (WAL, DEFERRED), and another connection's commit after that read would fail the lock at once
     * ("database is locked"). The job is pushed before the transaction: a push inside it takes the lock itself.
     */
    #[Test]
    public function test_a_pop_inside_a_transaction_reads_nothing_before_the_lock(): void
    {
        $queue = Queue::connection('database');
        $queue->pushRaw(self::PAYLOAD, 'default');
        $this->commitFromAnotherConnectionAfter('select');   // right after the transaction's first read
        $connection = \Illuminate\Support\Facades\DB::connection('dq_a');
        $connection->beginTransaction();

        try {
            $popped = $queue->pop('default') instanceof DatabaseJob ? 'popped' : 'nothing';
            $connection->commit();
        } catch (\PDOException $e) {   // nested, the framework turns "database is locked" into a DeadlockException
            $connection->rollBack();
            $popped = str_contains($e->getMessage(), 'database is locked') ? 'database is locked' : $e->getMessage();
        }

        $this->assertSame(
            ['popped', 1, 'waits for the lock', ['after']],
            [$popped, $this->otherSqliteConnection()->table('jobs')->whereNotNull('reserved_at')->count(), $this->otherConnectionsWrite(), $this->otherConnectionWritesAfter()],
        );
    }

    /**
     * The pre-check asks what the framework's getNextAvailableJob() asks (REVIEW-CORE LOW-3): the same WHERE
     * with the same bindings, read off the statements both run. A framework upgrade that widens or narrows
     * its pop's choice of job fails this, so the pre-check can neither answer "empty" for a job the pop would
     * take (a job never run) nor send to the lock polls the pop cannot serve.
     */
    #[Test]
    public function test_the_pre_check_asks_what_the_frameworks_pop_asks(): void
    {
        $this->freezeTime();   // both read the clock: the same second
        $connection = \Illuminate\Support\Facades\DB::connection('dq_a');
        $framework = new DatabaseQueue($connection, 'jobs', 'default', 90);
        $ours = new LockFirstDatabaseQueue($connection, 'jobs', 'default', 90);
        $framework->setContainer(app());
        $ours->setContainer(app());
        $asked = $this->queriesOn('dq_a');

        (new \ReflectionMethod(DatabaseQueue::class, 'getNextAvailableJob'))->invoke($framework, 'default');
        $this->assertNull($ours->pop('default'));   // an empty queue: the pre-check alone

        $queries = $asked();
        $this->assertCount(2, $queries);
        [[$frameworkSql, $frameworkBindings], [$ourSql, $ourBindings]] = $queries;
        $frameworkWhere = preg_match('/^select \* from "jobs" where (.+) order by "id" asc limit 1$/', $frameworkSql, $f) === 1 ? $f[1] : $frameworkSql;
        $ourWhere = preg_match('/^select exists\(select \* from "jobs" where (.+)\) as "exists"$/', $ourSql, $o) === 1 ? $o[1] : $ourSql;
        $this->assertSame([$frameworkWhere, $frameworkBindings], [$ourWhere, $ourBindings]);
    }

    #[Test]
    public function test_the_database_connector_is_cores_queue_made_as_the_framework_makes_its_own(): void
    {
        $config = config('queue.connections.database');
        $this->assertIsArray($config);
        $ours = Queue::connection('database');
        $framework = (new DatabaseConnector(app('db')))->connect($config);
        $this->assertInstanceOf(DatabaseQueue::class, $framework);
        $framework->setConnectionName('database')->setConfig($config); // what QueueManager::resolve() adds to a connector's queue

        $this->assertInstanceOf(LockFirstDatabaseQueue::class, $ours);
        $this->assertSame(DatabaseQueue::class, $framework::class);
        $this->assertSame(self::shape($framework), self::shape($ours));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: int, 2: bool}> [the connection's config, retryAfter, after commit] */
    public static function queueConfigs(): array
    {
        $base = ['driver' => 'database', 'connection' => 'dq_a', 'table' => 'jobs', 'queue' => 'default'];

        return [
            'retry_after and after_commit left out' => [$base, 60, false],
            'retry_after and after_commit set' => [$base + ['retry_after' => 7, 'after_commit' => true], 7, true],
        ];
    }

    /**
     * Core's connector reads retry_after and after_commit as the framework's does (the config above
     * sets both, so the defaults are pinned here). The framework leaves a missing after_commit null and
     * core false: the same to Queue::shouldDispatchAfterCommit(), its one reader ($this->dispatchAfterCommit
     * ?? false), so the after-commit value is compared through that.
     *
     * @param  array<string, mixed>  $config
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('queueConfigs')]
    public function test_cores_connector_reads_retry_after_and_after_commit_as_the_frameworks_does(array $config, int $retryAfter, bool $afterCommit): void
    {
        $ours = (new LockFirstDatabaseConnector(app('db')))->connect($config);
        $framework = (new DatabaseConnector(app('db')))->connect($config);
        $this->assertInstanceOf(LockFirstDatabaseQueue::class, $ours);
        $this->assertInstanceOf(DatabaseQueue::class, $framework);
        $read = static fn (DatabaseQueue $queue): array => [
            (new \ReflectionProperty(DatabaseQueue::class, 'retryAfter'))->getValue($queue),
            (new \ReflectionMethod(DatabaseQueue::class, 'shouldDispatchAfterCommit'))->invoke($queue, 'a job'),
        ];

        $this->assertSame([$retryAfter, $afterCommit], $read($ours));
        $this->assertSame($read($framework), $read($ours));
    }

    #[Test]
    public function test_on_mysql_pop_and_delete_run_exactly_the_frameworks_statements(): void
    {
        $run = static function (string $class): \Closure {
            return static function (Connection $c) use ($class): void {
                $queue = new $class($c, 'jobs');
                $queue->setContainer(app());
                $queue->pop('default');
                $queue->deleteReserved('default', '7');
            };
        };

        $framework = $this->statementsOnMysql($run(DatabaseQueue::class));
        $ours = $this->statementsOnMysql($run(LockFirstDatabaseQueue::class));

        $this->assertNotSame([], $framework);
        $this->assertSame($framework, $ours);
    }

    /** @return \Closure(): list<string> the statements run on $connection from now on */
    private function statementsOn(string $connection): \Closure
    {
        $sql = [];
        \Illuminate\Support\Facades\DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use ($connection, &$sql): void {
            if ($query->connectionName === $connection) {
                $sql[] = $query->sql;
            }
        });

        return static function () use (&$sql): array {
            return $sql;
        };
    }

    /** @return \Closure(): list<array{0: string, 1: array<int, mixed>}> the statements run on $connection from now on, with their bindings */
    private function queriesOn(string $connection): \Closure
    {
        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use ($connection, &$queries): void {
            if ($query->connectionName === $connection) {
                $queries[] = [$query->sql, $query->bindings];
            }
        });

        return static function () use (&$queries): array {
            return $queries;
        };
    }

    /** @return array<string, mixed> every property of a database queue (a connection by its name, the container left out) */
    private static function shape(DatabaseQueue $queue): array
    {
        $shape = [];
        foreach ((new \ReflectionClass(DatabaseQueue::class))->getProperties() as $property) {
            if (in_array($property->getName(), ['container'], true)) {
                continue;
            }
            $value = $property->isInitialized($queue) ? $property->getValue($queue) : '(uninitialized)';
            $shape[$property->getName()] = $value instanceof Connection ? 'connection:'.$value->getName() : $value;
        }
        ksort($shape);

        return $shape;
    }
}
