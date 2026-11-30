<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/ByteStringRedis.php';

use ArrayObject;
use Carbon\Carbon;
use Eris\Generator;
use Eris\Generators;
use Illuminate\Cache\RedisStore;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use NewSolari\Core\Security\TokenRevocation;
use NewSolari\Core\Support\SharedCache;
use NewSolari\Core\Tests\Property\Support\ByteStringRedis;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

/**
 * SharedCache (state every app reads: module status, channel registrations, partition app
 * settings, soft bans) over generated nested values — on the array store the tests use, and
 * on Laravel's RedisStore over a byte-string Redis (what production's Valkey is).
 *
 *  - it accepts exactly the values that hold no object anywhere (isPlain), refusing the rest
 *    before anything is stored;
 *  - whatever it accepts reads back identical (===), in every app;
 *  - an object another writer stored is a miss, not a value.
 */
class SharedCachePropertyTest extends PropertyTestCase
{
    private const SCALARS = [0, 1, -1, 7, PHP_INT_MAX, PHP_INT_MIN, 0.1, -0.0, 1.5, 1.0e300, INF, -INF,
        0.30000000000000004, '', '0', '1', '01', ' 1', '1 ', '1e3', '-0', '0x1A', 'abc', 'N;', 'b:0;',
        'i:5;', 'a:0:{}', 'O:8:"stdClass":0:{}', "\0", 'é', 'true', true, false, null];

    private const KEYS = [0, 1, -1, 7, '0', '01', '', 'a', 'é', '1.5', ' ', 'null'];

    /** Accepted exactly: plain data other than a bare number (which Redis would hand back as text). */
    #[Test]
    public function only_plain_data_is_accepted(): void
    {
        $this->property(300)->forAll(self::tree(true), Generators::elements(['array', 'redis']))->withMaxSize(8)
            ->then(function (mixed $value, string $store): void {
                $this->useStore($store);
                $plain = ! self::holdsObject($value);
                $this->assertSame($plain, SharedCache::isPlain($value));
                $refused = false;
                try {
                    SharedCache::put('k', $value, 60);
                } catch (InvalidArgumentException) {
                    $refused = true;
                }
                $this->assertSame(! $plain || self::isTopLevelNumber($value), $refused, ($refused ? 'refused ' : 'accepted ').self::describe($value));
                if ($refused) {
                    $this->assertNull(SharedCache::store()->get('k'), 'stored although refused');
                }
            });
    }

    #[Test]
    public function an_accepted_value_reads_back_identical(): void
    {
        $this->property(400)->forAll(self::tree(false), Generators::elements(['array', 'redis']))->withMaxSize(8)
            ->then(function (mixed $value, string $store): void {
                $this->useStore($store);
                try {
                    SharedCache::put('k', $value, 60);
                } catch (InvalidArgumentException $e) {
                    $this->assertTrue(self::isTopLevelNumber($value), 'refused plain data '.self::describe($value).': '.$e->getMessage());

                    return;
                }
                $this->assertSame($value, SharedCache::get('k'), $store.' store, value '.self::describe($value));
                // (a stored null reads back as a miss, documented: remember() then recomputes)
                $this->assertSame($value ?? 'recomputed', SharedCache::remember('k', 60, fn () => 'recomputed', fn (mixed $stored): mixed => $stored), 'remember() on a hit');
            });
    }

    /**
     * remember() returns a stored value only as what $accept makes of it: a value $accept refuses
     * (here: anything but a string) is a miss, whatever it is - the callback's value is returned and
     * replaces it. The stored value came back unchecked, as the callback's type.
     */
    #[Test]
    public function a_stored_value_accept_refuses_is_a_miss(): void
    {
        $this->property(300)->forAll(self::tree(false), Generators::elements(['array', 'redis']))->withMaxSize(8)
            ->then(function (mixed $value, string $store): void {
                $this->useStore($store);
                SharedCache::store()->put('k', $value, 60); // another app's write, of any shape
                $accepted = is_string(SharedCache::get('k'));
                $result = SharedCache::remember('k', 60, fn () => 'fresh', fn (mixed $stored): ?string => is_string($stored) ? $stored : null);

                $this->assertIsString($result, self::describe($value));
                $this->assertSame($accepted ? SharedCache::get('k') : 'fresh', $result, $store.' store, value '.self::describe($value));
                if (! $accepted) {
                    $this->assertSame('fresh', SharedCache::get('k'), 'the refused value was not replaced');
                }
            });
    }

    #[Test]
    public function an_object_another_writer_stored_is_a_miss(): void
    {
        $this->property(150)->forAll(self::tree(true), Generators::elements(['array', 'redis']))->withMaxSize(8)
            ->then(function (mixed $value, string $store): void {
                if (! self::holdsObject($value)) {
                    return;
                }
                $this->useStore($store);
                SharedCache::store()->put('k', $value, 60); // another app's write, past the check
                $this->assertSame('default', SharedCache::get('k', 'default'), self::describe($value));
                $this->assertSame(['fresh'], SharedCache::remember('k', 60, fn () => ['fresh'], fn (mixed $stored): ?array => is_array($stored) ? $stored : null), self::describe($value));
            });
    }

    /**
     * Found by an_accepted_value_reads_back_identical (shrunk): on Redis a bare float came back
     * as the string '0.3' (a bare int as '5'). Refused now; inside an array it is exact.
     */
    #[Test]
    public function regression_a_bare_number_is_refused_and_works_inside_an_array(): void
    {
        $this->useStore('redis');
        foreach ([0.30000000000000004, 5] as $number) {
            try {
                SharedCache::put('k', $number, 60);
                $this->fail('accepted the bare number '.var_export($number, true).', read back as '.var_export(SharedCache::get('k'), true));
            } catch (InvalidArgumentException) {
            }
            SharedCache::put('k', [$number], 60);
            $this->assertSame([$number], SharedCache::get('k'));
        }
    }

    private function useStore(string $kind): void
    {
        if ($kind === 'redis') {
            $redis = new ByteStringRedis;
            // (Laravel rebinds this closure to the CacheManager, so it must not refer to self)
            Cache::extend('pbt-byte-redis', fn () => Cache::repository(new RedisStore($redis, 'solari-shared:', 'pbt')));
            config(['cache.stores.'.TokenRevocation::STORE => ['driver' => 'pbt-byte-redis']]);
        } else {
            config(['cache.stores.'.TokenRevocation::STORE => ['driver' => 'array']]);
        }
        Cache::forgetDriver(TokenRevocation::STORE);
    }

    /** Nested arrays of scalars and null (and, with $objects, objects anywhere in them). */
    private static function tree(bool $objects, int $depth = 3): Generator
    {
        $leaf = $objects
            ? Generators::frequency(
                [5, Generators::elements(self::SCALARS)],
                // serializable objects only: the "another writer" property stores them on Redis
                [1, Generators::elements([new stdClass, new ArrayObject([1]), Carbon::create(2026, 12, 1)])],
            )
            : Generators::elements(self::SCALARS);
        if ($depth === 0) {
            return $leaf;
        }

        return Generators::frequency(
            [2, $leaf],
            [3, Generators::map(static function (array $pairs): array {
                $array = [];
                foreach ($pairs as [$key, $value]) {
                    $array[$key] = $value;
                }

                return $array;
            }, Generators::seq(Generators::tuple(Generators::elements(self::KEYS), self::tree($objects, $depth - 1))))],
        );
    }

    private static function holdsObject(mixed $value): bool
    {
        if (is_object($value)) {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::holdsObject($item)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isTopLevelNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }

    private static function describe(mixed $value): string
    {
        return is_object($value) ? get_class($value) : var_export($value, true);
    }
}
