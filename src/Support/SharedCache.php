<?php

namespace NewSolari\Core\Support;

use Closure;
use DateInterval;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use NewSolari\Core\Security\TokenRevocation;

/**
 * Cache for state that every app reads and any app may change: module status, websocket channel
 * registrations, partition app settings, soft bans.
 *
 * Why: core and every module service share one Valkey cache database, but each app has its own
 * key prefix (CACHE_PREFIX), so a Cache::forget() in the app that changed the data never reaches
 * the copies the other apps cached. A partition admin set an app admin_only in core, core honoured
 * it at once, and the module service kept serving the app to everyone until its own 300 s copy
 * expired. SharedCache keeps such values in the 'solari-shared' store
 * (CoreServiceProvider::defineSharedCacheStore(), the store Security\TokenRevocation uses), whose
 * key prefix is the same in every app: whichever app invalidates, every app sees it.
 *
 * Values must be plain data: null, scalars, and arrays of them. The app that reads a value may not
 * have the writer's classes (a module service does not load other modules' models), and
 * unserialize() turns an unknown class into __PHP_Incomplete_Class. put()/remember() refuse
 * objects; an object found in the store (another writer) is treated as a miss. They also refuse
 * a bare int or float (inside an array is fine): Redis hands those back as strings.
 *
 * Moving a per-app cache over is the same call with the same arguments, where it is cached and
 * where it is invalidated:
 *     Cache::remember($key, $ttl, $callback)  ->  SharedCache::remember($key, $ttl, $callback)
 *     Cache::forget($key)                     ->  SharedCache::forget($key)
 * (convert an Eloquent result to arrays first).
 *
 * Not for: data that differs per app (anything derived from the app's own code or config, e.g.
 * PluginRegistry manifests: core registers every module, a module service only its own), counters
 * (use the app store's atomic add + increment), locks, or large values.
 *
 * The store lives on its own Redis database (security.shared_cache_redis_db), which an app's
 * `cache:clear` does not flush; entries go stale only until their TTL or the next forget().
 */
final class SharedCache
{
    public static function store(): Repository
    {
        return Cache::store(TokenRevocation::STORE);
    }

    /**
     * Cache::remember() on the shared store, with the cached value checked. A null result is
     * returned but not stored (as with Cache::remember, null reads back as a miss).
     *
     * What the store holds under $key was written by any app, of any release, so a hit is only a
     * hit when $accept takes it: $accept gets the stored value and returns it as T, or null when
     * it is not one, which is a miss (the callback runs and its value replaces the stored one).
     * remember() used to return the stored value as the callback's type unchecked: a value of
     * another shape under the key (an array where a bool was cached) came back as T, a TypeError
     * at the caller's return type, or in coercive mode another value altogether (a string "no"
     * returned from a `: bool` method is true).
     *
     * A fill never outlives the invalidation it raced (version check). The callback reads the
     * data, then the value is stored: a change that commits and calls forget() between the two
     * was overwritten by the value read before it, for the whole TTL - an app disabled for a
     * partition stayed enabled for up to 300 s (verification/tla/iam, MCOpenAppCacheFill). Every
     * forget() now gives the key a new version first. remember() reads the version before the
     * callback; it stores only while the version is unchanged, and when the version moved by the
     * time its value is stored, it deletes that value again. A forget() after the second check
     * deletes the value itself (it moves the version, then deletes), so in every interleaving a
     * value read before a change is gone once that change's forget() has run.
     *
     * @template T
     *
     * @param  Closure(): T  $callback  the value on a miss
     * @param  Closure(mixed): (T|null)  $accept  the stored value as T, or null: not one (a miss)
     * @return T
     *
     * @throws InvalidArgumentException when the callback returns something other than plain data,
     *                                  or a bare number
     */
    public static function remember(string $key, DateTimeInterface|DateInterval|int $ttl, Closure $callback, Closure $accept): mixed
    {
        $stored = self::get($key);
        if ($stored !== null) {
            $value = $accept($stored);
            if ($value !== null) {
                return $value;
            }
        }

        // the version the data is read under, before the callback reads it
        $version = self::version($key);
        $value = $callback();
        if ($value !== null && self::version($key) === $version) {
            self::put($key, $value, $ttl);
            // a forget() between the check and the put: what was stored was read before it
            if (self::version($key) !== $version) {
                self::store()->forget($key);
            }
        }

        return $value;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::store()->get($key);

        return $value !== null && self::isPlain($value) ? $value : value($default);
    }

    /**
     * @throws InvalidArgumentException when $value is not plain data, or is a bare int or float
     */
    public static function put(string $key, mixed $value, DateTimeInterface|DateInterval|int $ttl): bool
    {
        if (is_int($value) || is_float($value)) {
            // RedisStore keeps a number unserialized (so INCR works on it), and GET returns the
            // text: every app read 5 back as '5' and 0.30000000000000004 as '0.3', while the
            // array store tests use returned them unchanged
            throw new InvalidArgumentException(sprintf(
                "SharedCache '%s': a number cannot be shared on its own (Redis returns it as a string); wrap it in an array",
                $key,
            ));
        }
        if (! self::isPlain($value)) {
            throw new InvalidArgumentException(sprintf(
                "SharedCache '%s': only null, scalars and arrays can be shared between apps, got %s "
                .'(another app may not have the class; convert it to an array first)',
                $key,
                get_debug_type(self::firstObject($value)),
            ));
        }

        return self::store()->put($key, $value, $ttl);
    }

    /**
     * Invalidate $key in every app: a new version for it first (a remember() filling it from data
     * read before this change then drops what it stores), then the entry. Callers run it after the
     * change is committed.
     */
    public static function forget(string $key): bool
    {
        self::store()->put(self::versionKey($key), bin2hex(random_bytes(8)), self::VERSION_TTL);

        return self::store()->forget($key);
    }

    /**
     * How long a key's version is kept: far longer than any remember() call, which compares two
     * reads of it a few milliseconds apart. A version that expires in between reads as a change
     * (the value is dropped: a miss, never a stale hit).
     */
    private const VERSION_TTL = 86400;

    /** The key's current version (a token forget() sets), or null when it was never forgotten. */
    private static function version(string $key): ?string
    {
        $version = self::store()->get(self::versionKey($key));

        return is_string($version) ? $version : null;
    }

    private static function versionKey(string $key): string
    {
        return $key.'#version';
    }

    public static function isPlain(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! self::isPlain($item)) {
                    return false;
                }
            }

            return true;
        }

        return $value === null || is_scalar($value);
    }

    private static function firstObject(mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! self::isPlain($item)) {
                    return self::firstObject($item);
                }
            }
        }

        return $value;
    }
}
