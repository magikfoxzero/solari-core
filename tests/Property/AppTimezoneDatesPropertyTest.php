<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Eris\Generator;
use Eris\Generators;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\AppTime;
use NewSolari\Core\Entity\Traits\StoresDatesInAppTimezone;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;
use Throwable;

/**
 * Date storage (StoresDatesInAppTimezone + AppTime) over generated instants, input forms
 * (offset strings from -12:00 to +14:00 incl. 45-minute zones, Z strings, Carbon / DateTime /
 * DateTimeImmutable in named zones, unix timestamps) and app timezones (UTC, America/Chicago,
 * Asia/Kathmandu, Pacific/Kiritimati, Europe/Berlin, plus America/Santiago whose DST starts at
 * midnight and Australia/Lord_Howe whose DST is 30 minutes). Instants and dates are drawn near
 * the zones' transitions as well as anywhere in 1900-2100. A minimal model on SQLite.
 */
class AppTimezoneDatesPropertyTest extends PropertyTestCase
{
    private const APP_ZONES = ['UTC', 'America/Chicago', 'Asia/Kathmandu', 'Pacific/Kiritimati',
        'Europe/Berlin', 'America/Santiago', 'Australia/Lord_Howe'];

    /** Zones an input value may carry (named, with DST and historical changes). */
    private const VALUE_ZONES = ['UTC', 'America/Chicago', 'Asia/Kathmandu', 'Pacific/Kiritimati',
        'Europe/Berlin', 'America/Santiago', 'Australia/Lord_Howe', 'Pacific/Chatham',
        'America/St_Johns', 'Pacific/Apia', 'Etc/GMT+12', 'Asia/Tokyo'];

    private const OFFSETS = ['-12:00', '-11:00', '-09:30', '-03:30', '-02:30', '-00:00', '+00:00',
        '+03:30', '+05:30', '+05:45', '+08:45', '+09:30', '+10:30', '+12:45', '+13:45', '+14:00'];

    private const FORMS = ['iso_offset', 'iso_z', 'iso_z_micro', 'carbon_zone', 'carbon_immutable_zone',
        'datetime_zone', 'immutable_zone', 'immutable_offset', 'unix_int', 'unix_string'];

    private const FIRST = -2208988800; // 1900-01-01

    private const LAST = 4102444800;   // 2100-01-01

    private string $originalZone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalZone = date_default_timezone_get();
        Schema::create('pbt_date_probe', function (Blueprint $table) {
            $table->id();
            $table->dateTime('happens_at')->nullable();
            $table->date('happens_on')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('pbt_date_probe');
        self::useAppZone($this->originalZone);
        parent::tearDown();
    }

    /**
     * A datetime attribute reads back as the instant written. Where the instant's wall clock in
     * the app timezone happens twice (the repeated hour of a DST fall-back), offset-less DATETIME
     * text cannot tell the two apart: there it reads back as one of the two instants. Production
     * runs every app in UTC, which has no such hour.
     */
    #[Test]
    public function a_datetime_reads_back_as_the_instant_written(): void
    {
        $this->property(400)->forAll(self::scenario())->then(function (array $s): void {
            self::useAppZone($s['app']);
            $value = self::form($s['instant'], $s['form'], $s['zone'], $s['offset']);
            $id = PbtDateProbe::create(['happens_at' => $value])->id;
            $read = PbtDateProbe::find($id)->happens_at->getTimestamp();
            $twin = self::wallClockTwin($s['instant'], $s['app']);
            $context = self::describe($s, $value).', stored '.self::show(DB::table('pbt_date_probe')->where('id', $id)->value('happens_at'));
            if ($twin === null) {
                $this->assertSame($s['instant'], $read, 'read back '.gmdate('c', $read).' for '.$context);
            } else {
                $this->assertContains($read, [$s['instant'], $twin], 'repeated wall clock; read back '.gmdate('c', $read).' for '.$context);
            }
        });
    }

    /** What a model stores is what AppTime::forStorage() gives query-builder writes. */
    #[Test]
    public function app_time_for_storage_agrees_with_the_model_cast(): void
    {
        $this->property(400)->forAll(self::scenario(), self::wallClockText())->then(function (array $s, string $text): void {
            self::useAppZone($s['app']);
            foreach ([self::form($s['instant'], $s['form'], $s['zone'], $s['offset']), $text] as $value) {
                try {
                    $id = PbtDateProbe::create(['happens_at' => $value])->id;
                    $stored = DB::table('pbt_date_probe')->where('id', $id)->value('happens_at');
                } catch (Throwable $e) {
                    $stored = 'throws '.get_class($e);
                }
                try {
                    $forStorage = AppTime::forStorage($value);
                } catch (Throwable $e) {
                    $forStorage = 'throws '.get_class($e);
                }
                $this->assertSame($stored, $forStorage, 'model vs AppTime for '.self::describe($s, $value));
            }
        });
    }

    /**
     * A date attribute reads back, and serializes, as the calendar date written: the date the
     * value names in its own zone or offset (in the app timezone for a unix timestamp).
     */
    #[Test]
    public function a_date_reads_back_and_serializes_as_the_calendar_date_written(): void
    {
        $this->property(400)->forAll(self::calendarScenario())->then(function (array $c): void {
            self::useAppZone($c['app']);
            [$value, $expected] = self::calendarForm($c);
            $id = PbtDateProbe::create(['happens_on' => $value])->id;
            $probe = PbtDateProbe::find($id);
            $context = 'app '.$c['app'].', value '.self::show(is_object($value) ? $value->format('Y-m-d H:i:s T P') : $value)
                .' ('.$c['form'].'), stored '.self::show(DB::table('pbt_date_probe')->where('id', $id)->value('happens_on'));
            $this->assertSame($expected, $probe->happens_on->format('Y-m-d'), 'read back for '.$context);
            $this->assertSame($expected, $probe->toArray()['happens_on'], 'serialized for '.$context);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $probe->toArray()['happens_on']);
        });
    }

    // ---------------------------------------------------------------- counterexamples found, fixed

    /**
     * Found by a_datetime_reads_back_as_the_instant_written (shrunk: a DateTime in Asia/Tokyo
     * during 1950's repeated JDT hour): Eloquent's asDateTime() re-parses a DateTime's wall
     * clock in its zone, which picks the first of two equal wall clocks. In any app timezone.
     */
    #[Test]
    public function regression_a_datetime_in_the_repeated_dst_hour_keeps_its_instant(): void
    {
        self::useAppZone('UTC');
        // 00:30Z = 02:30 CEST, the first 02:30 of the fall-back (PHP reads a bare 02:30 as the second, CET)
        $first = (new DateTimeImmutable('@1792888200'))->setTimezone(new DateTimeZone('Europe/Berlin'));
        $this->assertSame('2026-10-25 02:30:00 CEST', $first->format('Y-m-d H:i:s T'));

        foreach ([$first, DateTime::createFromImmutable($first)] as $value) {
            $id = PbtDateProbe::create(['happens_at' => $value])->id;

            $this->assertSame('2026-10-25 00:30:00', DB::table('pbt_date_probe')->where('id', $id)->value('happens_at'), get_class($value));
            $this->assertSame(1792888200, PbtDateProbe::find($id)->happens_at->getTimestamp(), get_class($value));
            $this->assertSame('2026-10-25 00:30:00', AppTime::forStorage($value), get_class($value));
        }
    }

    /**
     * Found by the same property after the fix above (shrunk: a Carbon in Europe/Berlin, app
     * Asia/Kathmandu): Illuminate\Support\Carbon::instance() of a Carbon\Carbon, which Eloquent's
     * asDateTime() and Date::instance() use, moves 1945-09-24 02:59:59 CEMT (23:59:59Z) to the
     * same wall clock in CEST, an hour later — that repeated hour is summer time both times.
     */
    #[Test]
    public function regression_a_carbon_in_a_repeated_summer_time_hour_keeps_its_instant(): void
    {
        self::useAppZone('Asia/Kathmandu');
        $t = -765936001;
        foreach ([Carbon::createFromTimestamp($t, 'Europe/Berlin'), CarbonImmutable::createFromTimestamp($t, 'Europe/Berlin'),
            \Illuminate\Support\Carbon::createFromTimestamp($t, 'Europe/Berlin')] as $value) {
            $this->assertSame('1945-09-24 02:59:59 CEMT', $value->format('Y-m-d H:i:s T'));
            $id = PbtDateProbe::create(['happens_at' => $value])->id;

            $this->assertSame('1945-09-24 05:29:59', DB::table('pbt_date_probe')->where('id', $id)->value('happens_at'), get_class($value));
            $this->assertSame($t, PbtDateProbe::find($id)->happens_at->getTimestamp(), get_class($value));
            $this->assertSame('1945-09-24 05:29:59', AppTime::forStorage($value), get_class($value));
        }
    }

    /** Found by app_time_for_storage_agrees_with_the_model_cast: AppTime threw where the cast rolled over. */
    #[Test]
    public function regression_app_time_parses_wall_clock_text_like_the_cast(): void
    {
        self::useAppZone('America/Santiago');
        $id = PbtDateProbe::create(['happens_at' => '1900-01-01 23:60:00'])->id;

        $this->assertSame('1900-01-02 00:00:00', DB::table('pbt_date_probe')->where('id', $id)->value('happens_at'));
        $this->assertSame('1900-01-02 00:00:00', AppTime::forStorage('1900-01-01 23:60:00'));
    }

    /**
     * Found by a_date_reads_back_and_serializes_as_the_calendar_date_written: Pacific/Kiritimati
     * skipped 31 December 1994 (UTC-10 to UTC+14), so that date, parsed in the app timezone,
     * became 1 January 1995 on the way in and on the way out.
     */
    #[Test]
    public function regression_a_date_the_app_timezone_skipped_keeps_its_day(): void
    {
        self::useAppZone('Pacific/Kiritimati');
        $id = PbtDateProbe::create(['happens_on' => '1994-12-31'])->id;
        $probe = PbtDateProbe::find($id);

        // the day stored: SQLite keeps the text written ('1994-12-31 00:00:00'), a MySQL DATE
        // column reads back as the date alone
        $this->assertSame('1994-12-31', substr((string) DB::table('pbt_date_probe')->where('id', $id)->value('happens_on'), 0, 10));
        $this->assertSame('1994-12-31', $probe->happens_on->format('Y-m-d'));
        $this->assertSame('1994-12-31', $probe->toArray()['happens_on']);
        // the days around it are unaffected and stay in the app timezone
        $this->assertSame('Pacific/Kiritimati', PbtDateProbe::create(['happens_on' => '1995-01-01'])->fresh()->happens_on->getTimezone()->getName());
    }

    // ---------------------------------------------------------------- generators

    /** @return Generator<array{app: string, instant: int, form: string, zone: string, offset: string}> */
    private static function scenario(): Generator
    {
        return Generators::map(
            static function (array $t): array {
                [$app, $form, $zone, $offset, $where, $anywhere, $pick, $delta] = $t;
                // near a transition of the app zone or of the value's zone, or anywhere
                $instant = match ($where) {
                    'app' => self::nearTransition($app, $pick, $delta) ?? $anywhere,
                    'zone' => self::nearTransition($zone, $pick, $delta) ?? $anywhere,
                    default => $anywhere,
                };

                return ['app' => $app, 'instant' => $instant, 'form' => $form, 'zone' => $zone, 'offset' => $offset];
            },
            Generators::tuple(
                Generators::elements(self::APP_ZONES),
                Generators::elements(self::FORMS),
                Generators::elements(self::VALUE_ZONES),
                Generators::elements(self::OFFSETS),
                Generators::elements(['app', 'zone', 'zone', 'anywhere']),
                Generators::choose(self::FIRST, self::LAST),
                Generators::choose(0, 100000),
                Generators::choose(-3 * 3600, 3 * 3600),
            ),
        );
    }

    /** Offset-less date-time text, including fields out of range (24:00, :60, 30 February). */
    private static function wallClockText(): Generator
    {
        return Generators::map(
            static fn (array $t): string => sprintf(['%04d-%02d-%02d %02d:%02d:%02d', '%04d-%02d-%02dT%02d:%02d:%02d', '%04d-%02d-%02d'][$t[6]],
                $t[0], $t[1], $t[2], $t[3], $t[4], $t[5]),
            Generators::tuple(
                Generators::choose(1900, 2100), Generators::choose(1, 12), Generators::choose(1, 31),
                Generators::elements([0, 1, 2, 3, 12, 23, 24]), Generators::elements([0, 15, 30, 45, 59, 60]),
                Generators::elements([0, 30, 59, 60]), Generators::choose(0, 2),
            ),
        );
    }

    /** @return Generator<array{app: string, form: string, zone: string, offset: string, day: int, seconds: int}> */
    private static function calendarScenario(): Generator
    {
        return Generators::map(
            static function (array $t): array {
                [$app, $form, $zone, $offset, $where, $day, $pick, $deltaDays, $seconds] = $t;
                $near = $where === 'anywhere' ? null : self::nearTransition($where === 'app' ? $app : $zone, $pick, 0);
                if ($near !== null) {
                    $day = intdiv($near, 86400) + $deltaDays;
                }

                return ['app' => $app, 'form' => $form, 'zone' => $zone, 'offset' => $offset, 'day' => $day, 'seconds' => $seconds];
            },
            Generators::tuple(
                Generators::elements(self::APP_ZONES),
                Generators::elements(['ymd', 'naive', 'iso_offset', 'carbon_zone', 'immutable_zone', 'datetime_zone', 'unix_int']),
                Generators::elements(self::VALUE_ZONES),
                Generators::elements(self::OFFSETS),
                Generators::elements(['app', 'zone', 'anywhere']),
                Generators::choose(intdiv(self::FIRST, 86400), intdiv(self::LAST, 86400)),
                Generators::choose(0, 100000),
                Generators::choose(-1, 1),
                Generators::choose(0, 86399),
            ),
        );
    }

    // ---------------------------------------------------------------- helpers

    private static function useAppZone(string $zone): void
    {
        config(['app.timezone' => $zone]);
        date_default_timezone_set($zone);
    }

    /** A transition of $zone in 1900-2100, chosen by $pick, moved by $delta seconds. */
    private static function nearTransition(string $zone, int $pick, int $delta): ?int
    {
        static $cache = [];
        $cache[$zone] ??= array_values(array_filter(
            (new DateTimeZone($zone))->getTransitions(self::FIRST, self::LAST),
            static fn (array $tr): bool => $tr['ts'] > self::FIRST,
        ));
        if ($cache[$zone] === []) {
            return null;
        }

        return $cache[$zone][$pick % count($cache[$zone])]['ts'] + $delta;
    }

    /** The instant $t in one input form. */
    private static function form(int $t, string $form, string $zone, string $offset): mixed
    {
        $utc = new DateTimeImmutable('@'.$t);

        return match ($form) {
            'iso_offset' => $utc->setTimezone(new DateTimeZone($offset))->format('Y-m-d\TH:i:sP'),
            'iso_z' => $utc->format('Y-m-d\TH:i:s\Z'),
            'iso_z_micro' => $utc->format('Y-m-d\TH:i:s.000000\Z'),
            'carbon_zone' => Carbon::createFromTimestamp($t, $zone),
            'carbon_immutable_zone' => CarbonImmutable::createFromTimestamp($t, $zone),
            'datetime_zone' => DateTime::createFromImmutable($utc->setTimezone(new DateTimeZone($zone))),
            'immutable_zone' => $utc->setTimezone(new DateTimeZone($zone)),
            'immutable_offset' => $utc->setTimezone(new DateTimeZone($offset)),
            'unix_int' => $t,
            'unix_string' => (string) $t,
        };
    }

    /**
     * The other instant whose wall clock in $zone is the same as $t's, or null when $t's wall
     * clock happens once. (Independent of the code under test: from the zone's offsets a day
     * either side.)
     */
    private static function wallClockTwin(int $t, string $zone): ?int
    {
        $tz = new DateTimeZone($zone);
        $offsetAt = static fn (int $at): int => $tz->getOffset(new DateTimeImmutable('@'.$at));
        $own = $offsetAt($t);
        foreach ([$t - 86400, $t + 86400] as $neighbour) {
            $other = $offsetAt($neighbour);
            if ($other === $own) {
                continue;
            }
            $twin = $t + $own - $other;
            if ($offsetAt($twin) === $other) {
                return $twin;
            }
        }

        return null;
    }

    /** @return array{0: mixed, 1: string} the value to write and the calendar date it names */
    private static function calendarForm(array $c): array
    {
        $date = gmdate('Y-m-d', $c['day'] * 86400);
        $time = gmdate('H:i:s', $c['seconds']);
        switch ($c['form']) {
            case 'ymd':
                return [$date, $date];
            case 'naive':
                return ["$date $time", $date];
            case 'iso_offset':
                return ["{$date}T{$time}{$c['offset']}", $date];
            case 'unix_int':
                $t = $c['day'] * 86400 + $c['seconds'];

                return [$t, (new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone($c['app']))->format('Y-m-d')];
            default:
                // a date-time object at that wall clock in its zone (moved forward by PHP when
                // the zone skipped it): it names the date it shows
                $zone = new DateTimeZone($c['zone']);
                $value = match ($c['form']) {
                    'carbon_zone' => Carbon::parse("$date $time", $zone),
                    'immutable_zone' => new DateTimeImmutable("$date $time", $zone),
                    'datetime_zone' => new DateTime("$date $time", $zone),
                };

                return [$value, $value->format('Y-m-d')];
        }
    }

    private static function describe(array $s, mixed $value): string
    {
        $shown = is_object($value) ? get_class($value).'('.$value->format('Y-m-d H:i:s T P').')' : self::show($value);

        return sprintf('app %s, instant %d (%s), %s %s', $s['app'], $s['instant'], gmdate('Y-m-d\TH:i:s\Z', $s['instant']), $s['form'], $shown);
    }
}

class PbtDateProbe extends Model
{
    use StoresDatesInAppTimezone;

    public $timestamps = false;

    protected $table = 'pbt_date_probe';

    protected $fillable = ['happens_at', 'happens_on'];

    protected $casts = [
        'happens_at' => 'datetime',
        'happens_on' => 'date',
    ];
}
