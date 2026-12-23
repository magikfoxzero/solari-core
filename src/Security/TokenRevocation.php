<?php

namespace NewSolari\Core\Security;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Token revocation and session cut-off, shared by every app (core and each module service).
 *
 * Why a dedicated store: every app has its own cache key prefix (CACHE_PREFIX defaults to the app
 * name, notes hard-codes 'notes_cache_'), so a revocation the identity service wrote with
 * Cache::put('jwt_blacklist_<jti>') was invisible to core and every other service — a logged-out or
 * rotated token kept working everywhere except identity for its whole lifetime. These keys live in
 * the 'solari-shared' cache store, which CoreServiceProvider::defineSharedCacheStore() defines in
 * every app as the app's default store with ONE fixed key prefix. On Redis the connection prefix
 * (REDIS_PREFIX) is already common to all apps, so the full keys are identical everywhere. (Apps
 * must also agree on the Redis cache database, REDIS_CACHE_DB, which they do by default.)
 *
 * Contract:
 *  - revoke($jti, $ttl)              mark one token revoked (logout, rotation, explicit revoke)
 *  - revokeOnce($jti, $ttl)          atomic add: true if this call revoked it, false if it already was
 *                                    (refresh-token replay detection)
 *  - isRevoked($jti)
 *  - revokeSession($sid, $ttl)       end one whole session (logout): every token carrying its `sid`
 *                                    claim, including one a refresh racing the logout issued
 *  - isTokenRevoked($payload)        its jti or its session (sid) is revoked
 *  - isBeforeCutoff($payload, $cut)  the token's session began before the user's tokens_valid_after
 *                                    (password change/reset, deactivation, "log out everywhere")
 *
 * The cut-off (identity_users.tokens_valid_after) is always UTC wall-clock text in the column,
 * whatever any app's timezone: cutoffForStorage() writes it, cutoffTimestamp() reads it as an
 * instant. Apps may run in different timezones and read each other's writes, so app-timezone text
 * (what a plain 'datetime' cast stores) would be read hours off by an app in another zone.
 */
final class TokenRevocation
{
    public const STORE = 'solari-shared';

    public const STORE_PREFIX = 'solari_shared_';

    /** Format of identity_users.tokens_valid_after (UTC wall clock, whole seconds). */
    public const CUTOFF_FORMAT = 'Y-m-d H:i:s';

    private const KEY = 'jwt_revoked:';

    private const SESSION_PREFIX = 'sid:';

    public static function store(): Repository
    {
        return Cache::store(self::STORE);
    }

    /**
     * Mark one token revoked. Throws when the shared store cannot be written: a caller that
     * reports success (logout) must know the revocation did not happen.
     */
    public static function revoke(string $jti, int $ttlSeconds): void
    {
        if (! self::store()->put(self::KEY.$jti, true, max(1, $ttlSeconds))) {
            throw new \RuntimeException('The token revocation could not be stored');
        }
    }

    public static function revokeOnce(string $jti, int $ttlSeconds): bool
    {
        return self::store()->add(self::KEY.$jti, true, max(1, $ttlSeconds));
    }

    public static function isRevoked(string $jti): bool
    {
        return self::store()->has(self::KEY.$jti);
    }

    /**
     * End a whole session: every token whose `sid` claim is $sid is refused from now on, by every
     * app's middleware and by /auth/refresh. Throws like revoke().
     */
    public static function revokeSession(string $sid, int $ttlSeconds): void
    {
        self::revoke(self::SESSION_PREFIX.$sid, $ttlSeconds);
    }

    public static function isSessionRevoked(?string $sid): bool
    {
        return is_string($sid) && $sid !== '' && self::isRevoked(self::SESSION_PREFIX.$sid);
    }

    /**
     * Whether the token is revoked, by its own jti or by its session (sid). Every reader refuses
     * a session token without a sid (AuthenticationMiddleware); a record without one - a WS token
     * minted by a request that no JWT authenticated - is judged by its jti alone.
     *
     * @param  array<string, mixed>|object  $payload
     */
    public static function isTokenRevoked(array|object $payload): bool
    {
        $payload = (array) $payload;
        $jti = $payload['jti'] ?? null;
        if (is_string($jti) && $jti !== '' && self::isRevoked($jti)) {
            return true;
        }

        $sid = $payload['sid'] ?? null;

        return is_string($sid) && self::isSessionRevoked($sid);
    }

    /**
     * True when the token belongs to a session that began before $cutoff (the user's
     * tokens_valid_after). Uses original_iat — the session start, carried across refreshes — and
     * falls back to iat. A token with no issue time at all, or one that is no time (1e30), is treated as
     * before the cut-off.
     * Instants are compared: a string cut-off without an offset is the column's UTC text.
     *
     * @param  array<string, mixed>|object  $payload
     */
    public static function isBeforeCutoff(array|object $payload, \DateTimeInterface|string|int|null $cutoff): bool
    {
        $cut = self::cutoffTimestamp($cutoff);
        if ($cut === null) {
            return false;
        }

        $payload = (array) $payload;
        $issued = $payload['original_iat'] ?? $payload['iat'] ?? null;
        $issuedAt = is_numeric($issued) ? \NewSolari\Core\Support\Seconds::orNull($issued) : null;

        return $issuedAt === null || $issuedAt < $cut;
    }

    /**
     * The cut-off as unix seconds; null for none. Strings without an offset are UTC (the column's
     * representation), never the app timezone.
     *
     * $cutoff is the stored value as read (`->value('tokens_valid_after')`, the model attribute):
     * a date-time, an epoch, or its text. Anything else is not a cut-off this code ever wrote
     * (`(string)` of it was "Array to string conversion"): refused, loudly.
     *
     * @throws \InvalidArgumentException for a value of another type
     */
    public static function cutoffTimestamp(mixed $cutoff): ?int
    {
        if ($cutoff === null || $cutoff === '') {
            return null;
        }

        return match (true) {
            $cutoff instanceof \DateTimeInterface => $cutoff->getTimestamp(),
            is_int($cutoff) => $cutoff,
            is_numeric($cutoff) => \NewSolari\Core\Support\Seconds::of($cutoff),
            is_string($cutoff) => Carbon::parse($cutoff, 'UTC')->getTimestamp(),
            default => throw new \InvalidArgumentException('A session cut-off is a date-time, an epoch or its text, '.get_debug_type($cutoff).' given'),
        };
    }

    /**
     * The column text for a cut-off instant: UTC wall clock, whatever the app timezone. Every
     * writer of identity_users.tokens_valid_after goes through this (the model cast included).
     */
    public static function cutoffForStorage(\DateTimeInterface|int $at): string
    {
        $epoch = $at instanceof \DateTimeInterface ? $at->getTimestamp() : $at;

        return gmdate(self::CUTOFF_FORMAT, $epoch);
    }

    /**
     * The cut-off a credential event sets: the NEXT whole second, so every token issued in the
     * event's own second (iat claims are whole seconds) is cut too — a login that verified the old
     * password and was issued its token a few milliseconds after a reset committed must not
     * survive it. Also strictly after the current cut-off: two events in one second must each cut
     * the sessions the first one started (its re-issued session begins AT its cut-off). The
     * session that made the change, if it continues, starts at the returned value.
     */
    public static function nextCutoff(mixed $current = null, ?int $now = null): int
    {
        $next = ($now ?? time()) + 1;
        $current = self::cutoffTimestamp($current);

        return $current !== null && $current >= $next ? $current + 1 : $next;
    }
}
