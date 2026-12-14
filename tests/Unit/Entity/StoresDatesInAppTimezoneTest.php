<?php

namespace NewSolari\Core\Tests\Unit\Entity;

use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\AppTime;
use NewSolari\Core\Entity\Traits\StoresDatesInAppTimezone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Models that extend Eloquent's Model directly (not BaseEntity) get the same storage through
 * the StoresDatesInAppTimezone trait, and AppTime gives query-builder writes and where()
 * bindings, which bypass casts, the same conversion. No date (null, '') is null; a mutator, of
 * either kind, gets a calendar date as it was given; a calendar date is the day its text spells, in
 * any app timezone, for text that does not start with a plain date ('Sat 1994-12-31') and for a plain
 * date with a time of that day ('1994-12-31 12:00 pm'); text relative to now ('tomorrow') is read in
 * the app timezone, and a number is a timestamp, as before. A plain date followed by text that moves
 * the day ('2026-12-01 24:00', '2026-12-01 +1 day') is written as the moved day but its stored text
 * is read as the day it starts with: not pinned here (BACKLOG, review T6c1, 2026-12-13).
 */
class StoresDatesInAppTimezoneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tz_probe_plain', function (Blueprint $table) {
            $table->id();
            $table->dateTime('happens_at')->nullable();
            $table->date('happens_on')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('tz_probe_plain');

        parent::tearDown();
    }

    public static function instants(): array
    {
        return [
            'offset string' => ['2026-12-01T15:00:00-06:00', '2026-12-01 21:00:00'],
            'Z string' => ['2026-12-01T21:00:00.000Z', '2026-12-01 21:00:00'],
            'naive string means app time' => ['2026-12-01 15:00:00', '2026-12-01 15:00:00'],
            'Carbon in another timezone' => [Carbon::parse('2026-12-01 15:00:00', 'America/Chicago'), '2026-12-01 21:00:00'],
            'DateTimeImmutable in another timezone' => [new DateTimeImmutable('2026-12-01 15:00:00', new DateTimeZone('America/Chicago')), '2026-12-01 21:00:00'],
        ];
    }

    #[Test]
    #[DataProvider('instants')]
    public function a_plain_model_stores_the_instant(mixed $value, string $stored): void
    {
        TzProbePlainModel::create(['happens_at' => $value]);

        $this->assertSame($stored, DB::table('tz_probe_plain')->value('happens_at'));
    }

    #[Test]
    public function a_plain_model_keeps_calendar_dates(): void
    {
        $probe = TzProbePlainModel::create(['happens_on' => Carbon::parse('2026-12-01 23:30:00', 'America/Chicago')]);

        $this->assertSame('2026-12-01', $probe->fresh()->happens_on->format('Y-m-d'));
    }

    /** @return array<string, array{string, string}> */
    public static function skippedDayChanges(): array
    {
        return [
            'to the skipped day' => ['1995-01-01', '1994-12-31'],
            'from the skipped day' => ['1994-12-31', '1995-01-01'],
        ];
    }

    /**
     * A change of a calendar date to or from a day the app timezone skipped is a change, and is
     * saved. Pacific/Kiritimati went from 30 December 1994 to 1 January 1995: Eloquent's change
     * check (originalIsEquivalent()) read both texts through fromDateTime() in the app timezone,
     * where '1994-12-31' is 1 January 1995, so the update looked like none and was dropped - an
     * event's end date moved to 1994-12-31 answered 200 and kept 1995-01-01 (events' deep run,
     * x10000, PBT_SEED 20261129, run 4735, 2026-12-07).
     */
    #[Test]
    #[DataProvider('skippedDayChanges')]
    public function a_change_to_or_from_a_day_the_app_timezone_skipped_is_saved(string $from, string $to): void
    {
        $this->inAppTimezone('Pacific/Kiritimati', function () use ($from, $to): void {
            $probe = TzProbePlainModel::create(['happens_on' => $from]);
            $probe->happens_on = $to;
            $this->assertTrue($probe->isDirty('happens_on'), "{$from} -> {$to} is a change");
            $probe->save();
            $this->assertSame($to, substr((string) DB::table('tz_probe_plain')->value('happens_on'), 0, 10));
            $this->assertSame($to, $probe->fresh()->happens_on->format('Y-m-d'));
        });
    }

    #[Test]
    public function the_same_calendar_date_is_not_a_change(): void
    {
        $this->inAppTimezone('Pacific/Kiritimati', function (): void {
            $probe = TzProbePlainModel::create(['happens_on' => '1994-12-31'])->fresh();
            $probe->happens_on = '1994-12-31';
            $this->assertFalse($probe->isDirty('happens_on'));
            $probe->happens_on = '1994-12-31 00:00:00';
            $this->assertFalse($probe->isDirty('happens_on'));
        });
    }

    private function inAppTimezone(string $zone, \Closure $check): void
    {
        config(['app.timezone' => $zone]);
        date_default_timezone_set($zone);
        try {
            $check();
        } finally {
            config(['app.timezone' => 'UTC']);
            date_default_timezone_set('UTC');
        }
    }

    #[Test]
    public function a_plain_model_serializes_calendar_dates_as_plain_dates(): void
    {
        $probe = TzProbePlainModel::create([
            'happens_on' => '2026-12-01',
            'happens_at' => '2026-12-01T15:00:00-06:00',
        ])->fresh();

        $this->assertSame('2026-12-01', $probe->toArray()['happens_on']);
        $this->assertSame('2026-12-01T21:00:00.000000Z', $probe->toArray()['happens_at']);
    }

    #[Test]
    public function a_plain_model_stores_null(): void
    {
        $probe = TzProbePlainModel::create(['happens_at' => null]);

        $this->assertNull($probe->fresh()->happens_at);
    }

    /** @return array<string, array{0: ?string}> */
    public static function noDates(): array
    {
        return ['null' => [null], "''" => ['']];
    }

    /**
     * No date - null, or '' from a writer outside a request (it was stored as it is, and MySQL
     * refuses it) - is null in the row, in the model and in the conversion itself.
     */
    #[Test]
    #[DataProvider('noDates')]
    public function no_date_is_stored_as_null(?string $value): void
    {
        $probe = TzProbePlainModel::create(['happens_at' => $value, 'happens_on' => $value]);

        $this->assertSame([null, null], array_values((array) DB::table('tz_probe_plain')->select('happens_at', 'happens_on')->first()));
        $this->assertNull($probe->happens_at);
        $this->assertNull($probe->happens_on);
        $this->assertNull($probe->fromDateTime($value));
    }

    #[Test]
    public function a_missing_date_set_to_none_again_is_no_change(): void
    {
        $probe = TzProbePlainModel::create(['happens_on' => null])->fresh();
        $probe->happens_on = null;

        $this->assertFalse($probe->isDirty('happens_on'));
    }

    /** @return array<string, array{0: class-string<Model>, 1: string}> */
    public static function mutatedDates(): array
    {
        $cases = [];
        foreach (['a set mutator' => TzProbeSetMutatorModel::class, 'an Attribute mutator' => TzProbeAttributeMutatorModel::class] as $kind => $class) {
            foreach (['an offset' => '2026-12-01T00:00:00+09:00', "''" => ''] as $what => $value) {
                $cases["{$kind}, {$what}"] = [$class, $value];
            }
        }

        return $cases;
    }

    /** A calendar date with a mutator of either kind reaches it as it was given: no conversion of the trait's. */
    #[Test]
    #[DataProvider('mutatedDates')]
    public function a_mutated_calendar_date_reaches_its_mutator_as_given(string $class, string $value): void
    {
        $probe = new $class;
        $probe->setAttribute('happens_on', $value);

        $this->assertSame([$value], $probe->given);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> the stored text, the date it spells, the text after it is set to that date */
    public static function datesStoredInAnotherForm(): array
    {
        return [
            'Z: the same instant in the app timezone, nothing written' => ['2026-12-01T00:00:00Z', '2026-12-01', '2026-12-01T00:00:00Z'],
            'an offset: another instant, written as the app writes dates' => ['2026-12-01T00:00:00+09:00', '2026-12-01', '2026-12-01 00:00:00'],
            'an offset before the date: another instant, written as the app writes dates' => ['+09:00 2026-12-01', '2026-12-01', '2026-12-01 00:00:00'],
            'a zone that skipped the date it spells: still that date' => ['1994-12-31 00:00:00 Pacific/Kiritimati', '1994-12-31', '1994-12-31 00:00:00'],
        ];
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> app zone, the plain spelling, another spelling of that wall clock */
    public static function spellings(): array
    {
        $days = [
            'UTC (the control)' => ['UTC', '2026-12-01', 'Tue', '12:00', 'pm'],
            'Kiritimati, the day it skipped' => ['Pacific/Kiritimati', '1994-12-31', 'Sat', '12:00', 'pm'],
            'Apia, the day it skipped' => ['Pacific/Apia', '2011-12-30', 'Fri', '12:00', 'pm'],
            'Chicago, in the spring gap' => ['America/Chicago', '2026-03-08', 'Sun', '02:30', 'am'],
        ];
        $cases = [];
        foreach ($days as $name => [$zone, $day, $weekday, $time, $half]) {
            $cases["{$name}: its weekday before"] = [$zone, $day, "{$weekday} {$day}"];
            $cases["{$name}: am or pm after"] = [$zone, "{$day} {$time}", "{$day} {$time} {$half}"];
        }
        // a weekday that is not the date's: whatever day PHP's parser makes of it, written and stored-text reads agree
        $otherWeekday = 'Mon 2026-12-01';
        $cases['UTC (the control): another weekday before'] = ['UTC', (new DateTimeImmutable($otherWeekday, new DateTimeZone('UTC')))->format('Y-m-d'), $otherWeekday];

        return $cases;
    }

    /**
     * A calendar date is the same however its wall clock is spelled, in any app timezone, when the
     * spelling does not start with a plain date ('Sat 1994-12-31') or is a plain date with a time of that
     * day ('1994-12-31 12:00 pm'): written through the model (an API field under the `date` rule takes
     * both: StorableDateValidator::validateDate()) it is stored as its plain spelling is, and read as the
     * day written; stored so by another writer (SQLite keeps the text), it is read as that day too. A
     * plain date followed by text that moves the day ('2026-12-01 24:00', '2026-12-01 +1 day') is not
     * covered: written as the moved day, its stored text is read as the day it starts with (BACKLOG).
     */
    #[Test]
    #[DataProvider('spellings')]
    public function a_calendar_date_is_the_same_however_its_wall_clock_is_spelled(string $zone, string $plain, string $spelled): void
    {
        $this->inAppTimezone($zone, function () use ($plain, $spelled): void {
            $day = substr($plain, 0, 10);
            $asPlain = TzProbePlainModel::create(['happens_on' => $plain]);
            $asSpelled = TzProbePlainModel::create(['happens_on' => $spelled]);

            $stored = DB::table('tz_probe_plain')->orderBy('id')->pluck('happens_on')->all();
            $this->assertSame($stored[0], $stored[1], "{$spelled}: stored as {$plain} is");
            $this->assertSame($day, $asPlain->fresh()->happens_on->format('Y-m-d'));
            $this->assertSame($day, $asSpelled->fresh()->happens_on->format('Y-m-d'), "{$spelled}: read as the day written");

            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::table('tz_probe_plain')->where('id', $asSpelled->id)->update(['happens_on' => $spelled]);
                $this->assertSame($day, $asSpelled->fresh()->happens_on->format('Y-m-d'), "{$spelled}, stored by another writer: read as the day written");
            }
        });
    }

    /**
     * A calendar date another writer stored in another text form (raw SQL, a query-builder write
     * without AppTime) is read as the date it spells, also on a day its zone skipped. Set to that
     * date again, it is compared as Eloquent compares text with a zone - as instants in the app
     * timezone - and written in the app's form (getDateFormat()) where they differ. A DATE column
     * holds a date and no text, so the case is SQLite's. The app timezone is named (UTC), so the
     * 'Z' row's "nothing written" does not rest on the suite's default.
     */
    #[Test]
    #[DataProvider('datesStoredInAnotherForm')]
    public function a_date_stored_in_another_form_is_read_as_its_date_and_saved_again_in_the_apps_form(string $stored, string $day, string $after): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('a DATE column holds a date, not the text written: SQLite only');
        }
        $this->inAppTimezone('UTC', function () use ($stored, $day, $after): void {
            DB::table('tz_probe_plain')->insert(['happens_on' => $stored]);
            $probe = TzProbePlainModel::query()->firstOrFail();

            $this->assertSame($day, $probe->happens_on->format('Y-m-d'));
            $probe->happens_on = $day;
            $probe->save();
            $this->assertSame($after, DB::table('tz_probe_plain')->value('happens_on'));
        });
    }

    /** Text relative to now ('tomorrow') is read as before: in the app timezone, by the app's clock. */
    #[Test]
    public function relative_text_names_a_day_of_the_app_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2030-06-15 12:00:00', 'UTC'));
        try {
            $this->inAppTimezone('Pacific/Kiritimati', function (): void {
                // 12:00 UTC is 02:00 on the 16th in Kiritimati (UTC+14), whose tomorrow is the 17th
                $probe = TzProbePlainModel::create(['happens_on' => 'tomorrow']);

                $this->assertSame('2030-06-17', $probe->fresh()->happens_on->format('Y-m-d'));
            });
        } finally {
            Carbon::setTestNow();
        }
    }

    /** A number is a unix timestamp, as Eloquent reads one, even when its digits spell a date ('20261201'). */
    #[Test]
    public function a_number_is_a_timestamp_even_when_its_digits_spell_a_date(): void
    {
        $this->inAppTimezone('UTC', function (): void {
            $probe = TzProbePlainModel::create(['happens_on' => '20261201']);

            // 20,261,201 seconds after 1970-01-01T00:00:00Z
            $this->assertSame('1970-08-23', $probe->fresh()->happens_on->format('Y-m-d'));
        });
    }

    /**
     * Text that names no date is refused, as Eloquent refuses it, and nothing is stored (the `date` rule
     * refuses it first). The exception class is the contract: core refuses a value that is no date with an
     * InvalidArgumentException - Carbon's InvalidFormatException is one, AppTime::instant() throws one for
     * a value that is no date (AppTime.php:41-44), and AppTime::parse() relies on a refused format being
     * one (AppTime.php:68). `new DateTimeImmutable('31/31/2026')` throws DateMalformedStringException,
     * which is not one: the trait must not reach it for such text (wallClockAsWritten()'s error_count
     * check). No public caller catches the one and not the other around a date write (AppTime's callers
     * ChatMessageController and FailAbandonedRunsCommand catch \Exception or pass instants; grep of core
     * and module src, 2026-12-13), so the class itself is pinned (review T6c1's ruling, 2026-12-13).
     */
    #[Test]
    public function text_that_names_no_date_is_refused_and_nothing_is_stored(): void
    {
        $this->assertThrows(fn () => TzProbePlainModel::create(['happens_on' => '31/31/2026']), \InvalidArgumentException::class);

        $this->assertSame(0, DB::table('tz_probe_plain')->count());
    }

    #[Test]
    #[DataProvider('instants')]
    public function app_time_gives_builder_writes_the_same_text(mixed $value, string $stored): void
    {
        $this->assertSame($stored, AppTime::forStorage($value));
        $this->assertSame($stored, AppTime::instant($value)->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', AppTime::instant($value)->getTimezone()->getName());
    }

    #[Test]
    public function app_time_passes_empty_values_through(): void
    {
        $this->assertNull(AppTime::forStorage(null));
        $this->assertSame('', AppTime::forStorage(''));
        $this->assertNull(AppTime::instant(null));
        $this->assertNull(AppTime::instant(''));
    }

    #[Test]
    public function app_time_does_not_change_the_callers_date(): void
    {
        $chicago = Carbon::parse('2026-12-01 15:00:00', 'America/Chicago');

        AppTime::forStorage($chicago);

        $this->assertSame('America/Chicago', $chicago->getTimezone()->getName());
    }

    #[Test]
    public function app_time_bindings_compare_as_instants(): void
    {
        DB::table('tz_probe_plain')->insert(['happens_at' => '2026-12-01 21:30:00']);

        // 15:00 in Chicago is 21:00 UTC: the row is after it. The raw string compared as
        // '2026-12-01T15:00:00-06:00' text and a Carbon in Chicago bound as '... 15:00:00'.
        $after = DB::table('tz_probe_plain')
            ->where('happens_at', '>', AppTime::forStorage('2026-12-01T15:00:00-06:00'))
            ->count();
        $before = DB::table('tz_probe_plain')
            ->where('happens_at', '<', AppTime::instant('2026-12-01T16:00:00-06:00'))
            ->count();

        $this->assertSame(1, $after);
        $this->assertSame(1, $before);
    }
}

class TzProbePlainModel extends Model
{
    use StoresDatesInAppTimezone;

    protected $table = 'tz_probe_plain';

    protected $fillable = ['happens_at', 'happens_on'];

    protected $casts = [
        'happens_at' => 'datetime',
        'happens_on' => 'date',
    ];
}

/** happens_on through an old-style set mutator, which notes what it was given. */
class TzProbeSetMutatorModel extends Model
{
    use StoresDatesInAppTimezone;

    protected $table = 'tz_probe_plain';

    protected $casts = ['happens_on' => 'date'];

    /** @var list<mixed> */
    public array $given = [];

    public function setHappensOnAttribute(mixed $value): void
    {
        $this->given[] = $value;
        $this->attributes['happens_on'] = $value;
    }
}

/** happens_on through an Attribute mutator, which notes what it was given. */
class TzProbeAttributeMutatorModel extends Model
{
    use StoresDatesInAppTimezone;

    protected $table = 'tz_probe_plain';

    protected $casts = ['happens_on' => 'date'];

    /** @var list<mixed> */
    public array $given = [];

    /** @return Attribute<never, mixed> */
    protected function happensOn(): Attribute
    {
        return Attribute::make(set: function (mixed $value): mixed {
            $this->given[] = $value;

            return $value;
        });
    }
}
