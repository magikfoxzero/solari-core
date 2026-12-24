<?php

namespace NewSolari\Core;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use NewSolari\Core\Module\Contracts\ServiceBusInterface;
use NewSolari\Core\Module\ModuleRegistry;
use NewSolari\Core\Module\ServiceBus\InProcessServiceBus;
use NewSolari\Core\Services\EntityTypeRegistryService;
use NewSolari\Core\Services\PluginRegistry;
use NewSolari\Core\Services\ShareableTypeRegistry;

class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Http\QuantumSafeTls::register($this->app);

        // ('relationships' - its categories, read by the relationship type registry alone - went
        // with the registry on 2026-12-06, C-99..C-102)
        $configs = ['security', 'modules', 'ratelimits', 'idempotency'];
        foreach ($configs as $config) {
            $this->mergeConfigFrom(__DIR__ . '/../config/' . $config . '.php', $config);
        }

        // SQLite's LIKE has no escape character unless the clause names one, and every search
        // escapes its term with a backslash (escapeLikePattern): each LIKE where clause names it
        // there (Database\LikeEscapingSQLiteGrammar; MySQL's LIKE escape is the backslash already)
        \Illuminate\Database\Connection::resolverFor('sqlite', static fn (\PDO|\Closure $pdo, string $database, string $prefix, array $config): Database\LikeEscapingSQLiteConnection => new Database\LikeEscapingSQLiteConnection($pdo, $database, $prefix, $config));

        self::defineSharedCacheStore();
        self::disableServedDisks();

        // On SQLite the framework's database cache store and queue read before they write, in a
        // transaction of their own (a throttled request's count; a job's pop, delete and release):
        // core's subclasses take the write lock first (Database\LockFirstDatabaseStore and
        // LockFirstDatabaseQueue, SQLITE-SWEEP-PLAN Q3a; on any other driver they are the framework's
        // own). Registered on each manager as it is made, so no store or queue made earlier escapes it.
        $this->app->extend('cache', function (\Illuminate\Cache\CacheManager $cache): \Illuminate\Cache\CacheManager {
            return $cache->extend('database', fn (\Illuminate\Contracts\Foundation\Application $app, array $config): \Illuminate\Cache\Repository => Database\LockFirstDatabaseStore::repository($cache, $app, $config));
        });
        $this->app->extend('queue', function (\Illuminate\Queue\QueueManager $queue, \Illuminate\Contracts\Foundation\Application $app): \Illuminate\Queue\QueueManager {
            // ($app, not $this->app: Laravel 13 binds an extend() callback to the manager)
            $queue->extend('database', static fn (): Database\LockFirstDatabaseConnector => new Database\LockFirstDatabaseConnector($app->make(\Illuminate\Database\ConnectionResolverInterface::class)));

            return $queue;
        });

        // Every app's `throttle` middleware (named limiters, throttle:N,M) counts atomically
        // before it decides: see Security\AtomicThrottleRequests (verification/smt m6).
        $this->app->bind(\Illuminate\Routing\Middleware\ThrottleRequests::class, Security\AtomicThrottleRequests::class);

        $this->app->singleton(ServiceBusInterface::class, InProcessServiceBus::class);
        $this->app->singleton(ModuleRegistry::class);

        // --- Services moved from AppServiceProvider ---

        // Register PluginRegistry as a singleton
        $this->app->singleton(PluginRegistry::class);

        // Register ShareableTypeRegistry — modules register their shareable types at boot
        $this->app->singleton(ShareableTypeRegistry::class);

        // Register ChannelRegistry — modules register their WebSocket channels at boot
        $this->app->singleton(Services\ChannelRegistry::class);

        // Alias for plugin.manager (used by MetaAppBase)
        $this->app->alias(PluginRegistry::class, 'plugin.manager');

        // --- Services moved from RelationshipServiceProvider ---

        $this->app->singleton(EntityTypeRegistryService::class, function ($app) {
            return new EntityTypeRegistryService;
        });

        // (RelationshipTypeRegistryService and RelationshipService were bound here: no caller, no
        // seeder, no route; removed with the relationship type registry and its table on
        // 2026-12-06 - relationship types are free text, the owner's answer to C-99..C-102.)

        // App\Services\* aliases removed — stubs deleted, all code uses NewSolari\Core\Services\* directly
    }

    /**
     * Define the 'solari-shared' cache store: the app's default store with one fixed key prefix,
     * identical in every app, for state other apps must see (token revocation — see
     * Security\TokenRevocation). Each app's own default store keeps its per-app CACHE_PREFIX.
     * An app that defines the store itself in config/cache.php keeps its definition.
     */
    public static function defineSharedCacheStore(): void
    {
        $name = Security\TokenRevocation::STORE;
        if (config("cache.stores.$name")) {
            return;
        }

        $default = Config::string('cache.default', 'array');
        $base = Config::array("cache.stores.$default", ['driver' => 'array']);

        // On Redis, use a database of its own (security.shared_cache_redis_db, default 2): every
        // app's `cache:clear` is a FLUSHDB of the cache database, and deploys run it per app, so
        // revocations kept there would be wiped on every deploy. Same connection settings and
        // REDIS_PREFIX as the app's cache connection, so all apps address the same keys.
        if (($base['driver'] ?? null) === 'redis') {
            $connection = $base['connection'] ?? 'cache';
            $connection = is_string($connection) && $connection !== '' ? $connection : 'cache';
            $redis = config("database.redis.$connection");
            if (is_array($redis)) {
                // a database number: an int or its digits (env); anything else is our
                // misconfiguration, refused here rather than sent to Redis as the database
                $sharedDb = config('security.shared_cache_redis_db', 2);
                if (! is_int($sharedDb) && ! (is_string($sharedDb) && ctype_digit($sharedDb))) {
                    throw new \LogicException('security.shared_cache_redis_db must be a Redis database number');
                }
                config(["database.redis.$name" => array_merge($redis, [
                    'database' => (string) $sharedDb,
                ])]);
                $base['connection'] = $name;
                $base['lock_connection'] = $name;
            }
        }

        config(["cache.stores.$name" => array_merge($base, ['prefix' => Security\TokenRevocation::STORE_PREFIX])]);
    }

    /**
     * No app serves a disk through Laravel's /storage/{path} routes. An app without its own
     * config/filesystems.php runs on the framework default, whose local disk has 'serve' => true:
     * 33 module services (notes, chat, identity, …) registered GET and PUT /storage/{path}
     * (storage.local, storage.local.upload) for their private disk (found 2026-11-29). Nothing
     * hands out temporary URLs for a local disk — files are served by /api/files/{id}/download,
     * which checks access on every request — so the routes were only surface. Runs in register():
     * FilesystemServiceProvider reads 'serve' when it boots.
     */
    public static function disableServedDisks(): void
    {
        foreach ((array) config('filesystems.disks', []) as $disk => $settings) {
            if (is_array($settings) && ! empty($settings['serve'])) {
                config(["filesystems.disks.$disk.serve" => false]);
            }
        }
    }

    public function boot(): void
    {
        // Register service token middleware alias for service-to-service auth
        // Available to all modules that need service-to-service endpoints
        $this->app->make(\Illuminate\Routing\Router::class)->aliasMiddleware(
            'service.token',
            \NewSolari\Core\Security\VerifyServiceToken::class
        );

        // The routes on which a system user's queries span every partition (explicit
        // administration; everywhere else they work in one partition): every app that loads
        // identity's routes needs the alias, so core registers it
        $this->app->make(\Illuminate\Routing\Router::class)->aliasMiddleware(
            \NewSolari\Core\Security\AllPartitionsForSystemUsers::ALIAS,
            \NewSolari\Core\Security\AllPartitionsForSystemUsers::class
        );
        // ... and the routes of the modules whose data is the user's own, in their home partition,
        // on which a system user works in their home partition (bottles, notifications, friends,
        // private messages)
        $this->app->make(\Illuminate\Routing\Router::class)->aliasMiddleware(
            \NewSolari\Core\Security\HomePartitionForSystemUsers::ALIAS,
            \NewSolari\Core\Security\HomePartitionForSystemUsers::class
        );

        $this->validateIdentityBindings();

        // Connections out: quantum-resistant TLS or none, in every app
        Http\QuantumSafeTls::boot($this->app);

        // Every app's HTTP exceptions on API requests render in the app's response shape
        // ({value: false, result, code}): see Http\ApiExceptionRenderer. No app's
        // bootstrap/app.php registers a renderer of its own (withExceptions() is empty). Every
        // app's handler is the framework's (Application::configure() binds it).
        $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)
            ->renderable(fn (\Throwable $e, \Illuminate\Http\Request $request) => Http\ApiExceptionRenderer::render($e, $request));

        // Every validator of every app refuses, under `date`, a date MySQL cannot store (past
        // 9999-12-31): it passed validation and failed at the INSERT, a 500 instead of a 422.
        // (the arguments Factory::resolve() calls a resolver with)
        $this->app->make(\Illuminate\Validation\Factory::class)->resolver(
            fn (\Illuminate\Contracts\Translation\Translator $translator, array $data, array $rules, array $messages, array $attributes) => new \NewSolari\Core\Validation\StorableDateValidator($translator, $data, $rules, $messages, $attributes)
        );

        // Every app refuses a JSON body holding a number that is not finite (1e999 reads as INF,
        // which the size rules turned into a 500): a 422 before routing, the last of the app's
        // global middleware (Security\RefuseNonFiniteNumbers). On the HTTP kernel when it is
        // resolved, after bootstrap/app.php's withMiddleware() has set the app's own list (a test's
        // first request), or now when it is resolved already (an HTTP request resolves it first).
        $this->callAfterResolving(\Illuminate\Contracts\Http\Kernel::class, Security\RefuseNonFiniteNumbers::appendTo(...));

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([
                \NewSolari\Core\Module\Console\ModuleClearCacheCommand::class,
                \NewSolari\Core\Module\Console\ModuleListCommand::class,
            ]);
        }

        // Outside runningInConsole(): identity's SystemController runs these through Artisan::call() in a web request,
        // where a command registered only in a console does not exist (CORE-108)
        $this->commands([
            \NewSolari\Core\Console\CleanupIdempotencyKeysCommand::class,
            \NewSolari\Core\Console\ArchiveDeletedRecordsCommand::class,
            \NewSolari\Core\Console\PurgeArchivedRecordsCommand::class,
        ]);
    }

    /**
     * Validate that required identity module bindings exist.
     * Fails fast with a clear message if the identity module isn't loaded.
     */
    protected function validateIdentityBindings(): void
    {
        $required = ['identity.user_model', 'identity.partition_model'];

        foreach ($required as $binding) {
            if (! $this->app->bound($binding)) {
                throw new \RuntimeException(
                    "Required binding '{$binding}' is not registered. "
                    . "Ensure the Identity module registers '{$binding}' in its register() method (not boot())."
                );
            }
        }
    }
}
