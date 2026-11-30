<?php

namespace NewSolari\Core\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Per-user request budgets and request throttles, counted atomically in fixed windows.
 *
 * Windows follow the clock: window w of a $decaySeconds budget is [w * decay, (w + 1) * decay).
 * Each window has a counter of its own, the window number in its key (a bucket): created at 0
 * with a TTL of two windows (add() is atomic: SET NX EX), then incremented — never read and
 * written back, reset, deleted or rewritten. So:
 *  - parallel attempts cannot all read the same count and pass. Get + compare + put did that
 *    (chat's /claude limit), and so do RateLimiter::attempt() and tooManyAttempts() + hit(), which
 *    check, then count (chat's message limit let 2 through a limit of 1);
 *  - no write erases another attempt's count. Illuminate\Cache\RateLimiter::increment() and the
 *    previous version here "repaired" a counter that expired between add() and INCR with put(),
 *    which also overwrote the attempts that incremented the recreated counter in between (a
 *    limit of 2 let 3 through in one window: verification/smt m6, replayed on that code);
 *  - no counter is left without a TTL (RateLimiter's creator incremented an expired counter back
 *    without one, and the user stayed limited until eviction): the bucket of window w is created
 *    inside w and lives two windows, so it outlives every attempt that read the clock in w —
 *    assuming an attempt runs its two commands within one window of reading the clock.
 * Of N parallel attempts in one window exactly min(N, $maxAttempts) get through. A refused
 * attempt is counted too; it cannot prolong anything, the window is the clock's. An attempt can
 * be given back (reserve(), then release(): a DECR of the bucket it was counted in, never a reset),
 * the way bottles' spam reservations are.
 *
 * Used by: files    FilesController::upload (ai_processing) and ::processAI,
 *          receipts ReceiptsController::store (with a file) and ::reprocess,
 *          chat     RateLimitedCommand::checkRateLimit (/claude, /claude-private) and
 *                   ChatMessageController::store (messages per minute),
 *          every app's `throttle` middleware (the named limiters): Http\Middleware\ThrottleRequests,
 *          every app's global limit (Security\RateLimitingMiddleware) and `throttle.email`
 *          (Security\EmailRateLimitMiddleware),
 *          identity ReauthGuard (re-authentication failures, in the shared store: reserve/release).
 * Proved for every interleaving of up to 6 attempts, limits 1..3: verification/smt m6.
 */
final class UserRateLimit
{
    /** Key prefix of the window counters. */
    public const PREFIX = 'rate-window:';

    /**
     * Count one attempt for $user under $name.
     *
     * @return int|null null when the attempt is allowed; otherwise the seconds until the window resets
     */
    public static function hit(string $name, object $user, int $maxAttempts, int $decaySeconds = 60): ?int
    {
        return self::hitKey($name.':'.self::userKey($user), $maxAttempts, $decaySeconds);
    }

    /**
     * Count one attempt against an explicit key (callers that scope the budget further, e.g. by
     * partition).
     *
     * @return int|null null when allowed; otherwise the seconds until the window resets
     */
    public static function hitKey(string $key, int $maxAttempts, int $decaySeconds = 60): ?int
    {
        $maxAttempts = max(1, $maxAttempts);
        [$hits, $retryAfter] = self::count($key, $decaySeconds);
        if ($hits <= $maxAttempts) {
            return null;
        }

        return $retryAfter;
    }

    /**
     * Count one attempt for $key in the current window.
     *
     * @return array{0: int, 1: int} the attempts in this window, this one included, and the
     *                               seconds until the window ends (at least 1)
     */
    public static function count(string $key, int $decaySeconds = 60): array
    {
        [$hits, $retryAfter] = self::reserve($key, $decaySeconds);

        return [$hits, $retryAfter];
    }

    /**
     * count(), in $store (default: the limiter store), and the bucket the attempt was counted in:
     * release() gives the attempt back there.
     *
     * @return array{0: int, 1: int, 2: string} the attempts in this window, this one included, the
     *                                          seconds until the window ends (at least 1), and the
     *                                          bucket
     */
    public static function reserve(string $key, int $decaySeconds = 60, ?Repository $store = null): array
    {
        $decaySeconds = max(1, $decaySeconds);
        $now = Carbon::now()->getTimestamp();
        $window = intdiv($now, $decaySeconds);
        $bucket = self::bucketKey($key, $decaySeconds, $window);
        $store ??= self::store();
        $store->add($bucket, 0, $decaySeconds * 2);
        $hits = (int) $store->increment($bucket);

        return [$hits, max(1, ($window + 1) * $decaySeconds - $now), $bucket];
    }

    /**
     * Give back one attempt reserve() counted: a DECR of the bucket it was counted in. Never a
     * reset or a delete, which would erase the attempts counted there in parallel. The bucket
     * outlives every attempt that read the clock in its window (two windows), so the DECR finds it.
     */
    public static function release(string $bucket, ?Repository $store = null): void
    {
        ($store ?? self::store())->decrement($bucket);
    }

    /**
     * The attempts counted for $key in the current window so far. A read: for display, and for
     * limits that count after the fact; never to decide an attempt that is counted afterwards.
     *
     * @return array{0: int, 1: int} the attempts and the seconds until the window ends (at least 1)
     */
    public static function attempts(string $key, int $decaySeconds = 60): array
    {
        $decaySeconds = max(1, $decaySeconds);
        $now = Carbon::now()->getTimestamp();
        $window = intdiv($now, $decaySeconds);
        // a counter: an int, or its digits as the store returns them (Redis); anything else is
        // no count (another release's key), as a missing bucket
        $stored = self::store()->get(self::bucketKey($key, $decaySeconds, $window), 0);
        $hits = is_int($stored) ? $stored : (is_string($stored) && ctype_digit($stored) ? (int) $stored : 0);

        return [$hits, max(1, ($window + 1) * $decaySeconds - $now)];
    }

    /** Attempts left in the current window for $key. */
    public static function remaining(string $key, int $maxAttempts, int $decaySeconds = 60): int
    {
        return max(0, max(1, $maxAttempts) - self::attempts($key, $decaySeconds)[0]);
    }

    /** The counter of window $window of the $decaySeconds budget $key. */
    public static function bucketKey(string $key, int $decaySeconds, int $window): string
    {
        return self::PREFIX.$decaySeconds.':'.$window.':'.$key;
    }

    /** The identity a budget is kept under: the auth identifier (record_id for IdentityUser). */
    public static function userKey(object $user): string
    {
        $id = method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->record_id ?? null);
        if (is_string($id) || is_int($id)) {
            return (string) $id;
        }

        // no identity: share one budget rather than give each object its own
        return 'unidentified';
    }

    /** The limiter store (cache.limiter, else the default store). */
    private static function store(): Repository
    {
        $name = config('cache.limiter');

        return Cache::store(is_string($name) && $name !== '' ? $name : null);
    }
}
