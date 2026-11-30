<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Eris\Generator;
use Eris\Generators;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use NewSolari\Core\Providers\RateLimitServiceProvider;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;

/**
 * Core's RateLimitServiceProvider gives every limiter the limit the module copies of
 * App\Providers\RateLimitServiceProvider gave it (copied below as copyLimits(), the eight
 * identical copies' code), for generated `ratelimits` configs of the shapes the apps have —
 * limiters with both values, one or neither, nested groups — and requests from nobody, from the
 * user AuthenticationMiddleware attached, and from a session user, from IPv4 and IPv6 addresses:
 * the same names, the same max attempts and decay, and the same key.
 *
 * Not generated: an entry that is not an array (the copies registered it with the defaults, core
 * skips it) or whose limit is not an integer (the copies failed at the first request, core at
 * boot). No app's config has either (bin/named_limiters.py lists them all).
 */
class RateLimitServiceProviderPropertyTest extends PropertyTestCase
{
    private const NAMES = ['upload', 'public-read', 'write-strict', 'auth', 'global', 'ai-processing', 'bottles-send', 'push'];

    #[Test]
    public function core_resolves_the_limits_the_copies_resolved(): void
    {
        // an HTTP request always has an address (RateLimitServiceProviderTest covers a missing one)
        $this->property(200)->forAll(self::config(), Generators::elements(['none', 'attached', 'session', 'both']),
            Generators::elements(['203.0.113.7', '2001:db8::1', '127.0.0.1']))
            ->then(function (array $config, string $who, string $ip): void {
                $request = self::request($who, $ip);
                config(['ratelimits' => $config]);
                app()->forgetInstance(\Illuminate\Cache\RateLimiter::class);
                RateLimiter::clearResolvedInstance(\Illuminate\Cache\RateLimiter::class);
                (new RateLimitServiceProvider(app()))->boot();

                $core = [];
                foreach (array_keys($config) as $name) {
                    $limiter = RateLimiter::limiter($name);
                    $this->assertNotNull($limiter, "no limiter $name");
                    $limit = $limiter($request);
                    $this->assertInstanceOf(Limit::class, $limit);
                    $core[$name] = [$limit->maxAttempts, $limit->decaySeconds, (string) $limit->key];
                }
                $this->assertSame(self::copyLimits($config, $request), $core, self::show($config)." for $who from ".self::show($ip));
            });
    }

    /**
     * The copies' boot(), applied to one request (bottles/chat/... RateLimitServiceProvider).
     *
     * @param  array<string, array<string, mixed>>  $config
     * @return array<string, array{int, int, string}>
     */
    private static function copyLimits(array $config, Request $request): array
    {
        $out = [];
        foreach ($config as $name => $c) {
            $user = $request->user() ?? $request->attributes->get('authenticated_user');
            $key = $user ? $user->record_id : $request->ip();
            $limit = Limit::perMinutes($c['decay_minutes'] ?? 1, $c['max_attempts'] ?? 60)->by($key);
            $out[$name] = [$limit->maxAttempts, $limit->decaySeconds, (string) $limit->key];
        }

        return $out;
    }

    private static function request(string $who, string $ip): Request
    {
        $request = Request::create('/api/probe', 'GET', server: ['REMOTE_ADDR' => $ip]);
        if ($who === 'attached' || $who === 'both') {
            $request->attributes->set('authenticated_user', self::user('attached-user'));
        }
        if ($who === 'session' || $who === 'both') {
            $request->setUserResolver(static fn () => self::user('session-user'));
        }

        return $request;
    }

    private static function user(string $id): IdentityUser
    {
        $user = new IdentityUser;
        $user->setRawAttributes(['record_id' => $id]);

        return $user;
    }

    private static function config(): Generator
    {
        $limit = Generators::frequency([3, Generators::choose(1, 1000)], [1, Generators::elements([0, 1, 60, 10000])]);
        $decay = Generators::frequency([3, Generators::choose(1, 60)], [1, Generators::elements([0, 1, 1440])]);
        $entry = Generators::frequency(
            [4, Generators::associative(['max_attempts' => $limit, 'decay_minutes' => $decay])],
            [1, Generators::associative(['max_attempts' => $limit])],
            [1, Generators::associative(['decay_minutes' => $decay])],
            [1, Generators::associative(['login' => Generators::associative(['max_attempts' => $limit, 'decay_minutes' => $decay]),
                'register' => Generators::associative(['max_attempts' => $limit])])],
            [1, Generators::constant([])],
        );

        return Generators::map(static function (array $pairs): array {
            $config = [];
            foreach ($pairs as [$name, $value]) {
                $config[$name] = $value;
            }

            return $config;
        }, Generators::seq(Generators::tuple(Generators::elements(self::NAMES), $entry)));
    }
}
