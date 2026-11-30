<?php

namespace NewSolari\Core\Entity;

use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Request date-times for the places Eloquent casts never see.
 *
 * DATETIME columns hold app-timezone wall-clock text. Models convert what they are given
 * (StoresDatesInAppTimezone), but DB::table()->insert/update/upsert, Builder::update() and
 * where() bindings do not: a raw '2026-12-01T15:00:00-06:00' was written or compared as text,
 * and a Carbon in another timezone was bound as its own wall-clock ('... 15:00:00', six hours
 * early). Pass such values through here first. Values without an offset keep meaning app time.
 */
final class AppTime
{
    /**
     * The value as a Carbon in the app timezone; null for null or ''.
     */
    public static function instant(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            // a copy, so the caller's date is not changed; through DateTimeImmutable because
            // Carbon::instance() of another Carbon class (CarbonImmutable, a subclass) re-applies
            // its settings, which moved Berlin's 1945-09-24 02:59:59 CEMT an hour (both
            // occurrences of that repeated hour are summer time)
            $date = Carbon::instance(DateTimeImmutable::createFromInterface($value));
        } elseif (is_numeric($value)) {
            $date = Carbon::createFromTimestamp($value);
        } elseif (is_string($value) || $value instanceof \Stringable) {
            $date = self::parse((string) $value); // no offset: parsed in the app timezone
        } else {
            // an array, bool or other object: no date (a (string) of an array was "Array to
            // string conversion"), refused as unparseable text is (Carbon's
            // InvalidFormatException is an InvalidArgumentException too)
            throw new InvalidArgumentException('Not a date: '.get_debug_type($value));
        }

        return $date->setTimezone(date_default_timezone_get());
    }

    /**
     * Text parsed the way Eloquent's date casts parse it (HasAttributes::asDateTime()), so a
     * builder write stores what a model would: 'Y-m-d' is that day's midnight, 'Y-m-d H:i:s'
     * goes through createFromFormat() (which rolls '23:60:00' over to the next day, where
     * Carbon::parse() threw), anything else through Carbon::parse().
     */
    private static function parse(string $value): Carbon
    {
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value) === 1) {
            // null only from a non-strict Carbon that could not read it: Carbon::parse() below
            $day = Carbon::createFromFormat('Y-m-d', $value);
            if ($day !== null) {
                return $day->startOfDay();
            }
        }

        try {
            $date = Carbon::createFromFormat('Y-m-d H:i:s', $value);
        } catch (InvalidArgumentException) {
            $date = false;
        }

        return $date ?: Carbon::parse($value);
    }

    /**
     * The value as the app-timezone text a DATETIME column holds; null and '' pass through.
     */
    public static function forStorage(mixed $value, string $format = 'Y-m-d H:i:s'): mixed
    {
        $instant = self::instant($value); // null exactly for null and ''

        return $instant === null ? $value : $instant->format($format);
    }
}
