<?php

namespace NewSolari\Core\Tests\Unit\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use NewSolari\Core\Providers\RateLimitServiceProvider;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Core's RateLimitServiceProvider, which replaced the nine module copies of
 * App\Providers\RateLimitServiceProvider: one named limiter per top-level `ratelimits` entry,
 * max_attempts per decay_minutes (60 per minute when absent), counted per user, else per address.
 * That every app resolves the same limiters as with its copy is checked over the running apps by
 * verification/static/bin/named_limiters.py --compare; RateLimitServiceProviderPropertyTest
 * compares it with the copy's code on generated configs.
 */
class RateLimitServiceProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app()->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        RateLimiter::clearResolvedInstance(\Illuminate\Cache\RateLimiter::class);
    }

    #[Test]
    public function every_top_level_entry_is_a_limiter(): void
    {
        $this->assertSame([
            'upload' => [20, 1],
            'bottles-send' => [30, 60],
            'auth' => [60, 1],          // a group: no max_attempts / decay_minutes of its own
            'only-max' => [7, 1],
            'empty' => [60, 1],
        ], RateLimitServiceProvider::definitions([
            'upload' => ['max_attempts' => 20, 'decay_minutes' => 1],
            'bottles-send' => ['max_attempts' => 30, 'decay_minutes' => 60],
            'auth' => ['login' => ['max_attempts' => 10, 'decay_minutes' => 1]],
            'only-max' => ['max_attempts' => 7],
            'empty' => [],
            'scalar' => 5,
            3 => ['max_attempts' => 1],
        ]));
    }

    #[Test]
    public function a_limit_that_is_not_an_integer_fails_at_boot_naming_the_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ratelimits.upload: Array value for key [max_attempts] must be an integer');
        RateLimitServiceProvider::definitions(['upload' => ['max_attempts' => '20 per minute']]);
    }

    #[Test]
    public function requests_are_counted_per_user_else_per_address(): void
    {
        $anonymous = Request::create('/api/x', 'GET', server: ['REMOTE_ADDR' => '203.0.113.9']);
        $this->assertSame('203.0.113.9', RateLimitServiceProvider::key($anonymous));

        $attached = Request::create('/api/x', 'GET', server: ['REMOTE_ADDR' => '203.0.113.9']);
        $attached->attributes->set('authenticated_user', $this->user('user-a'));
        $this->assertSame('user-a', RateLimitServiceProvider::key($attached), 'the user AuthenticationMiddleware attached');

        $session = Request::create('/api/x', 'GET', server: ['REMOTE_ADDR' => '203.0.113.9']);
        $session->setUserResolver(fn () => $this->user('user-b'));
        $session->attributes->set('authenticated_user', $this->user('user-a'));
        $this->assertSame('user-b', RateLimitServiceProvider::key($session), 'the session user first');

        // No address (a request built outside HTTP): ip() is null. With trusted proxies configured
        // (TrustProxies sets them, statically, on any earlier HTTP test request) Symfony's ip() would
        // throw a TypeError for a null REMOTE_ADDR before returning, so they are cleared around it.
        [$proxies, $headers] = [Request::getTrustedProxies(), Request::getTrustedHeaderSet()];
        Request::setTrustedProxies([], $headers);
        try {
            $noAddress = Request::create('/api/x', 'GET', server: ['REMOTE_ADDR' => null]);
            $this->assertSame('', RateLimitServiceProvider::key($noAddress));
        } finally {
            Request::setTrustedProxies($proxies, $headers);
        }
    }

    #[Test]
    public function boot_registers_the_configured_limiters(): void
    {
        config(['ratelimits' => [
            'g10-probe' => ['max_attempts' => 2, 'decay_minutes' => 3],
            'g10-group' => ['inner' => ['max_attempts' => 1]],
        ]]);
        (new RateLimitServiceProvider(app()))->boot();

        $request = Request::create('/api/x', 'GET', server: ['REMOTE_ADDR' => '203.0.113.9']);
        $probe = RateLimiter::limiter('g10-probe');
        $group = RateLimiter::limiter('g10-group');
        $this->assertNotNull($probe);
        $this->assertNotNull($group);
        $limit = $probe($request);
        $this->assertInstanceOf(Limit::class, $limit);
        $this->assertSame([2, 180, '203.0.113.9'], [$limit->maxAttempts, $limit->decaySeconds, $limit->key]);
        $limit = $group($request);
        $this->assertInstanceOf(Limit::class, $limit);
        $this->assertSame([60, 60], [$limit->maxAttempts, $limit->decaySeconds]);
    }

    #[Test]
    public function the_throttle_middleware_refuses_the_request_over_the_limit(): void
    {
        config(['ratelimits' => ['g10-probe' => ['max_attempts' => 2, 'decay_minutes' => 1]]]);
        (new RateLimitServiceProvider(app()))->boot();

        $codes = [];
        foreach (range(1, 3) as $i) {
            try {
                $request = Request::create('/api/g10', 'GET', server: ['REMOTE_ADDR' => '203.0.113.10']);
                $codes[] = app(ThrottleRequests::class)->handle($request, fn () => new Response('ok'), 'g10-probe')->getStatusCode();
            } catch (ThrottleRequestsException $e) {
                $codes[] = $e->getStatusCode();
            }
        }
        $this->assertSame([200, 200, 429], $codes);
    }

    private function user(string $id): IdentityUser
    {
        $user = new IdentityUser;
        $user->setRawAttributes(['record_id' => $id]);

        return $user;
    }
}
