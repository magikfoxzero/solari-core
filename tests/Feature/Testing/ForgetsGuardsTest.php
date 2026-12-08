<?php

namespace NewSolari\Core\Tests\Feature\Testing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * LEAK-7 (wave 7b): `$this->app['auth']->forgetGuards()` before every request leaks one
 * `rebinding('request')` callback (holding the forgotten guard and its last user) per request for the
 * container's life; ForgetsGuards::forgetGuards() forgets the guards and drops those callbacks.
 */
class ForgetsGuardsTest extends TestCase
{
    use RefreshDatabase;

    private const PROBE = '/api/modules/frontend-manifest';

    private const REQUESTS = 25;

    /** @return int the 'request' rebinding callbacks the container holds now */
    private function requestCallbacks(): int
    {
        return (function (): int {
            return count($this->reboundCallbacks['request'] ?? []);
        })->call($this->app);
    }

    /** A request that builds the guard, as every authenticated request does. */
    private function oneRequest(): void
    {
        $this->app['auth']->guard();
        $this->getJson(self::PROBE);
        $this->flushHeaders();
    }

    #[Test]
    public function testThePlainForgetGuardsLeaksACallbackPerRequest(): void
    {
        $this->oneRequest();
        $before = $this->requestCallbacks();

        for ($i = 0; $i < self::REQUESTS; $i++) {
            $this->app['auth']->forgetGuards();
            $this->oneRequest();
        }

        // non-vacuity: the leak the trait removes is real, one callback per forgotten guard
        $this->assertGreaterThanOrEqual($before + self::REQUESTS, $this->requestCallbacks());
    }

    #[Test]
    public function testTheTraitKeepsTheRequestCallbacksFlat(): void
    {
        $this->oneRequest();
        $before = $this->requestCallbacks();

        for ($i = 0; $i < self::REQUESTS; $i++) {
            $this->forgetGuards();
            $this->oneRequest();
        }

        $this->assertSame($before, $this->requestCallbacks(), 'forgetGuards() left rebinding callbacks behind');
    }

    #[Test]
    public function testTheTraitStillForgetsTheGuardAndKeepsTheOthersCallbacks(): void
    {
        $guard = $this->app['auth']->guard();
        $before = $this->requestCallbacks();
        $this->app->rebinding('request', function (): void {
        });
        $foreign = $this->requestCallbacks();
        $this->assertSame($before + 1, $foreign);

        $this->forgetGuards();

        $this->assertNotSame($guard, $this->app['auth']->guard(), 'the guard survived forgetGuards()');
        // the guard's own callback went, the unrelated one stayed, the new guard added its own
        $this->assertSame($foreign, $this->requestCallbacks());
    }

    #[Test]
    public function testTheCallbackOfTheRequestInstanceStillReachesTheNewGuard(): void
    {
        $this->forgetGuards();
        $guard = $this->app['auth']->guard();
        $request = \Illuminate\Http\Request::create('/probe-after-forget');
        $this->app->instance('request', $request);

        $this->assertSame($request, $guard->getRequest(), 'the new guard no longer follows the request');
    }
}
