<?php

namespace NewSolari\Core\Validation;

use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Illuminate\Validation\Validator;

/**
 * Laravel's validator, with a `date` rule that also refuses a date MySQL cannot store.
 *
 * MySQL's DATE and DATETIME end at 9999-12-31. A `date`-validated value past it passed
 * validation and failed at the INSERT (ERROR 1292), a 500 instead of a 422: JavaScript's
 * toISOString() writes year 10000 as '+010000-01-01T00:00:00.000Z', which PHP parses as year
 * 10000. Worse, PHP reads a five-digit year without a sign ('10000-01-01', '99999-12-31') as
 * some other date entirely (2000-01-01 10:00, 2009-12-31), which the date casts then stored
 * silently. So `date` refuses a year of five or more digits, written or parsed. SQLite stored
 * either as text, which hid both. The SPA caps its date inputs at 9999-12-30.
 *
 * Installed for every app by CoreServiceProvider (Validator::resolver): FormRequests, plugin
 * and model rules and inline $request->validate() all use it. date_format:Y-m-d and friends
 * already refuse five-digit years.
 *
 * The year written is not the only one: PHP carries '9999-12-31 24:00', '9999-12-31T23:59:60',
 * '9999-12-31 +1 day' / 'tomorrow' and the ISO week date '9999-W52-7' into 10000, '@253402300800'
 * is 10000-01-01 (date_parse() says 1970), and '9999-12-31T23:00:00-05:00' is 10000-01-01 in UTC,
 * which a datetime cast stores (StoresDatesInAppTimezone, AppTime). All of those passed and were
 * a 500 at the INSERT (StorableDatePropertyTest, 2026-11-30). So the date is also read as PHP
 * reads it, and both its wall clock (what a 'date' cast keeps) and its instant in the app
 * timezone (what a 'datetime' cast stores) must be in year 9999 or earlier. A five-digit year
 * before a '/' is refused as one before a '-' ('99999/12/31' was stored as 2031-09-12).
 *
 * A number is no date (REVIEW8-SRC-B, 2026-12-12). Laravel's rule reads one as a Ymd date
 * (strtotime() and date_parse() make 20261210 and '20261210' 10 December 2026), but every reader
 * of a date in the apps takes a number as a unix time: the date casts (HasAttributes::asDateTime(),
 * which StoresDatesInAppTimezone::calendarDateAsWritten() and fromDateTime() call) and
 * AppTime::instant(). So {"due_date": 20261210} passed and was stored as 1970-08-23 (tasks'
 * due dates, invoices' issue, due and payment dates, people's birth and death dates). `date` now
 * refuses what is_numeric() takes, the casts' own test: an int, a float, digits with blanks
 * around them. A sign or a fraction ('+20261210', '-20261210', '20261210.5') the rule refused
 * already. '@1733788800' is not a number: the rule and the casts both read it as that unix time,
 * so it passes, its year bounded as any other's. Digits with a time ('20261210T1000') are no number
 * either, and the casts parse them as the rule does. Nothing sends a number on purpose: the SPA
 * sends its date inputs' text, toDateInput(), localDateString() or ISO 8601, the functional tests
 * Y-m-d or 'Y-m-d H:i:s', no module reads a `date` field as a number. Events and event-planning
 * refused numbers per request already (date_format:Y-m-d); bottles read them as Ymd dates
 * (BottleContentController::validatedDate()), which this rule now refuses first
 * (DateSentAsANumberIsRefusedTest; invoices' InvoiceDatesSentAsNumbersAreRefusedTest).
 */
class StorableDateValidator extends Validator
{
    /** The last year MySQL's DATE and DATETIME hold. */
    public const MAX_YEAR = 9999;

    /**
     * @param  string  $attribute
     * @param  mixed  $value
     */
    public function validateDate($attribute, $value): bool
    {
        // a number is a unix time to the casts and a Ymd date to Laravel's rule: no date (see above)
        return ! is_numeric($value) && parent::validateDate($attribute, $value) && self::yearIsStorable($value);
    }

    /**
     * after:, before:, after_or_equal:, before_or_equal: and date_equals: with another field whose
     * value is not a date's type (an array or an object, ?start_date[]=x or {"start_date": {}}):
     * the comparison fails, so the rule answers 422. Laravel handed that value to Carbon::parse()
     * (DateTime::createFromFormat() under date_format), a TypeError: every such rule answered 500
     * (CRUD's R2, 2026-11-30: budgets, bottles, events, event-planning, investigations, invoices,
     * login-banners, tasks' recurrence_end_date). One fix here, for every app's validators.
     *
     * Only when the parameter names a field: a literal date ('today', '2026-01-01') is compared
     * as before. A field that is absent or null is left to Laravel, as before.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @param  array<int, int|string>  $parameters
     * @param  string  $operator
     * @return bool
     */
    protected function compareDates($attribute, $value, $parameters, $operator)
    {
        $other = $parameters[0] ?? null;
        if (is_string($other) && $this->getDateTimestamp($other) === null) {
            $otherValue = $this->getValue($other);
            if ($otherValue !== null && ! is_string($otherValue) && ! is_int($otherValue) && ! is_float($otherValue)
                && ! $otherValue instanceof DateTimeInterface) {
                return false;
            }
        }

        return parent::compareDates($attribute, $value, $parameters, $operator);
    }

    /**
     * The text the size rules compare for a value: a float is read as the shortest decimal that
     * is that float - the number the client wrote - not PHP's 14-digit print of it (C-108,
     * 2026-12-06; NumericSizeExactPropertyTest, NumericMaxAtTheLimitTest).
     *
     * Laravel's trim() is `(string) $value` for anything but a string, and a float prints with
     * 14 significant digits: a JSON number of 15 digits read as a rounded one. A DECIMAL(15,2)
     * column's largest value, 9999999999999.99, read as 1.0E+13 and was refused by
     * max:9999999999999.99 (so was ...99.98); gt:, gte:, lt:, lte: (a literal or another field),
     * min:, between:, size: and multiple_of: compared the rounded number too (2929075102308.50
     * was not gt: 2929075102308.48). Every size rule reads its value through this method
     * (getSize() and the comparisons with another field), so one override covers them, in every
     * app (CoreServiceProvider's Validator::resolver). Strings, integers and the rest are read as
     * before; a float that is not finite too.
     *
     * @param  mixed  $value
     * @return string
     */
    protected function trim($value)
    {
        return is_float($value) && is_finite($value) ? self::shortestDecimal($value) : parent::trim($value);
    }

    /**
     * The shortest decimal text (at most 17 significant digits) that reads back as $value: '.'
     * always (%H, not the locale's). Of the decimal's two notations, the shorter, plain on a tie:
     * 10.0 is '10' (%.1H wrote '1.0E+1' until 2026-12-12, MUT8-OTHER100) and 1e5 '100000', while a
     * million stays '1.0E+6' and 5e-300 '5.0E-300' (ShortestDecimalTest).
     */
    public static function shortestDecimal(float $value): string
    {
        for ($digits = 1; $digits < 17; $digits++) {
            $text = sprintf("%.{$digits}H", $value);
            if ((float) $text === $value) {
                return self::plainUnlessLonger($text);
            }
        }

        return self::plainUnlessLonger(sprintf('%.17H', $value));
    }

    /** %H text in plain notation ('1.0E+1' is '10') unless that is longer ('1.0E+6'): the same decimal either way. */
    private static function plainUnlessLonger(string $text): string
    {
        if (! str_contains($text, 'E')) {
            return $text; // plain already ('-0', 'INF' and 'NAN' too)
        }
        $plain = (string) BigDecimal::of($text);

        return strlen($plain) <= strlen($text) ? $plain : $text;
    }

    /** Whether $value (already a valid date) names a year MySQL's DATE/DATETIME can store. */
    public static function yearIsStorable(mixed $value): bool
    {
        if ($value instanceof DateTimeInterface) {
            return self::storable($value);
        }
        // parent::validateDate() accepts only a DateTimeInterface, a string or a number: for any
        // other value the date rule has failed already and the year is not the question
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return true;
        }

        $text = trim((string) $value);
        // a written year of five or more digits, signed or not ('+010000-01-01T...', '10000-01-01',
        // '99999/12/31', which PHP reads as 2031-09-12)
        if (preg_match('/^[+-]?\d{5,}[-\/]/', $text) === 1) {
            return false;
        }

        // The date as PHP reads it, in the app timezone when the text names none (as AppTime does):
        // it holds every year date_parse() reports, and what 24:00, a leap second, a relative part
        // or an offset make of it. A number is a unix time to the casts (HasAttributes::asDateTime);
        // validateDate() refuses numbers before this, and those Laravel's rule takes are Ymd dates,
        // at most 99991231: read as a unix time, 1973 at the latest.
        try {
            $date = new DateTimeImmutable($text);
        } catch (Exception) {
            return true; // nothing PHP can read is stored from it
        }

        return self::storable($date);
    }

    /** Both its wall clock (in its own zone) and its instant in the app timezone are in a storable year. */
    private static function storable(DateTimeInterface $date): bool
    {
        $inAppZone = DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone(date_default_timezone_get()));

        return (int) $date->format('Y') <= self::MAX_YEAR && (int) $inAppZone->format('Y') <= self::MAX_YEAR;
    }
}
