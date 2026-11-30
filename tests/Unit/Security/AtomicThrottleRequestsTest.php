<?php

namespace NewSolari\Core\Tests\Unit\Security;

require_once __DIR__.'/../../Property/Support/ReplayStore.php';

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use NewSolari\Core\Security\AtomicThrottleRequests;
use NewSolari\Core\Tests\Property\Support\ReplayStore;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The `throttle` middleware every app runs its named limiters through (RateLimiter::for in
 * AppServiceProvider and the modules' RateLimitServiceProviders). Illuminate's ThrottleRequests
 * checks, then counts — tooManyAttempts(), then RateLimiter::hit() — so requests in parallel all
 * passed the check before any was counted; and hit() could leave its counter without a TTL
 * (expired between its add() and INCR), so it never expired and later windows started part
 * used. Both found by the m6 counter model (verification/smt/m6_counters.py); the schedules
 * below are its counterexamples, replayed on the real middleware.
 */
class AtomicThrottleRequestsTest extends TestCase
{
    private const START = '2026-11-29 12:00:00'; // the start of a minute window

    private ReplayStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::START);

        $store = $this->store = new ReplayStore;
        Cache::extend('throttle-replay', fn () => Cache::repository($store));
        config(['cache.stores.throttle-replay' => ['driver' => 'throttle-replay'], 'cache.limiter' => 'throttle-replay']);
        Cache::forgetDriver('throttle-replay');
        // the RateLimiter singleton holds the limiter store it was made with (and the limiters)
        app()->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        RateLimiter::clearResolvedInstance(\Illuminate\Cache\RateLimiter::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** One request through a fresh `throttle:m6-limit` middleware: [status, headers]. */
    private function send(string $limiter = 'm6-limit'): array
    {
        try {
            $response = app(ThrottleRequests::class)->handle(Request::create('/api/m6'), fn () => new Response('ok'), $limiter);

            return [$response->getStatusCode(), $response->headers->all()];
        } catch (ThrottleRequestsException $e) {
            return [$e->getStatusCode(), array_map(fn ($v) => [(string) $v], $e->getHeaders())];
        }
    }

    private function limit(int $perMinute, string $name = 'm6-limit'): void
    {
        RateLimiter::for($name, fn () => Limit::perMinute($perMinute)->by('user-1'));
    }

    public function test_every_apps_throttle_middleware_is_the_atomic_one(): void
    {
        $this->assertInstanceOf(AtomicThrottleRequests::class, app(ThrottleRequests::class));
    }

    /** m6: N=1, two requests: both checked (GET 0) before either was counted. */
    public function test_parallel_requests_cannot_all_pass_a_named_limiter(): void
    {
        $this->limit(1);
        $send = fn () => $this->send()[0];

        $codes = ReplayStore::replay([$send, $send], [0, 1]);

        sort($codes);
        $this->assertSame([200, 429], $codes, 'a limit of 1, two requests in parallel');
    }

    /**
     * m6: the counter expires between its add() and the INCR of the request that created it;
     * the INCR recreates it without a TTL. Two windows later the user had a part of the limit.
     */
    public function test_no_counter_is_left_without_a_ttl(): void
    {
        $this->limit(3);
        $windowEnds = fn () => Carbon::setTestNow(Carbon::now()->addSeconds(60));

        ReplayStore::replay([fn () => $this->send()[0]], [0, 0, $windowEnds, 0]);

        $this->assertSame([], $this->store->keysWithoutTtl(), 'a counter that never expires');

        Carbon::setTestNow(Carbon::now()->addSeconds(60));
        $codes = array_map(fn () => $this->send()[0], range(1, 4));
        $this->assertSame([200, 200, 200, 429], $codes, 'a later window gets the whole limit');
    }

    /** What clients see is Illuminate's: limit, remaining, 429 with Retry-After and reset. */
    public function test_the_limit_headers_and_429_are_illuminates(): void
    {
        $this->limit(2);

        [$first, $h1] = $this->send();
        [$second, $h2] = $this->send();
        [$third, $h3] = $this->send();

        $this->assertSame([200, 200, 429], [$first, $second, $third]);
        $this->assertSame(['2', '1'], [$h1['x-ratelimit-limit'][0], $h1['x-ratelimit-remaining'][0]]);
        $this->assertSame(['2', '0'], [$h2['x-ratelimit-limit'][0], $h2['x-ratelimit-remaining'][0]]);
        $h3 = array_change_key_case($h3);
        $this->assertSame('2', $h3['x-ratelimit-limit'][0]);
        $this->assertSame('0', $h3['x-ratelimit-remaining'][0]);
        $this->assertSame('60', $h3['retry-after'][0], 'seconds until the window ends');
        $this->assertSame((string) (Carbon::now()->getTimestamp() + 60), $h3['x-ratelimit-reset'][0]);

        // the next window starts afresh
        Carbon::setTestNow(Carbon::now()->addSeconds(60));
        $this->assertSame(200, $this->send()[0]);
    }

    public function test_a_throttled_route_answers_429_too_many_attempts(): void
    {
        config(['cache.limiter' => null]);
        app()->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        RateLimiter::clearResolvedInstance(\Illuminate\Cache\RateLimiter::class);
        Route::middleware('throttle:2,1')->get('/api/test-m6-throttle', fn () => response()->json(['ok' => true]));

        $this->getJson('/api/test-m6-throttle')->assertOk();
        $this->getJson('/api/test-m6-throttle')->assertOk();
        $this->getJson('/api/test-m6-throttle')->assertStatus(429)->assertJson(['message' => 'Too Many Attempts.'])
            ->assertHeader('Retry-After', '60');
    }
}
