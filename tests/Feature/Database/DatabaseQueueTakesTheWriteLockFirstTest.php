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
