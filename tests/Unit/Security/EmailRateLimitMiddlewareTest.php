<?php

namespace NewSolari\Core\Tests\Unit\Security;

require_once __DIR__.'/../../Property/Support/ReplayStore.php';

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use NewSolari\Core\Security\EmailRateLimitMiddleware;
use NewSolari\Core\Tests\Property\Support\ReplayStore;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * `throttle.email` (password reset, email verification, account recovery: ratelimits.email per
 * IP and path). It checked, then counted — tooManyAttempts(), then RateLimiter::hit() — so
 * requests in parallel all passed the check before any was counted (more mails than the limit),
 * and hit() could leave its counter without a TTL. Counterexamples of the m6 counter model
 * (verification/smt/m6_counters.py), replayed on the real middleware: a step names the request
 * whose next cache command runs.
 */
class EmailRateLimitMiddlewareTest extends TestCase
{
    private const START = '2026-11-29 12:00:00'; // the start of a minute window

    private ReplayStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::START);

        $store = $this->store = new ReplayStore;
        Cache::extend('email-replay', fn () => Cache::repository($store));
        config(['cache.stores.email-replay' => ['driver' => 'email-replay'], 'cache.limiter' => 'email-replay']);
        Cache::forgetDriver('email-replay');
        // the RateLimiter singleton holds the limiter store it was made with
        app()->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        RateLimiter::clearResolvedInstance(\Illuminate\Cache\RateLimiter::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function limit(int $max): void
    {
        config(['ratelimits.email.max_attempts' => $max, 'ratelimits.email.decay_minutes' => 1]);
    }

    /** One request to the forgot-password endpoint through a fresh middleware: [status, response]. */
    private function send(): array
    {
        $response = app(EmailRateLimitMiddleware::class)->handle(Request::create('/api/auth/password/forgot', 'POST'), fn () => new Response('ok'));

        return [$response->getStatusCode(), $response];
    }

    /** m6: N=1, two requests: both checked (GET 0) before either was counted. */
    public function test_parallel_requests_cannot_all_pass_the_email_limit(): void
    {
        $this->limit(1);
        $send = fn () => $this->send()[0];

        // each request runs its first two cache commands before either runs a third
        $codes = ReplayStore::replay([$send, $send], [0, 1, 0, 1]);

        sort($codes);
        $this->assertSame([200, 429], $codes, 'a limit of 1, two requests in parallel');
    }

    /**
     * m6: the counter expires between the add() that created it and the request's INCR, which
     * recreates it without a TTL (the old middleware's first two commands: GET for
     * tooManyAttempts(), ADD). A later window must get the whole limit.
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

    /** What clients see is unchanged: the limit headers, and the 429's body and Retry-After. */
    public function test_the_limit_headers_and_the_429_are_kept(): void
    {
        $this->limit(2);

        [$first, $r1] = $this->send();
        [$second, $r2] = $this->send();
        [$third, $r3] = $this->send();

        $this->assertSame([200, 200, 429], [$first, $second, $third]);
        $this->assertSame(['2', '1'], [$r1->headers->get('X-RateLimit-Limit'), $r1->headers->get('X-RateLimit-Remaining')]);
        $this->assertSame(['2', '0'], [$r2->headers->get('X-RateLimit-Limit'), $r2->headers->get('X-RateLimit-Remaining')]);
        $this->assertSame(['2', '0'], [$r3->headers->get('X-RateLimit-Limit'), $r3->headers->get('X-RateLimit-Remaining')]);
        $this->assertSame('60', $r3->headers->get('Retry-After'), 'seconds until the window ends');
        $this->assertSame([
            'value' => false,
            'result' => 'Too many requests. Please wait before trying again.',
            'code' => 429,
            'retry_after' => 60,
        ], json_decode((string) $r3->getContent(), true));

        // another endpoint has a limit of its own; the next window starts afresh
        $other = app(EmailRateLimitMiddleware::class)->handle(Request::create('/api/auth/email/resend', 'POST'), fn () => new Response('ok'));
        $this->assertSame(200, $other->getStatusCode());
        Carbon::setTestNow(Carbon::now()->addSeconds(60));
        $this->assertSame(200, $this->send()[0]);
    }
}
