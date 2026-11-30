<?php

namespace NewSolari\Core\Security;

use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests;
use NewSolari\Core\Support\UserRateLimit;

/**
 * Every app's `throttle` middleware — the named limiters (RateLimiter::for) and `throttle:N,M` —
 * bound over Illuminate's ThrottleRequests in CoreServiceProvider: the same limits, keys, 429
 * response (ThrottleRequestsException, or the limit's response callback) and X-RateLimit /
 * Retry-After headers, counted the way UserRateLimit counts.
 *
 * Illuminate's ThrottleRequests checks, then counts (tooManyAttempts(), then hit()): requests in
 * parallel all pass the check before any of them is counted (a limit of 1 let 2 through). And
 * RateLimiter::hit() can leave its counter without a TTL when the counter expires between its
 * add() and INCR; the counter then never expires (verification/smt m6). ThrottleRequestsWithRedis
 * (`throttleWithRedis()`) checks with one Lua script and counts with another, so it races the
 * same way (m6 shows it), and it counts on the default Redis connection, where the apps share
 * one prefix: same-named limiters of different apps would draw on one budget.
 *
 * Here a request is counted first, atomically, in its window's bucket, and refused when that
 * count is over the limit. Windows follow the clock (UserRateLimit). A limit with an after()
 * callback (counted only for some responses; no app registers one) is checked against its
 * window's count so far and counted after the response, as Illuminate does: that part cannot be
 * atomic.
 */
class AtomicThrottleRequests extends ThrottleRequests
{
    /** @var array<string, array{0: int, 1: int}> per limit key: attempts in its window, seconds until the window ends */
    private array $windows = [];

    /**
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next  the rest of the pipeline (Router: prepareResponse(), a Response)
     * @param  array<int, object{key: string, maxAttempts: int, decaySeconds: int, afterCallback: (callable(\Symfony\Component\HttpFoundation\Response): bool)|null, responseCallback: callable|null}>  $limits  the limit objects ThrottleRequests builds (handle(): throttle:N,M; handleRequestUsingNamedLimiter(): a named limiter's Limits)
     * @return \Symfony\Component\HttpFoundation\Response
     *
     * @throws \Illuminate\Http\Exceptions\ThrottleRequestsException
     */
    protected function handleRequest($request, Closure $next, array $limits)
    {
        foreach ($limits as $limit) {
            if ($limit->afterCallback) {
                $this->windows[$limit->key] = UserRateLimit::attempts($limit->key, $limit->decaySeconds);
                if ($this->windows[$limit->key][0] >= $limit->maxAttempts) {
                    throw $this->buildException($request, $limit->key, $limit->maxAttempts, $limit->responseCallback);
                }

                continue;
            }

            $this->windows[$limit->key] = UserRateLimit::count($limit->key, $limit->decaySeconds);
            if ($this->windows[$limit->key][0] > $limit->maxAttempts) {
                throw $this->buildException($request, $limit->key, $limit->maxAttempts, $limit->responseCallback);
            }
        }

        $response = $next($request);

        foreach ($limits as $limit) {
            if ($limit->afterCallback && ($limit->afterCallback)($response)) {
                $this->windows[$limit->key] = UserRateLimit::count($limit->key, $limit->decaySeconds);
            }

            $response = $this->addHeaders(
                $response,
                $limit->maxAttempts,
                $this->calculateRemainingAttempts($limit->key, $limit->maxAttempts)
            );
        }

        return $response;
    }

    /**
     * Seconds until the window of $key ends.
     *
     * @param  string  $key
     * @return int
     */
    protected function getTimeUntilNextRetry($key)
    {
        return $this->windows[$key][1] ?? parent::getTimeUntilNextRetry($key);
    }

    /**
     * @param  string  $key
     * @param  int  $maxAttempts
     * @param  int|null  $retryAfter
     * @return int
     */
    protected function calculateRemainingAttempts($key, $maxAttempts, $retryAfter = null)
    {
        if ($retryAfter !== null) {
            return 0;
        }

        return max(0, $maxAttempts - ($this->windows[$key][0] ?? 0));
    }
}
