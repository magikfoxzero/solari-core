<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Eris\Generator;
use Eris\Generators;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as LaravelValidator;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Core\Validation\StorableDateValidator;
use PHPUnit\Framework\Attributes\Test;

/**
 * StorableDateValidator's `date` rule over generated dates in the formats Laravel's date rule
 * parses (Y-m-d with and without a time, ISO 8601 with T, seconds, milliseconds, Z or an offset,
 * JavaScript's toISOString() with its six-digit years, Y/m/d, m/d/Y, d.m.Y, "j F Y",
 * "F j, Y", RFC 2822, Ymd, ISO week dates, '@<unix time>', relative parts such as '+1 day' or
 * 'tomorrow', date objects in any zone, and numbers), around the end of year 9999 and elsewhere,
 * with times 24:00 and 23:59:60 (which PHP carries into the next day / minute):
 *
 *   it refuses exactly what Laravel's own date rule refuses, plus every number (is_numeric():
 *   Ymd digits included; a unix time to the casts, a Ymd date to Laravel's rule - REVIEW8-SRC-B,
 *   2026-12-12), plus the dates whose year is 10000 or later in some reading a model cast gives
 *   them: the year written, the wall clock in the value's own zone (a 'date' cast keeps it) and
 *   the instant in the app timezone (a 'datetime' cast and AppTime store that).
 *
 * The oracle builds the date from the generated parts with DateTimeImmutable arithmetic (setDate,
 * setTime, modify), not by parsing the text, and is checked against PHP's parser away from the
 * boundary (so it reads every format the way PHP does).
 *
 * Found 2026-11-30: '9999-12-31 24:00', '9999-12-31T23:59:60', '9999-12-31 +1 day',
 * '9999-12-31 tomorrow', '9999-12-31T23:00:00-05:00', 'Fri, 31 Dec 9999 23:00:00 -0500',
 * '@253402300800' and '9999-W52-7' passed the rule (date_parse() said 9999, or 1970 for '@') and
 * were stored as 10000-01-01..07: MySQL refuses those (ERROR 1292), a 500. A date object at
 * 23:00 in Chicago on 9999-12-31 is 10000-01-01 in UTC: refused too. '99999/12/31' passed (only
 * a five-digit year before a '-' was caught) and was stored as PHP reads it, 2031-09-12.
 */
class StorableDatePropertyTest extends PropertyTestCase
{
    /** Weighted to the end of 9999 (a value is a year-10000 case only there). */
    private const YEARS = [1, 999, 1000, 1970, 2026, 9998, 9999, 9999, 9999, 9999, 9999, 9999, 10000, 10001, 99999];

    private const DAYS = [[12, 31], [12, 31], [12, 31], [12, 30], [1, 1], [6, 15], [2, 29], [3, 1]];

    private const TIMES = [[0, 0, 0], [11, 59, 59], [12, 0, 0], [23, 0, 0], [23, 59, 59], [24, 0, 0], [23, 59, 60], [13, 30, 0]];

    /** Offsets in minutes east of UTC; null: none written (the app timezone). */
    private const OFFSETS = [null, null, 0, -300, -720, 840, 330, -660, 60, -300];

    private const RELATIVE = ['', '', '', '', ' +1 day', ' +12 hours', ' -1 day', ' +1 usec', ' tomorrow', ' next day', ' +1 week'];

    /** Format => [has a time, can carry an offset, can carry a relative part]. */
    private const FORMATS = [
        'Y-m-d' => [false, false, true],
        'Y-m-d H:i:s' => [true, false, true],
        'Y-m-d\TH:i' => [true, false, false],
        'Y-m-d\TH:i:s' => [true, true, false],
        'Y-m-d\TH:i:s.v' => [true, true, false],
        'js' => [true, false, false],      // toISOString(): UTC, ±YYYYYY past 9999
        'Y/m/d' => [false, false, true],
        'm/d/Y' => [false, false, true],
        'd.m.Y' => [false, false, false],
        'j F Y' => [false, false, true],
        'F j, Y' => [false, false, true],
        'rfc2822' => [true, true, false],  // D, d M Y H:i:s O
        'Ymd' => [false, false, false],
        'iso-week' => [false, false, false], // o-\WW-N
        '@' => [true, true, false],
        'object' => [true, true, false],
    ];

    private const STORE_ZONE = 'UTC';

    /** [value, written year or null, the oracle's date] for generated parts. */
    private static function build(int $year, array $md, array $time, ?int $offset, string $relative, string $format): array
    {
        [$hasTime, $hasOffset, $hasRelative] = self::FORMATS[$format];
        [$month, $day] = $md;
        $day = min($day, (int) (new DateTimeImmutable('@0'))->setDate($year, $month, 1)->format('t'));
        [$h, $i, $s] = $hasTime ? $time : [0, 0, 0];
        if ($format === 'Y-m-d\TH:i') {
            $s = 0; // no seconds written
        }
        $micro = $format === 'Y-m-d\TH:i:s.v' ? 250000 : 0;
        $offset = $hasOffset ? $offset : null;
        if ($format === 'js') {
            $offset = 0;
        }
        $relative = $hasRelative ? $relative : '';
        $zone = $offset === null ? new DateTimeZone(self::STORE_ZONE) : new DateTimeZone(sprintf('%s%02d:%02d', $offset < 0 ? '-' : '+', intdiv(abs($offset), 60), abs($offset) % 60));

        // the oracle: the parts set on a date, not the text parsed
        $date = (new DateTimeImmutable('@0'))->setTimezone($zone)->setDate($year, $month, $day)->setTime($h, $i, $s, $micro);
        $wallText = sprintf('%04d-%02d-%02d', $year, $month, $day);
        if (trim($relative) === 'tomorrow') {
            // PHP: midnight after the written day; the written time (24:00 too) is dropped
            $date = $date->setTime(0, 0)->setDate($year, $month, $day)->modify('+1 day');
        } elseif ($relative !== '') {
            $date = $date->modify(trim($relative));
        }
        $tz = $offset === null ? '' : ($offset === 0 && $format !== 'Y-m-d\TH:i:s' ? 'Z' : $zone->getName());
        $clock = sprintf('%02d:%02d:%02d', $h, $i, $s);

        $value = match ($format) {
            'Y-m-d' => $wallText,
            'Y-m-d H:i:s' => "$wallText $clock",
            'Y-m-d\TH:i' => sprintf('%sT%02d:%02d', $wallText, $h, $i),
            'Y-m-d\TH:i:s' => "{$wallText}T{$clock}{$tz}",
            'Y-m-d\TH:i:s.v' => "{$wallText}T{$clock}.250{$tz}",
            'js' => ($year > 9999 ? sprintf('+%06d', $year) : sprintf('%04d', $year)).sprintf('-%02d-%02dT%s.000Z', $month, $day, $clock),
            'Y/m/d' => sprintf('%04d/%02d/%02d', $year, $month, $day),
            'm/d/Y' => sprintf('%02d/%02d/%04d', $month, $day, $year),
            'd.m.Y' => sprintf('%02d.%02d.%04d', $day, $month, $year),
            'j F Y' => $day.' '.self::monthName($month).' '.$year,
            'F j, Y' => self::monthName($month).' '.$day.', '.$year,
            // the weekday of the day it lands on: PHP applies a day name after carrying 24:00 / :60
            'rfc2822' => $date->format('D').sprintf(', %02d %s %04d %s %s', $day, substr(self::monthName($month), 0, 3), $year, $clock,
                str_replace(':', '', $offset === null ? '+00:00' : $zone->getName())),
            'Ymd' => sprintf('%04d%02d%02d', $year, $month, $day),
            'iso-week' => (new DateTimeImmutable('@0'))->setDate($year, $month, $day)->format('o-\WW-N'),
            '@' => '@'.$date->getTimestamp(),
            'object' => Carbon::instance($date),
        };
        if (($format === 'rfc2822' && $offset === null) || $format === '@') {
            // '@<unix time>' names an instant in UTC: its wall clock is UTC's, whatever zone made it
            $date = $date->setTimezone(new DateTimeZone('+00:00'));
        }
        $value = is_string($value) ? $value.$relative : $value;
        $written = match ($format) {
            '@', 'object' => null,
            'iso-week' => (int) (new DateTimeImmutable('@0'))->setDate($year, $month, $day)->format('o'), // the ISO year is the one written
            default => $year,
        };

        return [$value, $written, $date];
    }

    private static function monthName(int $m): string
    {
        return ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'][$m - 1];
    }

    /** The years of the readings: written, the wall clock in its zone, the instant in the store's zone. */
    private static function years(?int $written, DateTimeInterface $date): array
    {
        $years = [(int) $date->format('Y'), (int) DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone(self::STORE_ZONE))->format('Y')];
        if ($written !== null) {
            $years[] = $written;
        }

        return $years;
    }

    /** Laravel's own date rule (the validator StorableDateValidator extends). */
    private function laravelAccepts(mixed $value): bool
    {
        return (new LaravelValidator($this->app['translator'], ['d' => $value], ['d' => 'date']))->passes();
    }

    private static function generated(): Generator
    {
        return Generators::tuple(
            Generators::elements(self::YEARS),
            Generators::elements(self::DAYS),
            Generators::elements(self::TIMES),
            Generators::elements(self::OFFSETS),
            Generators::elements(self::RELATIVE),
            Generators::elements(array_keys(self::FORMATS)),
        );
    }

    #[Test]
    public function the_date_rule_refuses_exactly_the_years_past_9999(): void
    {
        $this->assertSame(self::STORE_ZONE, date_default_timezone_get(), 'the app timezone the casts store in');
        $this->property(2500)->forAll(self::generated())
            ->then(function (array $parts): void {
                [$value, $written, $date] = self::build(...$parts);
                $label = self::show($value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s P').' (object)' : $value).' ('.$parts[5].')';
                $laravel = $this->laravelAccepts($value);
                $ours = Validator::make(['d' => $value], ['d' => 'date'])->passes();
                if (! $laravel || is_numeric($value)) {
                    $this->assertFalse($ours, "$label: ".($laravel ? 'a number' : 'Laravel refuses it').', ours accepted');

                    return;
                }
                $years = self::years($written, $date);
                $this->assertSame(max($years) <= StorableDateValidator::MAX_YEAR, $ours,
                    "$label: readings ".implode('/', $years).($ours ? ' accepted' : ' refused'));
            });
    }

    /** Away from the boundary the oracle and PHP's parser read every format alike. */
    #[Test]
    public function the_oracle_reads_each_format_as_php_does(): void
    {
        $this->property(300)->forAll(Generators::tuple(
            Generators::elements([1970, 2026, 5000, 9998]),
            Generators::elements(self::DAYS),
            Generators::elements(self::TIMES),
            Generators::elements(self::OFFSETS),
            Generators::elements(self::RELATIVE),
            Generators::elements(array_keys(self::FORMATS)),
        ))->then(function (array $parts): void {
            [$value, , $date] = self::build(...$parts);
            if ($value instanceof DateTimeInterface) {
                $this->assertSame($date->getTimestamp(), $value->getTimestamp());

                return;
            }
            $parsed = Carbon::parse($value);
            $this->assertSame($date->format('Y-m-d H:i:s.u'), $parsed->copy()->setTimezone($date->getTimezone())->format('Y-m-d H:i:s.u'), self::show($value).' wall clock');
            $this->assertSame($date->getTimestamp(), $parsed->getTimestamp(), self::show($value).' instant');
        });
    }

    /**
     * A number is refused, as an int, a float or digits (REVIEW8-SRC-B, 2026-12-12): Laravel's rule
     * reads the Ymd ones as dates (20261201 is 1 December 2026), the casts read every number as a
     * unix time (1970-08-23), so what passed was stored as another date. It was judged here by the
     * later of the two readings' years, which let 20261201 through.
     */
    #[Test]
    public function numbers_are_refused(): void
    {
        $laravelTook = 0;
        $this->property(100)->forAll(Generators::tuple(
            Generators::elements([20261201, 99991231, 100000101, 19700101, 253402300799, 253402300800, 1, 0, -1, 2026, 20261201.0, 1.5]),
            Generators::elements(['int|float', 'digits', 'blank-padded digits']),
        ))->then(function (array $case) use (&$laravelTook): void {
            [$number, $form] = $case;
            $value = match ($form) {
                'int|float' => $number,
                'digits' => (string) $number,
                default => ' '.$number.' ',
            };
            $laravelTook += $this->laravelAccepts($value) ? 1 : 0;
            $this->assertTrue(Validator::make(['d' => $value], ['d' => 'date'])->fails(), self::show($value));
        });
        $this->assertGreaterThan(0, $laravelTook, "no generated number was one Laravel's rule takes");
    }

    // ------------------------------------------------------------------ regressions (found 2026-11-30)

    /** @return array<string, array{mixed}> */
    public static function carriedPast9999(): array
    {
        return [
            '24:00' => ['9999-12-31 24:00'],
            'a leap second' => ['9999-12-31T23:59:60'],
            '+1 day' => ['9999-12-31 +1 day'],
            'tomorrow' => ['9999-12-31 tomorrow'],
            'west of UTC' => ['9999-12-31T23:00:00-05:00'],
            'RFC 2822 west of UTC' => ['Fri, 31 Dec 9999 23:00:00 -0500'],
            'a unix time' => ['@253402300800'],
            'an ISO week date' => ['9999-W52-7'],
            'an object in Chicago' => [new DateTimeImmutable('9999-12-31 23:00:00', new DateTimeZone('America/Chicago'))],
            'a five-digit year with slashes (PHP reads 2031-09-12)' => ['99999/12/31'],
        ];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('carriedPast9999')]
    public function a_date_carried_past_9999_is_refused(mixed $value): void
    {
        $this->assertTrue($this->laravelAccepts($value), 'Laravel takes it as a date');
        $this->assertTrue(Validator::make(['d' => $value], ['d' => 'date'])->fails());
    }

    #[Test]
    public function the_last_storable_instants_still_pass(): void
    {
        foreach (['9999-12-31T23:59:59Z', '9999-12-31 23:59:59', '9999-12-31T23:59:59+14:00', '9999-12-30 24:00', '@253402300799', '9999-W52-5',
            '10000-01-01T09:00:00+14:00'] as $value) {
            $expect = $value !== '10000-01-01T09:00:00+14:00'; // a five-digit year written is refused whatever its instant
            $this->assertSame($expect, Validator::make(['d' => $value], ['d' => 'date'])->passes(), $value);
        }
    }
}
