<?php

namespace NewSolari\Core\Tests\Feature\Http;

use Firebase\JWT\JWT;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use NewSolari\Core\Security\AuthenticationMiddleware;
use NewSolari\Core\Security\RateLimitingMiddleware;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A route's `throttle:` limiter counts after the request is authenticated, so a limiter keyed by the
 * signed-in user (webos AppServiceProvider::limiterKey(), core RateLimitServiceProvider::key()) counts
 * against that user (REAUTH-429, 2026-12-06; verification/coverage/core.md CORE-50).
 *
 * The router sorts a route's middleware by the kernel's priority list. ThrottleRequests stands in it
 * before SubstituteBindings (the `api` group's); core's AuthenticationMiddleware (every app's
 * auth.api) was in no list, so on every route of the `api` group with a throttle - identity's
 * package routes, served here by webos: user and partition-app administration, record shares,
 * passkey registration, "log out everywhere" - the limiter ran first: no user yet, so a limiter keyed
 * by the user counted by the caller's address (everyone behind one address shared one budget), and an
 * unauthenticated request was counted before its 401. Every request here comes from one address, in
 * one clock minute (the windows follow the clock: UserRateLimit), with its own guard state (a fresh
 * application per request in production: forgetGuards()).
 *
 * Failing-first: on the code before, tests 1 to 3 fail (15 routes with the throttle first; the other
 * user refused; unauthenticated requests answered 429); 4 and 5 pin what is kept - sign-ins count by
 * address before anything else, and the global limit stays the global middleware.
 */
class ThrottleAfterAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private const PARTITION = 'partition-throttle-order';

    private const LIMIT = 3;

    private IdentityUser $alice;

    private IdentityUser $bob;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake();
        Carbon::setTestNow(Carbon::now()->startOfMinute()->addSecond());
        config([
            // the limiters under test, small; the global limit (per route and address before
            // authentication) lifted out of the way
            'ratelimits.passkey.register' => ['max_attempts' => self::LIMIT, 'decay_minutes' => 1],
            'ratelimits.write.standard' => ['max_attempts' => self::LIMIT, 'decay_minutes' => 1],
            'ratelimits.auth.login' => ['max_attempts' => self::LIMIT, 'decay_minutes' => 1],
            'ratelimits.global.max_attempts' => 10000,
            'ratelimits.global.max_attempts_limit' => 10000,
        ]);
        IdentityPartition::create(['record_id' => self::PARTITION, 'name' => 'Throttle Order', 'is_active' => true]);
        $this->alice = $this->makeUser('to_alice');
        $this->bob = $this->makeUser('to_bob');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeUser(string $username): IdentityUser
    {
        $user = IdentityUser::create(['partition_id' => self::PARTITION, 'username' => $username, 'email' => $username.'@example.test',
            'password_hash' => 'Throttle-Order-Password-123!', 'password_required' => true, 'is_active' => true, 'email_verified_at' => now()]);
        $user->partitions()->attach(self::PARTITION);

        return $user;
    }

    private function tokenFor(IdentityUser $user): string
    {
        $then = time() - 60;

        return JWT::encode([
            'iss' => config('jwt.oidc.issuer', 'https://auth.test.local'), 'aud' => 'solari',
            'iat' => $then, 'nbf' => $then, 'exp' => $then + 14400, 'original_iat' => $then,
            'jti' => Str::uuid()->toString(), 'sid' => bin2hex(random_bytes(16)), 'sub' => $user->record_id,
            'partition_id' => $user->partition_id, 'username' => $user->username,
            'is_system_user' => false, 'is_active' => true,
        ], (string) file_get_contents(base_path('tests/fixtures/oidc-test-private.pem')), 'RS256', (string) config('jwt.oidc.key_id', 'test-key-1'));
    }

    /** POST $uri as $user (null: no session): the status. */
    private function send(string $uri, ?IdentityUser $user): int
    {
        $headers = ['X-Partition-ID' => self::PARTITION];
        if ($user !== null) {
            $headers['Authorization'] = 'Bearer '.$this->tokenFor($user);
        }
        $status = $this->withHeaders($headers)->postJson($uri, [])->status();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $status;
    }

    /** @return array<string, array{0: string}> routes of identity's package (the `api` group) behind auth.api, each with a limiter keyed by the user */
    public static function userKeyedRoutes(): array
    {
        return [
            'passkey-register' => ['/api/passkeys/register/options'],
            'write-standard' => ['/api/users/{bob}/password-reset-link'],
        ];
    }

    private function uri(string $template): string
    {
        return str_replace('{bob}', $this->bob->record_id, $template);
    }

    /** 1. On every route behind authentication, the route's limiter runs after it. */
    #[Test]
    public function every_throttled_route_behind_authentication_counts_after_it(): void
    {
        $this->app->make(HttpKernel::class); // its constructor gives the router the aliases, groups and priority list
        $router = $this->app['router'];
        $behind = $first = $anonymous = [];
        foreach ($router->getRoutes() as $route) {
            $classes = array_map(fn (string $m) => explode(':', $m, 2)[0], array_values(array_filter($router->gatherRouteMiddleware($route), 'is_string')));
            $throttle = $auth = null;
            foreach ($classes as $i => $class) {
                $throttle ??= is_a($class, ThrottleRequests::class, true) ? $i : null;
                $auth ??= is_a($class, AuthenticationMiddleware::class, true) ? $i : null;
            }
            if ($throttle === null) {
                continue;
            }
            $name = implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri();
            if ($auth === null) {
                $anonymous[$name] = $throttle;

                continue;
            }
            $behind[] = $name;
            if ($throttle < $auth) {
                $first[] = $name;
            }
        }

        $this->assertGreaterThanOrEqual(40, count($behind), 'webos had 53 throttled routes behind authentication (2026-12-06)');
        $this->assertContains('POST api/passkeys/register/options', $behind);
        $this->assertContains('POST api/users/{id}/password-reset-link', $behind);
        $this->assertSame([], $first, 'routes whose limiter runs before authentication');
        $this->assertSame(0, $anonymous['POST api/auth/login'] ?? null, 'a sign-in\'s limiter is its first route middleware');
    }

    /** 2. A signed-in user's limit is their own: another user's requests from the same address spend none of it. */
    #[Test]
    #[DataProvider('userKeyedRoutes')]
    public function another_users_requests_at_one_address_never_spend_a_users_limit(string $template): void
    {
        $uri = $this->uri($template);
        for ($i = 1; $i <= self::LIMIT; $i++) {
            $this->assertNotSame(429, $this->send($uri,$this->alice), "alice's request {$i}");
        }

        $this->assertNotSame(429, $this->send($uri,$this->bob), 'bob refused: alice\'s requests spent his limit (counted by the address)');
        $this->assertSame(429, $this->send($uri,$this->alice), 'alice\'s own limit still holds');
    }

    /** 3. An unauthenticated request is answered 401 before the limiter, and spends nothing of anyone's. */
    #[Test]
    #[DataProvider('userKeyedRoutes')]
    public function an_unauthenticated_request_is_refused_before_the_limiter(string $template): void
    {
        $uri = $this->uri($template);
        $codes = [];
        for ($i = 0; $i < self::LIMIT + 2; $i++) {
            $codes[] = $this->send($uri,null);
        }

        $this->assertSame(array_fill(0, self::LIMIT + 2, 401), $codes, 'each one 401 (a 429: it was counted before it was refused)');
        for ($i = 1; $i <= self::LIMIT; $i++) {
            $this->assertNotSame(429, $this->send($uri,$this->alice), "alice's request {$i}");
        }
    }

    /** 4. Kept: sign-ins (no session) still count by address before anything else, whoever signs in. */
    #[Test]
    public function sign_ins_still_count_by_address(): void
    {
        $codes = [];
        for ($i = 0; $i <= self::LIMIT; $i++) {
            $codes[] = $this->postJson('/api/auth/login', ['username' => 'nobody_'.Str::random(8), 'password' => 'Not-The-Password-123!',
                'partition_id' => self::PARTITION])->status();
        }

        $this->assertNotContains(429, array_slice($codes, 0, self::LIMIT));
        $this->assertSame(429, $codes[self::LIMIT], 'the address\'s next sign-in in the minute');
    }

    /** 5. Kept: the global limit is the global middleware (it runs before any route middleware, keyed as before). */
    #[Test]
    public function the_global_limit_keeps_its_place(): void
    {
        $this->assertTrue($this->app->make(HttpKernel::class)->hasMiddleware(RateLimitingMiddleware::class));
        $router = $this->app['router'];
        foreach ($router->getRoutes() as $route) {
            $this->assertNotContains(RateLimitingMiddleware::class, array_map(fn ($m) => is_string($m) ? explode(':', $m, 2)[0] : '', $router->gatherRouteMiddleware($route)), $route->uri());
        }
    }
}
