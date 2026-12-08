<?php

namespace NewSolari\Core\Testing;

use Closure;
use ReflectionFunction;

/**
 * `$this->forgetGuards()` for a Laravel test: no authenticated user survives into the next request
 * (as in production, where every request starts a fresh application), and the forgotten guards
 * are really gone.
 *
 * Why not `$this->app['auth']->forgetGuards()`: every guard AuthManager builds registers a
 * `rebinding('request')` callback (Container::refresh, so the guard follows the request instance)
 * that holds the guard, and the container keeps the callback for its life. A test that forgets the
 * guards before every request therefore grows the container by one callback, and one guard with
 * its last user, groups and permissions, per request: about 40 KB kept after GC, so a property of
 * thousands of requests in one test climbed from ~54 MB to ~440 MB at x1000 and to 3.94 GB at
 * x10000 (MISC-7 found it in tasks; LEAK-7, wave 7b, moved the fix here for every module).
 *
 * This forgets the guards and drops exactly the 'request' callbacks that point at them: the
 * callbacks of everything else (the application's own, a guard still in use) stay. Nothing is
 * counted at setUp() and nothing depends on the order, unlike a trim back to a remembered number.
 *
 * Rejected alternative: Guard::forgetUser() on the existing guards (what the route sweep does)
 * builds no new guard at all, but only a guard that has that method (a closure-built RequestGuard
 * does not), and it keeps the guard's per-request caches; forgetGuards() makes the next request
 * resolve its user from scratch, which is what these tests mean.
 */
trait ForgetsGuards
{
    protected function forgetGuards(): void
    {
        $auth = $this->app['auth'];

        /** @var list<object> $forgotten */
        $forgotten = (function (): array {
            /** @phpstan-ignore-next-line AuthManager's own array */
            return array_values($this->guards);
        })->call($auth);

        $auth->forgetGuards();

        if ($forgotten === []) {
            return;
        }

        (function () use ($forgotten): void {
            /** @phpstan-ignore-next-line the container's own array */
            $callbacks = $this->reboundCallbacks['request'] ?? [];
            $kept = [];
            foreach ($callbacks as $callback) {
                if ($callback instanceof Closure) {
                    $target = (new ReflectionFunction($callback))->getClosureUsedVariables()['target'] ?? null;
                    if (is_object($target) && in_array($target, $forgotten, true)) {
                        continue;
                    }
                }
                $kept[] = $callback;
            }
            /** @phpstan-ignore-next-line the container's own array */
            $this->reboundCallbacks['request'] = $kept;
        })->call($this->app);
    }
}
