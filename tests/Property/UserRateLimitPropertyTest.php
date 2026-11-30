<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/ScheduledStore.php';
require_once __DIR__.'/Support/ReplayStore.php';

use Eris\Generators;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Support\UserRateLimit;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Core\Tests\Property\Support\ReplayStore;
use NewSolari\Core\Tests\Property\Support\ScheduledStore;
use PHPUnit\Framework\Attributes\Test;

/**
 * UserRateLimit (the per-user budget for paid AI calls) under generated interleavings of N
 * concurrent attempts — every order of their cache commands a schedule can spell, each command
 * atomic as on Redis — and under generated sequences of attempts over time, on an array store
 * and on a database store.
 *
 * Window model: windows follow the clock, window w of a $decay budget is [w * decay,
 * (w + 1) * decay); an attempt counts in the window it reads the clock in.
 */
class UserRateLimitPropertyTest extends PropertyTestCase
{
    private const START = '2026-11-29 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('pbt_cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        Carbon::setTestNow(self::START);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Schema::dropIfExists('pbt_cache');
        parent::tearDown();
    }

    /**
     * Of N concurrent attempts in one window, exactly min(N, limit) get through: never more
     * (the budget holds) and, with atomic commands, never fewer (no attempt is lost).
     */
    #[Test]
    public function concurrent_attempts_never_exceed_the_limit(): void
    {
        $this->property(300)
            ->forAll(Generators::choose(1, 8), Generators::choose(1, 6), Generators::seq(Generators::choose(0, 7)), Generators::elements(['array', 'database']))
            ->then(function (int $n, int $limit, array $schedule, string $store): void {
                $this->useStore($store);
                $results = ScheduledStore::run(
                    array_fill(0, $n, static fn () => UserRateLimit::hitKey('ai:user-1', $limit, 60)),
                    $schedule,
                );
                $allowed = count(array_filter($results, static fn ($r) => $r === null));
                $context = sprintf('%d attempts, limit %d, %s store, schedule %s: %s', $n, $limit, $store, json_encode($schedule), json_encode($results));
                $this->assertLessThanOrEqual($limit, $allowed, 'budget exceeded: '.$context);
                $this->assertSame(min($n, $limit), $allowed, 'attempts lost: '.$context);
                foreach ($results as $retryAfter) {
                    $this->assertTrue($retryAfter === null || ($retryAfter >= 1 && $retryAfter <= 60), 'retry-after '.$context);
                }
            });
    }

    /**
     * Attempts one after another, at generated times: each window lets exactly the first
     * `limit` through, a refused one is told the seconds until its window ends, and remaining()
     * agrees.
     */
    #[Test]
    public function sequential_attempts_get_exactly_the_limit_per_window(): void
    {
        $this->property(200)
            ->forAll(Generators::choose(1, 5), Generators::choose(1, 20), Generators::seq(Generators::choose(0, 25)), Generators::elements(['array', 'database']))
            ->then(function (int $limit, int $decay, array $gaps, string $store): void {
                $this->useStore($store);
                $start = Carbon::parse(self::START)->getTimestamp();
                $t = 0;
                $window = null;
                $inWindow = 0;
                foreach ($gaps as $i => $gap) {
                    $t += $gap;
                    $now = $start + $t;
                    Carbon::setTestNow(Carbon::createFromTimestamp($now));
                    if ($window !== intdiv($now, $decay)) {
                        [$window, $inWindow] = [intdiv($now, $decay), 0];
                    }
                    $inWindow++;
                    $expected = $inWindow <= $limit ? null : max(1, ($window + 1) * $decay - $now);
                    $this->assertSame($expected, UserRateLimit::hitKey('ai:user-1', $limit, $decay),
                        sprintf('attempt %d at +%ds (limit %d, decay %ds, %s store, gaps %s)', $i, $t, $limit, $decay, $store, json_encode($gaps)));
                    $this->assertSame(max(0, $limit - $inWindow), UserRateLimit::remaining('ai:user-1', $limit, $decay), 'remaining after attempt '.$i);
                }
            });
    }

    /**
     * Found by concurrent_attempts_never_exceed_the_limit (shrunk): three attempts, limit 2.
     * Illuminate\Cache\RateLimiter::increment() adds the counter at 0 and, when an attempt that
     * did not create it reads 1 after its increment, "repairs" it with put(1): here B's
     * increment ran before A's, so B put 1 over A's hit and C got through as the second.
     */
    #[Test]
    public function regression_a_repair_put_does_not_erase_other_attempts(): void
    {
        $this->useStore('array');
        $attempt = static fn () => UserRateLimit::hitKey('ai:user-1', 2, 60);
        // command order: A timer, B timer, A add, B add, B increment, A increment, B put, then C
        $results = ScheduledStore::run([$attempt, $attempt, $attempt], [0, 1, 0, 1, 1, 0, 1, 2, 2, 2, 2, 2]);

        $this->assertSame(2, count(array_filter($results, static fn ($r) => $r === null)), json_encode($results));
    }

    /**
     * m6's counterexample to the previous version (counter added at 1, INCR, put(1) when an INCR
     * read 1), as verification/smt/m6_counters.py prints it and replays it: limit 2, four
     * attempts in parallel; the counter's window ends after all four ran their add() and before
     * the three that found the counter ran their INCR. The first INCR recreated the counter at 1
     * and "repaired" it with put(1) after the second had made it 2, so the third read 2 too:
     * attempts 1-3 all passed in the new window. With a counter per window nothing is
     * recreated or rewritten: the four count in the window they read the clock in.
     */
    #[Test]
    public function regression_a_window_ending_between_add_and_increment_lets_no_extra_attempt_through(): void
    {
        $store = $this->useReplayStore();
        $attempt = static fn () => UserRateLimit::hitKey('ai:user-1', 2, 60);
        $windowEnds = static fn () => Carbon::setTestNow(Carbon::now()->addSeconds(60));

        // m6: r0 ADD, r1 ADD, r2 ADD, r3 ADD, the counter's TTL runs out, r1 INCR, r2 INCR, r1 PUT, r3 INCR
        $results = ReplayStore::replay(array_fill(0, 4, $attempt), [0, 1, 2, 3, $windowEnds, 1, 2, 1, 3]);

        $passed = array_keys(array_filter($results, static fn ($r) => $r === null));
        $this->assertLessThanOrEqual(2, count(array_intersect($passed, [1, 2, 3])),
            'attempts 1-3 count in one window, limit 2; passed: '.json_encode($passed));
        $this->assertSame([], $store->keysWithoutTtl(), 'a counter that never expires');
    }

    private function useReplayStore(): ReplayStore
    {
        $store = new ReplayStore;
        Cache::extend('pbt-replay', fn () => Cache::repository($store));
        config(['cache.stores.pbt-replay' => ['driver' => 'pbt-replay'], 'cache.limiter' => 'pbt-replay']);
        Cache::forgetDriver('pbt-replay');
        app()->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        RateLimiter::clearResolvedInstance(\Illuminate\Cache\RateLimiter::class);

        return $store;
    }

    private function useStore(string $kind): void
    {
        DB::table('pbt_cache')->delete();
        $store = new ScheduledStore($kind === 'array' ? new ArrayStore : new DatabaseStore(DB::connection(), 'pbt_cache', 'pbt:'));
        // (Laravel rebinds this closure to the CacheManager, so it must not refer to self)
        Cache::extend('pbt-scheduled', fn () => Cache::repository($store));
        config(['cache.stores.pbt-scheduled' => ['driver' => 'pbt-scheduled'], 'cache.limiter' => 'pbt-scheduled']);
        Cache::forgetDriver('pbt-scheduled');
        // the RateLimiter singleton holds the limiter store it was made with
        app()->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        RateLimiter::clearResolvedInstance(\Illuminate\Cache\RateLimiter::class);
    }
}
