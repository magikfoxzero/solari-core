<?php

namespace NewSolari\Core\Tests\Unit\Support;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use NewSolari\Core\Support\UserRateLimit;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * UserRateLimit's windows, buckets and reservations at fixed clock times:
 *  - the default budget is a minute, and the seconds left are those to the end of the window;
 *  - window w of a $decay budget $key is counted in the bucket "rate-window:{decay}:{w}:{key}"
 *    (identity's ReauthGuard tests read it there), one per (budget, window, key), which lives
 *    two windows from its creation (so release() still finds it);
 *  - hit() counts in the budget "{name}:{user key}", the one remaining() and attempts() report;
 *  - reserve() counts in the store it is given, release() gives the attempt back there;
 *  - attempts() reads a counter (an int, or its digits as Redis returns them), anything else as 0;
 *  - a limit below 1 is 1 and a window below a second is a second, for hitKey() and remaining()
 *    alike; the limiter store is cache.limiter when that names a store, else the default store.
 */
class UserRateLimitWindowsTest extends TestCase
{
    /** 15 seconds into a minute: 1_800_000_000 is a multiple of 60 (and of 900). */
    private const T = 1_800_000_015;

    /** The minute window T is in. */
    private const MINUTE = 30_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->at(self::T);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(int $timestamp): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp($timestamp));
    }

    #[Test]
    public function test_the_default_budget_is_a_minute(): void
    {
        $user = new class
        {
            public string $record_id = 'u-1';
        };
        $this->assertNull(UserRateLimit::hit('ai', $user, 1));
        $this->assertSame(45, UserRateLimit::hit('ai', $user, 1), 'hit(): 45 s to the end of the minute');

        $this->assertNull(UserRateLimit::hitKey('k1', 1));
        $this->assertSame(45, UserRateLimit::hitKey('k1', 1));

        $this->assertSame([1, 45], UserRateLimit::count('k2'));

        $this->assertSame([1, 45, UserRateLimit::bucketKey('k3', 60, self::MINUTE)], UserRateLimit::reserve('k3'));
        $this->assertSame([1, 45], UserRateLimit::attempts('k3'));
        $this->assertSame(4, UserRateLimit::remaining('k3', 5));
    }

    #[Test]
    public function test_the_seconds_left_run_to_the_end_of_the_window(): void
    {
        UserRateLimit::hitKey('k', 1, 60);
        $this->assertSame([1, 45], UserRateLimit::attempts('k', 60));

        $this->at(self::T + 44); // the window's last second
        $this->assertSame([1, 1], UserRateLimit::attempts('k', 60));
        $this->assertSame(1, UserRateLimit::hitKey('k', 1, 60));

        $this->at(self::T + 45); // the next window: nothing counted there yet
        $this->assertSame([0, 60], UserRateLimit::attempts('k', 60));
        $this->assertSame([1, 60], UserRateLimit::count('k', 60));

        // a 7-second budget: T is 2 s into its window 257_142_859, which starts at 1_800_000_013
        $this->at(self::T);
        $this->assertSame([1, 5], UserRateLimit::count('seven', 7));
        $this->assertSame([1, 5], UserRateLimit::attempts('seven', 7));
    }

    #[Test]
    public function test_a_bucket_is_named_for_its_budget_window_and_key(): void
    {
        $this->assertSame('rate-window:60:30000000:ai:u-1', UserRateLimit::bucketKey('ai:u-1', 60, self::MINUTE));
        $this->assertStringStartsWith(UserRateLimit::PREFIX, UserRateLimit::bucketKey('k', 7, 3));

        // no two budgets, windows or keys share a counter
        $pairs = [
            'decay 6 window 15 / decay 61 window 5' => [[6, 15, 'k'], [61, 5, 'k']],
            'same window number, another budget' => [[60, 5, 'k'], [30, 5, 'k']],
            'window 12 key k / window 1 key 2k' => [[60, 12, 'k'], [60, 1, '2k']],
            'key k / key :k' => [[60, 1, 'k'], [60, 1, ':k']],
        ];
        foreach ($pairs as $case => [[$d1, $w1, $k1], [$d2, $w2, $k2]]) {
            $this->assertNotSame(UserRateLimit::bucketKey($k1, $d1, $w1), UserRateLimit::bucketKey($k2, $d2, $w2), $case);
        }

        // reserve() counts in that bucket
        [, , $bucket] = UserRateLimit::reserve('ai:u-1', 60);
        $this->assertSame('rate-window:60:30000000:ai:u-1', $bucket);
        $this->assertSame(1, Cache::get($bucket));
    }

    #[Test]
    public function test_hit_counts_in_the_budget_name_colon_user_key(): void
    {
        $alice = new class
        {
            public function getAuthIdentifier(): string
            {
                return 'alice';
            }
        };
        UserRateLimit::hit('files-ai', $alice, 5, 60);
        UserRateLimit::hit('files-ai', $alice, 5, 60);

        $this->assertSame([2, 45], UserRateLimit::attempts('files-ai:alice', 60));
        $this->assertSame(3, UserRateLimit::remaining('files-ai:alice', 5, 60));
        $this->assertSame(45, UserRateLimit::hitKey('files-ai:alice', 2, 60), 'a third attempt in that budget is over a limit of 2');
    }

    #[Test]
    public function test_reserve_counts_in_the_store_it_is_given_and_release_gives_the_attempt_back(): void
    {
        $shared = new Repository(new ArrayStore);

        [$hits, $retryAfter, $bucket] = UserRateLimit::reserve('reauth:u-1', 900, $shared);
        $this->assertSame([1, 885], [$hits, $retryAfter]);
        $this->assertSame(1, $shared->get($bucket));
        $this->assertNull(Cache::get($bucket), 'nothing counted in the limiter store');

        $this->assertSame(2, UserRateLimit::reserve('reauth:u-1', 900, $shared)[0]);
        UserRateLimit::release($bucket, $shared);
        $this->assertSame(1, $shared->get($bucket), 'one attempt given back, the other kept');
        $this->assertSame(2, UserRateLimit::reserve('reauth:u-1', 900, $shared)[0]);

        // the limiter store by default
        [, , $own] = UserRateLimit::reserve('k', 60);
        $this->assertSame([1, 45], UserRateLimit::attempts('k', 60));
        UserRateLimit::release($own);
        $this->assertSame([0, 45], UserRateLimit::attempts('k', 60));
    }

    #[Test]
    public function test_a_bucket_lives_two_windows_from_its_creation(): void
    {
        $this->at(1_800_000_000); // a window's first second
        [, , $bucket] = UserRateLimit::reserve('k', 60);

        $this->at(1_800_000_119);
        $this->assertSame(1, Cache::get($bucket), 'still there in the next window: release() finds it');
        $this->at(1_800_000_120);
        $this->assertNull(Cache::get($bucket), 'gone two windows after it was created');
    }

    #[Test]
    public function test_attempts_reads_a_counter_as_an_int_and_anything_else_as_none(): void
    {
        $bucket = UserRateLimit::bucketKey('k', 60, self::MINUTE);
        $cases = [
            'an int' => [3, 3],
            'its digits (Redis)' => ['4', 4],
            'two digits' => ['12', 12],
            'digits, then text' => ['12abc', 0],
            'text' => ['x', 0],
            'empty' => ['', 0],
            'a space before digits' => [' 5', 0],
            'a sign' => ['-2', 0],
            'a float' => [1.5, 0],
            'a bool' => [true, 0],
            'an array' => [['n' => 2], 0],
        ];
        foreach ($cases as $case => [$stored, $expected]) {
            Cache::put($bucket, $stored, 120);
            $this->assertSame($expected, UserRateLimit::attempts('k', 60)[0], $case);
            $this->assertSame(max(0, 5 - $expected), UserRateLimit::remaining('k', 5, 60), $case);
        }
    }

    #[Test]
    public function test_the_count_is_the_int_the_store_counted(): void
    {
        // a store that answers INCR with the count's digits
        $store = new Repository(new class extends ArrayStore
        {
            public function increment($key, $value = 1)
            {
                return (string) parent::increment($key, $value);
            }
        });

        $this->assertSame(1, UserRateLimit::reserve('k', 60, $store)[0]);
        $this->assertSame(2, UserRateLimit::reserve('k', 60, $store)[0]);
    }

    #[Test]
    public function test_a_limit_below_one_is_a_limit_of_one(): void
    {
        $this->assertSame(1, UserRateLimit::remaining('k', 0, 60));
        $this->assertNull(UserRateLimit::hitKey('k', 0, 60), 'the first attempt passes, as under a limit of 1');
        $this->assertSame(45, UserRateLimit::hitKey('k', 0, 60));
        $this->assertSame(0, UserRateLimit::remaining('k', -3, 60));
    }

    #[Test]
    public function test_a_window_below_a_second_is_a_second(): void
    {
        $this->assertNull(UserRateLimit::hitKey('k', 1, 0));
        $this->assertSame(1, UserRateLimit::hitKey('k', 1, 0));
        $this->assertSame([2, 1], UserRateLimit::attempts('k', 0));
        $this->assertSame([2, 1], UserRateLimit::attempts('k', -5));
        $this->assertSame([3, 1, UserRateLimit::bucketKey('k', 1, self::T)], UserRateLimit::reserve('k', -5));
    }

    #[Test]
    public function test_the_limiter_store_is_cache_limiter_when_it_names_a_store(): void
    {
        config(['cache.stores.coresup-limiter' => ['driver' => 'array'], 'cache.limiter' => 'coresup-limiter']);
        UserRateLimit::hitKey('k', 5, 60);
        $bucket = UserRateLimit::bucketKey('k', 60, self::MINUTE);
        $this->assertSame(1, Cache::store('coresup-limiter')->get($bucket));
        $this->assertNull(Cache::get($bucket), 'not in the default store');

        // unset, empty, or not a store name at all: the default store
        foreach ([null, '', 123] as $setting) {
            config(['cache.limiter' => $setting]);
            UserRateLimit::hitKey('d', 5, 60);
        }
        $this->assertSame(3, Cache::get(UserRateLimit::bucketKey('d', 60, self::MINUTE)));
    }
}
