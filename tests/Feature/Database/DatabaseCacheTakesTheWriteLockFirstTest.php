<?php

namespace NewSolari\Core\Tests\Feature\Database;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use NewSolari\Core\Database\LockFirstDatabaseStore;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The 'database' cache store on a FILE SQLite database with production's settings (SqliteWriteWindow;
 * CACHE_STORE=database, webos/.env.example): an increment takes the write lock before its read, so
 * another connection's commit between the read and the UPDATE cannot happen (it waits), and the count is
 * stored. With the framework's DatabaseStore the read only opened a snapshot, the other connection
 * committed, and the UPDATE failed at once: "database is locked", a 500 from the throttle middleware and
 * a lost count (SQLITE-SWEEP-PLAN finding 3, measured by sqlite-plan/probe_cache.php; Q3a).
 */
#[RequiresPhpExtension('pdo_sqlite')]
class DatabaseCacheTakesTheWriteLockFirstTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->openSqliteWindow('dc', migrate: [(string) realpath(__DIR__.'/../../../database/migrations')]);
        config([
            'cache.default' => 'database',
            'cache.limiter' => 'database',
            'cache.stores.database.connection' => 'dc_a',
            'cache.stores.database.lock_connection' => 'dc_a',
        ]);
        Cache::forgetDriver('database');
    }

    #[Test]
    public function test_an_increment_takes_the_lock_before_its_read_and_the_count_is_stored(): void
    {
        $store = Cache::store('database');
        $store->put('hits', 1, 600);
        $this->commitFromAnotherConnectionAfter('select * from "cache"');

        try {
            $result = $store->increment('hits');
        } catch (\Illuminate\Database\QueryException $e) {
            $result = str_contains($e->getMessage(), 'database is locked') ? 'database is locked' : $e->getMessage();
        }

        $this->assertSame(
            [2, 2, 'waits for the lock', ['after']],
            [$result, $store->get('hits'), $this->otherConnectionsWrite(), $this->otherConnectionWritesAfter()],
        );
    }

    #[Test]
    public function test_a_throttled_route_counts_the_request_while_another_connection_writes(): void
    {
        Route::middleware('throttle:5,1')->get('/api/sqlite-window/throttled', fn () => response()->json(['value' => true]));
        $this->commitFromAnotherConnectionAfter('select * from "cache"');

        $response = $this->getJson('/api/sqlite-window/throttled');

        $this->assertSame(
            [200, 'waits for the lock', ['after']],
            [$response->getStatusCode(), $this->otherConnectionsWrite(), $this->otherConnectionWritesAfter()],
        );
    }

    #[Test]
    public function test_the_database_driver_is_cores_store_made_as_the_framework_makes_its_own(): void
    {
        $ours = Cache::store('database')->getStore();
        $config = config('cache.stores.database');
        $this->assertIsArray($config);
        $framework = (fn () => $this->createDatabaseDriver($config))->call(app('cache'))->getStore();

        $this->assertInstanceOf(LockFirstDatabaseStore::class, $ours);
        $this->assertSame(DatabaseStore::class, $framework::class);
        $this->assertSame(self::shape($framework), self::shape($ours));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function storeConfigs(): array
    {
        $base = ['driver' => 'database', 'connection' => 'dc_a', 'table' => 'cache'];

        return [
            'every lock setting left out' => [$base],
            'every lock setting set (its own lock connection)' => [$base + [
                'prefix' => 'dc_', 'lock_connection' => 'dc_b', 'lock_table' => 'dc_locks', 'lock_lottery' => [1, 50], 'lock_timeout' => 30,
            ]],
        ];
    }

    /**
     * Core's store reads each setting as CacheManager::createDatabaseDriver() does, the defaults and
     * the set values both (the app's config sets none of the lock settings).
     *
     * @param  array<string, mixed>  $config
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('storeConfigs')]
    public function test_cores_store_reads_every_setting_as_the_frameworks_does(array $config): void
    {
        $ours = LockFirstDatabaseStore::repository(app('cache'), app(), $config)->getStore();
        $framework = (fn () => $this->createDatabaseDriver($config))->call(app('cache'))->getStore();

        $this->assertInstanceOf(LockFirstDatabaseStore::class, $ours);
        $this->assertInstanceOf(DatabaseStore::class, $framework);
        $this->assertSame(self::shape($framework), self::shape($ours));
        $this->assertSame(isset($config['lock_connection']) ? 'connection:dc_b' : 'connection:dc_a', self::shape($ours)['lockConnection']);
    }

    #[Test]
    public function test_on_mysql_an_increment_runs_exactly_the_frameworks_statements(): void
    {
        $framework = $this->statementsOnMysql(static fn (Connection $c) => (new DatabaseStore($c, 'cache'))->increment('hits'));
        $ours = $this->statementsOnMysql(static fn (Connection $c) => (new LockFirstDatabaseStore($c, 'cache'))->increment('hits'));

        $this->assertSame(['select * from `cache` where `key` = \'hits\' limit 1 for update'], $framework); // pretend() substitutes bindings
        $this->assertSame($framework, $ours);
    }

    /**
     * Every property of a database store (a connection by its name), keyed by name: a property the
     * framework adds shows up as a difference.
     *
     * @return array<string, mixed>
     */
    private static function shape(DatabaseStore $store): array
    {
        $shape = [];
        foreach ((new \ReflectionClass(DatabaseStore::class))->getProperties() as $property) {
            $value = $property->getValue($store);
            $shape[$property->getName()] = $value instanceof Connection ? 'connection:'.$value->getName() : $value;
        }
        ksort($shape);

        return $shape;
    }
}
