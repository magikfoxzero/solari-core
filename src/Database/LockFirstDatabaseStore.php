<?php

namespace NewSolari\Core\Database;

use Closure;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The framework's database cache store, whose increment and decrement take SQLite's write lock first
 * (SQLITE-SWEEP-PLAN finding 3 and Q3a; WriteLock).
 *
 * DatabaseStore::incrementOrDecrement() is a transaction that reads first: SELECT ... FOR UPDATE (nothing
 * on SQLite), then the UPDATE. On a SQLite install (CACHE_STORE=database, webos/.env.example) it runs for
 * every throttled request (AtomicThrottleRequests -> UserRateLimit::reserve() -> increment) and every
 * release (decrement): when another connection commits between the two, the UPDATE fails at once
 * ("database is locked"), a 500 from the throttle middleware, and the count is lost (measured:
 * sqlite-plan/probe_cache.php). Here the same method runs inside a transaction whose first statement is
 * the lock (WriteLock::around(): SQLite only; the framework's own transaction becomes a savepoint of it).
 * On any other driver nothing changes.
 *
 * The store's other methods open no transaction (add/put/forget are single statements; DatabaseLock
 * inserts or updates in one), so they need nothing.
 */
final class LockFirstDatabaseStore extends DatabaseStore
{
    /**
     * The 'database' cache driver, made as Laravel's CacheManager::createDatabaseDriver() makes it
     * (v12.74: the same arguments, lock connection, repository and events), with this store in place of
     * DatabaseStore. CoreServiceProvider registers it for the driver 'database'; the test
     * DatabaseDriversTakeTheWriteLockFirstTest compares what it makes with what the framework makes, so
     * a framework upgrade that changes createDatabaseDriver() fails there.
     *
     * @param  array<array-key, mixed>  $config  the store's entry of config/cache.php
     */
    public static function repository(CacheManager $cache, Application $app, array $config): Repository
    {
        /** @var array{connection?: string|null, table: string, prefix?: string|null, lock_table?: string|null, lock_lottery?: array{0: int, 1: int}|null, lock_timeout?: int|null, lock_connection?: string|null} $config as the framework reads it */
        $db = $app->make(ConnectionResolverInterface::class);
        $settings = $app->make(ConfigRepository::class);
        $prefix = $config['prefix'] ?? $settings->get('cache.prefix');
        /** @var array<int, class-string>|bool|null $serializable (CacheManager::getSerializableClasses()) */
        $serializable = $settings->get('cache.serializable_classes');

        $store = new self(
            $db->connection($config['connection'] ?? null),
            $config['table'],
            is_string($prefix) ? $prefix : '',
            $config['lock_table'] ?? 'cache_locks',
            $config['lock_lottery'] ?? [2, 100],
            $config['lock_timeout'] ?? 86400,
            $serializable,
        );

        return $cache->repository(
            $store->setLockConnection($db->connection($config['lock_connection'] ?? $config['connection'] ?? null)),
            $config,
        );
    }

    /**
     * @param  string  $key
     * @param  int|float  $value
     * @return int|false
     */
    protected function incrementOrDecrement($key, $value, Closure $callback)
    {
        /** @var Connection $connection the database manager's: an Illuminate connection */
        $connection = $this->getConnection();

        return WriteLock::around($connection, $this->table, 'key', fn () => parent::incrementOrDecrement($key, $value, $callback));
    }
}
