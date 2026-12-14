<?php

namespace NewSolari\Core\Entity\Traits;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\Date;

/**
 * Store a date-time as the instant it names.
 *
 * Eloquent's datetime cast (HasAttributes::fromDateTime) parses the value and writes its
 * wall-clock text without converting it to the app timezone, and reads that text back in the app
 * timezone (asDateTime). So '2026-12-01T15:00:00-06:00' was stored as '2026-12-01 15:00:00' and
 * read back as 15:00Z, six hours early; a Carbon or DateTime in another timezone lost its zone
 * the same way. fromDateTime() here converts every value to the app timezone (PHP's default
 * zone, which Laravel sets from app.timezone and which asDateTime() reads stored text in)
 * before formatting. Values without an offset are parsed in that zone, so they keep meaning app
 * time; unix timestamps are instants already.
 *
 * A calendar date ('date' / 'immutable_date' cast) is not an instant: '2026-12-01T00:00:00+09:00'
 * or a Carbon at 23:30 in Chicago names 1 December, and converting either to UTC would store a
 * different day. setAttribute() keeps those as written (Eloquent's old behaviour for them), and
 * toArray()/toJson() send them as the date itself ('2026-12-01'). Eloquent serialized them as
 * midnight UTC ('2026-12-01T00:00:00.000000Z'), which a browser west of UTC shows as 30
 * November. Datetimes and timestamps are still serialized as instants.
 *
 * Used by BaseEntity (whose own setAttribute() calls calendarDateAsWritten()); models that
 * extend Eloquent's Model directly use this trait themselves. Query-builder writes and where()
 * bindings bypass casts: pass request values through NewSolari\Core\Entity\AppTime there.
 */
trait StoresDatesInAppTimezone
{
    /**
     * Convert a DateTime (or anything asDateTime() parses) to storable app-timezone text.
     *
     * @param  mixed  $value
     * @return string|null
     */
    public function fromDateTime($value)
    {
        // no date: null ('' too, see emptyDateAsNull()); any other value is parsed below
        if ($value === null || $value === '') {
            return null;
        }

        // a calendar date from calendarDateAsWritten(): stored as written, see there
        if ($value instanceof CalendarDateText) {
            return $value->text;
        }

        // A date-time object is the instant it holds, converted without parsing any wall clock:
        // asDateTime() re-parsed a DateTime's wall clock in its zone, which in a repeated DST hour
        // can pick the other of the two (DateTimeImmutable 2026-10-25 02:30 CEST, Europe/Berlin,
        // = 00:30Z, was stored as 01:30Z), and Date::instance() of a Carbon does the same where
        // both occurrences are summer time (Berlin, 24 September 1945, 02:59:59 CEMT).
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone(date_default_timezone_get()))
                ->format($this->getDateFormat());
        }

        // asDateTime() may hand back the caller's own Carbon: convert a copy
        $date = clone $this->asDateTime($value);

        return $date->setTimezone(date_default_timezone_get())->format($this->getDateFormat());
    }

    /**
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    public function setAttribute($key, $value)
    {
        return parent::setAttribute($key, $this->calendarDateAsWritten($key, $this->emptyDateAsNull($key, $value)));
    }

    /**
     * '' for a date or date-time attribute is no date: null. Eloquent formats a date attribute
     * only when the value is truthy, so '' was stored as it is, and MySQL refuses it ("Incorrect
     * datetime value: ''"), a 500. HTTP input reaches here as null already (ConvertEmptyStrings-
     * ToNull); a writer outside a request (a command, a job, a service call) did not. Mutated
     * attributes get the value as given.
     *
     * @param  string  $key
     */
    protected function emptyDateAsNull($key, mixed $value): mixed
    {
        if ($value === '' && $this->isDateAttribute($key)
            && ! $this->hasSetMutator($key) && ! $this->hasAttributeSetMutator($key)) {
            return null;
        }

        return $value;
    }

    /**
     * For a 'date' / 'immutable_date' attribute, the value as the wall-clock text of its own
     * timezone (what Eloquent stored before), wrapped so that fromDateTime() stores the text
     * as it is. Neither step parses the date in the app timezone any more: that moved a day the
     * app timezone skipped to the next one (Pacific/Kiritimati went from 30 December 1994 to
     * 1 January 1995, so '1994-12-31' was stored as '1995-01-01 00:00:00'). A date-time object
     * gives its own wall clock, zone-less text naming its own day is taken as written, anything
     * else (offsets, 'tomorrow', timestamps) is read as before. Other attributes: unchanged.
     *
     * @param  string  $key
     */
    protected function calendarDateAsWritten($key, mixed $value): mixed
    {
        if (empty($value)
            || ! $this->hasCast($key, ['date', 'immutable_date'])
            || $this->hasSetMutator($key) // a mutator gets the value as given
            || $this->hasAttributeSetMutator($key)) {
            return $value;
        }

        $text = null;
        if ($value instanceof DateTimeInterface) {
            $text = $value->format($this->getDateFormat());
        } elseif (($written = self::wallClockAsWritten($value)) !== null) {
            $text = $written->format($this->getDateFormat());
        }

        return new CalendarDateText($text ?? $this->asDateTime($value)->format($this->getDateFormat()));
    }

    /**
     * Whether a 'date' / 'immutable_date' attribute is unchanged, compared as the wall-clock text
     * it is (calendarDateAsWritten() stores it as written). Eloquent compares both sides through
     * fromDateTime(), which reads offset-less text in the app timezone: on a day that timezone
     * skipped both sides moved to the next day, so a change to or from it looked like none and was
     * not saved (Pacific/Kiritimati: '1994-12-31' and '1995-01-01' both read as 1 January 1995; an
     * event's end date moved to 1994-12-31 answered 200 and kept 1995-01-01 - events' deep run,
     * 2026-12-07). Other attributes and other values: Eloquent's check.
     *
     * @param  string  $key
     * @return bool
     */
    public function originalIsEquivalent($key)
    {
        if ($this->hasCast($key, ['date', 'immutable_date']) && array_key_exists($key, $this->original)) {
            $now = self::plainWallClock($this->attributes[$key] ?? null);
            $was = self::plainWallClock($this->original[$key]);
            if ($now !== null && $was !== null) {
                return $now === $was;
            }
        }

        return parent::originalIsEquivalent($key);
    }

    /** Zone-less text naming its own day (as calendarDateAsWritten() takes it) as the wall clock it names; else null. */
    private static function plainWallClock(mixed $value): ?string
    {
        return self::wallClockAsWritten($value)?->format('Y-m-d H:i:s.u');
    }

    /**
     * A stored calendar date as Eloquent's date cast reads it (that day's midnight in the app
     * timezone) — except a day the app timezone skipped, which has no midnight there and which
     * PHP moved to the next day: that one is returned at midnight UTC, still showing its date.
     *
     * @param  mixed  $value
     * @return \Illuminate\Support\Carbon
     */
    protected function asDate($value)
    {
        $date = parent::asDate($value);
        $day = self::dayAsWritten($value);
        if ($day !== null && $date->format('Y-m-d') !== $day) {
            // null only from a non-strict factory that cannot read it: the parent's date then
            $utcDay = Date::createFromFormat('!Y-m-d', $day, 'UTC');
            if ($utcDay !== null) {
                return $utcDay;
            }
        }

        return $date;
    }

    /**
     * Serialize 'date' / 'immutable_date' casts as 'Y-m-d' (Eloquent: serializeDate(), an
     * instant at midnight UTC). Mutated (accessor) attributes are left to their accessor.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $mutatedAttributes  Eloquent's own parameter type (the accessor names)
     * @return array<string, mixed>
     */
    protected function addCastAttributesToArray(array $attributes, array $mutatedAttributes)
    {
        $calendarDates = [];
        foreach ($this->getCasts() as $key => $cast) {
            if (($cast === 'date' || $cast === 'immutable_date')
                && isset($attributes[$key])
                && ! in_array($key, $mutatedAttributes, true)) {
                $calendarDates[$key] = $this->asDate($attributes[$key])->format('Y-m-d');
            }
        }

        return array_replace(parent::addCastAttributesToArray($attributes, $mutatedAttributes), $calendarDates);
    }

    /**
     * Zone-less text that names its own day ('1994-12-31', 'Sat 1994-12-31', '1994-12-31 12:00 pm') as the
     * wall clock it names, read in UTC, a zone without skipped days or DST gaps: the same wall clock as in
     * any zone where it exists, and the one written where it does not (read in Pacific/Kiritimati,
     * 'Sat 1994-12-31' was 1 January 1995). Null for anything else: text with a zone or offset (read in
     * its own), text relative to now ('tomorrow': the app timezone's), a number (a timestamp to
     * Eloquent, '20261201' too), text that is no date ('2026-13-45') and values that are not text.
     */
    private static function wallClockAsWritten(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || is_numeric($value)) {
            return null;
        }
        $parts = date_parse($value);
        if ($parts['error_count'] !== 0 || $parts['year'] === false || isset($parts['zone_type'])) {
            return null;
        }

        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    /**
     * The calendar date stored text spells: the plain date it starts with, zone or no zone
     * ('1994-12-31 00:00:00 Pacific/Kiritimati' is 31 December, a day that zone skipped), else the
     * day of wallClockAsWritten() ('Sat 1994-12-31'); null for anything else.
     */
    private static function dayAsWritten(mixed $value): ?string
    {
        if (is_string($value) && preg_match('/^(\d{4}-\d{2}-\d{2})(?:$|[ T])/', $value, $m) === 1) {
            return $m[1];
        }

        return self::wallClockAsWritten($value)?->format('Y-m-d');
    }
}
