<?php

namespace NewSolari\Core\Support;

/**
 * Unix seconds read from a token's claims or a stored row, as an int. What `(int)` gives, but for a number
 * past the integer range: a float (JSON has 1e30; SQLite keeps 2^64 as a REAL) has no integer value, and
 * since PHP 8.5 casting it is a warning, which Laravel turns into an exception; a text ('1e30') silently
 * becomes PHP_INT_MAX. Any number from FAR on is read as FAR (or -FAR): later (earlier) than any real time,
 * and with room to add an age to it without leaving the range. NAN is 0, as `(int)` made it.
 *
 * of() is for a time whose FAR reading refuses (a lockout's end, an expiry a revocation must outlast).
 * Where a far future would let something pass (when a token was issued, when its session began), it would
 * be taken for a real answer: ask orNull(), and refuse null.
 */
final class Seconds
{
    /** 2^62: half the integer range, some 146 billion years. */
    public const FAR = 4611686018427387904;

    /** @param  int|float|numeric-string  $seconds */
    public static function of(int|float|string $seconds): int
    {
        $value = (float) $seconds;
        if (is_nan($value)) {
            return 0;
        }

        return abs($value) < self::FAR ? (int) $seconds : ($value < 0 ? -self::FAR : self::FAR);
    }

    /**
     * The same, but null for what of() reads as FAR, and for NAN.
     *
     * @param  int|float|numeric-string  $seconds
     */
    public static function orNull(int|float|string $seconds): ?int
    {
        return abs((float) $seconds) < self::FAR ? (int) $seconds : null;
    }
}
