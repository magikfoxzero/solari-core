<?php

namespace NewSolari\Core\Security;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use NewSolari\Core\Support\UserRateLimit;
use Symfony\Component\HttpFoundation\Response;

/**
 * The global limit every app runs on every request: per user and path (else route and IP, else
 * IP), ratelimits.global.max_attempts per decay_minutes.
 *
 * A request is counted first, atomically, in its window's bucket, and refused when that count is
 * over the limit (UserRateLimit::count). It used to check, then count (tooManyAttempts(), then
 * RateLimiter::hit()): requests in parallel all passed the check before any was counted (a limit
 * of 1 let 2 through), and hit() could leave its counter without a TTL when the counter expired
 * between its add() and INCR, so later windows started part used (verification/smt m6). Windows
 * follow the clock (UserRateLimit); a refused request is counted too, which prolongs nothing.
 */
class RateLimitingMiddleware
{
    /**
     * The maximum number of attempts allowed.
     *
     * @var int
     */
    protected $maxAttempts;

    /**
     * The number of minutes to throttle for.
     *
     * @var int
     */
    protected $decayMinutes;

    /**
     * Create a new middleware instance.
     *
     * @return void
     */
    public function __construct()
    {
        // Validate and sanitize rate limit config values
        // Must be positive integers within reasonable bounds. Every app's config/ratelimits.php
        // casts them (or the core package's merged defaults apply): a value of another type is a
        // misconfiguration, which Config::integer() reports instead of `(int)` turning it into 0.
        $maxAttempts = Config::integer('ratelimits.global.max_attempts', 200);
        $decayMinutes = Config::integer('ratelimits.global.decay_minutes', 1);

        // Define bounds from config (prevents misconfiguration from causing security issues)
        $minAttempts = Config::integer('ratelimits.global.min_attempts', 10);
        $maxAttemptsLimit = Config::integer('ratelimits.global.max_attempts_limit', 10000);
        $minDecay = Config::integer('ratelimits.global.min_decay', 1);
        $maxDecay = Config::integer('ratelimits.global.max_decay', 60);

        // Clamp values within bounds to prevent bypass (too high) or DoS (too low)
        $this->maxAttempts = max($minAttempts, min($maxAttempts, $maxAttemptsLimit));
        $this->decayMinutes = max($minDecay, min($decayMinutes, $maxDecay));

        // Log warning if values were clamped
        if ($maxAttempts !== $this->maxAttempts || $decayMinutes !== $this->decayMinutes) {
            Log::warning('RateLimitingMiddleware: Config values clamped to bounds', [
                'original_max_attempts' => $maxAttempts,
                'original_decay_minutes' => $decayMinutes,
                'clamped_max_attempts' => $this->maxAttempts,
                'clamped_decay_minutes' => $this->decayMinutes,
                'bounds' => "attempts: {$minAttempts}-{$maxAttemptsLimit}, decay: {$minDecay}-{$maxDecay}",
            ]);
        }
    }

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $this->resolveRequestSignature($request);

        // counted first (this request included), then compared: see the class comment
        [$hits, $retryAfter] = UserRateLimit::count($key, $this->decayMinutes * 60);

        Log::debug('Rate limiting check', [
            'key' => $key,
            'ip' => $request->ip(),
            'path' => $request->path(),
            'attempts' => $hits,
        ]);

        if ($hits > $this->maxAttempts) {
            Log::warning('Rate limit exceeded', [
                'key' => $key,
                'ip' => $request->ip(),
                'path' => $request->path(),
                'retry_after' => $retryAfter,
            ]);

            $response = response()->json([
                'value' => false,
                'result' => 'Too many requests',
                'code' => 429,
                'retry_after' => $retryAfter,
            ], 429);

            $response->headers->add([
                'Retry-After' => $retryAfter,
            ]);

            return $this->addHeaders(
                $response,
                $this->maxAttempts,
                0 // No remaining attempts when rate limited
            );
        }

        $response = $next($request);

        return $this->addHeaders(
            $response,
            $this->maxAttempts,
            $this->calculateRemainingAttempts($hits)
        );
    }

    /**
     * Resolve request signature.
     *
     * @param  \Illuminate\Http\Request  $request
     */
    protected function resolveRequestSignature($request): string
    {
        // the user's id (a record id; an auth identifier that is no string or int identifies
        // nobody, and the request is counted by route and IP below)
        $userId = $request->user()?->getAuthIdentifier();
        if (is_string($userId) || is_int($userId)) {
            return sha1($userId.'|'.$request->path());
        }

        if ($route = $request->route()) {
            return sha1($route->getDomain().'|'.$route->uri().'|'.$request->ip());
        }

        // no client address (no REMOTE_ADDR): those requests share one bucket, as sha1(null) gave
        return sha1($request->ip() ?? '');
    }

    /**
     * The attempts left in the window after this request ($hits: its place in the window's count).
     */
    protected function calculateRemainingAttempts(int $hits): int
    {
        return max(0, $this->maxAttempts - $hits);
    }

    /**
     * Add the limit header information to the given response.
     */
    protected function addHeaders(Response $response, int $maxAttempts, int $remainingAttempts): Response
    {
        $response->headers->add([
            'X-RateLimit-Limit' => $maxAttempts,
            'X-RateLimit-Remaining' => $remainingAttempts,
        ]);

        return $response;
    }
}
