<?php

namespace NewSolari\Core\Security;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use NewSolari\Core\Support\UserRateLimit;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rate limiting middleware specifically for email-related endpoints.
 *
 * This middleware applies stricter rate limits to email endpoints
 * (password reset, email verification) to prevent:
 * - Email bombing attacks
 * - Brute force token attempts
 * - Email enumeration via timing attacks
 *
 * Default: 3 attempts per minute per IP
 *
 * A request is counted first, atomically, in its window's bucket, and refused when that count is
 * over the limit (UserRateLimit::count). It used to check, then count (tooManyAttempts(), then
 * RateLimiter::hit()): requests in parallel all passed the check before any was counted, and hit()
 * could leave its counter without a TTL (verification/smt m6). Windows follow the clock.
 */
class EmailRateLimitMiddleware
{
    /**
     * Maximum attempts allowed per decay period.
     */
    protected int $maxAttempts = 3;

    /**
     * Decay period in minutes.
     */
    protected int $decayMinutes = 1;

    public function __construct()
    {
        // config/ratelimits.php casts both (the core package's merged defaults where an app's own
        // file has no 'email' block): another type is a misconfiguration, reported, not made 0
        $maxAttempts = Config::integer('ratelimits.email.max_attempts', 3);
        $decayMinutes = Config::integer('ratelimits.email.decay_minutes', 1);

        // Ensure values are within reasonable bounds
        $this->maxAttempts = max(1, min($maxAttempts, 100));
        $this->decayMinutes = max(1, min($decayMinutes, 60));
    }

    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $this->resolveRequestSignature($request);

        // counted first (this request included), then compared: see the class comment
        [$hits, $retryAfter] = UserRateLimit::count($key, $this->decayMinutes * 60);

        if ($hits > $this->maxAttempts) {
            Log::warning('Email endpoint rate limit exceeded', [
                'ip' => $request->ip(),
                'path' => $request->path(),
                'retry_after' => $retryAfter,
            ]);

            $response = response()->json([
                'value' => false,
                'result' => 'Too many requests. Please wait before trying again.',
                'code' => 429,
                'retry_after' => $retryAfter,
            ], 429);

            $response->headers->add([
                'Retry-After' => $retryAfter,
                'X-RateLimit-Limit' => $this->maxAttempts,
                'X-RateLimit-Remaining' => 0,
            ]);

            return $response;
        }

        $response = $next($request);

        $remaining = max(0, $this->maxAttempts - $hits);
        $response->headers->add([
            'X-RateLimit-Limit' => $this->maxAttempts,
            'X-RateLimit-Remaining' => $remaining,
        ]);

        return $response;
    }

    /**
     * Generate a unique key for rate limiting based on IP and endpoint.
     */
    protected function resolveRequestSignature(Request $request): string
    {
        // Use IP + path to allow different email endpoints to have separate limits
        return 'email_rate_limit:'.sha1($request->ip().'|'.$request->path());
    }
}
