<?php

namespace NewSolari\Core\Tests\Unit\Entity;

use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\BaseEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A date-time written to a BaseEntity is stored as the instant it names.
 *
 * Eloquent's datetime cast parsed an ISO 8601 value with an offset but stored its wall-clock
 * text without converting it: '2026-12-01T15:00:00-06:00' was stored as '2026-12-01 15:00:00'
 * and read back (in the app timezone, UTC) as 15:00Z, six hours early. A Carbon or DateTime in
 * another timezone lost its zone the same way.
 */
class BaseEntityDateStorageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tz_probe_entities', function (Blueprint $table) {
            $table->string('record_id', 36)->primary();
            $table->dateTime('happens_at')->nullable();
            $table->dateTime('settles_at')->nullable();
            $table->date('happens_on')->nullable();
            $table->boolean('deleted')->default(false);
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('tz_probe_entities');

        parent::tearDown();
    }

    #[Test]
    public function the_suite_runs_in_utc(): void
    {
        // the expectations below are UTC wall-clock text
        $this->assertSame('UTC', date_default_timezone_get());
    }

    public static function instants(): array
    {
        return [
            'offset string' => ['2026-12-01T15:00:00-06:00', '2026-12-01 21:00:00'],
            'offset string, no colon' => ['2026-12-01T15:00:00-0600', '2026-12-01 21:00:00'],
            'positive offset' => ['2026-12-02T06:00:00+09:00', '2026-12-01 21:00:00'],
            'Z string' => ['2026-12-01T21:00:00Z', '2026-12-01 21:00:00'],
            'Z string with millis (Date.toISOString)' => ['2026-12-01T21:00:00.000Z', '2026-12-01 21:00:00'],
            'naive string means app time' => ['2026-12-01 15:00:00', '2026-12-01 15:00:00'],
            'naive ISO string means app time' => ['2026-12-01T15:00', '2026-12-01 15:00:00'],
            'Carbon in another timezone' => [Carbon::parse('2026-12-01 15:00:00', 'America/Chicago'), '2026-12-01 21:00:00'],
            'DateTimeImmutable in another timezone' => [new DateTimeImmutable('2026-12-01 15:00:00', new DateTimeZone('America/Chicago')), '2026-12-01 21:00:00'],
            'DateTime with an offset zone' => [new \DateTime('2026-12-01T15:00:00-06:00'), '2026-12-01 21:00:00'],
            'unix timestamp' => [Carbon::parse('2026-12-01T21:00:00Z')->getTimestamp(), '2026-12-01 21:00:00'],
        ];
    }

    #[Test]
    #[DataProvider('instants')]
    public function a_datetime_is_stored_as_the_instant_it_names(mixed $value, string $stored): void
    {
        $probe = TzProbeEntity::create(['happens_at' => $value]);

        $this->assertSame($stored, $probe->getAttributes()['happens_at']);
        $this->assertSame($stored, DB::table('tz_probe_entities')->value('happens_at'));
        $this->assertSame(
            Carbon::parse($stored, 'UTC')->getTimestamp(),
            $probe->fresh()->happens_at->getTimestamp(),
            'read back as the same instant'
        );
    }

    #[Test]
    public function null_and_empty_stay_empty(): void
    {
        $probe = TzProbeEntity::create(['happens_at' => null]);

        $this->assertNull($probe->fresh()->happens_at);
        $this->assertNull(DB::table('tz_probe_entities')->value('happens_at'));
        // '' is no date: null (StoresDatesInAppTimezone::emptyDateAsNull). It was kept as '',
        // which MySQL's strict mode refuses for a DATETIME column (ERROR 1292, a 500) and SQLite
        // stored; HTTP input never gets here as '' (ConvertEmptyStringsToNull), a command or job
        // did. Saved round trip: EmptyDateAttributeTest.
        $this->assertNull((new TzProbeEntity(['settles_at' => '']))->getAttributes()['settles_at']);
    }

    #[Test]
    public function the_callers_date_object_is_not_changed(): void
    {
        $chicago = Carbon::parse('2026-12-01 15:00:00', 'America/Chicago');

        TzProbeEntity::create(['happens_at' => $chicago]);

        $this->assertSame('America/Chicago', $chicago->getTimezone()->getName());
        $this->assertSame('2026-12-01 15:00:00', $chicago->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function updating_converts_too(): void
    {
        $probe = TzProbeEntity::create(['happens_at' => '2026-12-01 09:00:00']);

        $probe->update(['happens_at' => '2026-12-01T15:00:00-06:00']);

        $this->assertSame('2026-12-01 21:00:00', DB::table('tz_probe_entities')->value('happens_at'));
    }

    #[Test]
    public function an_unchanged_instant_in_another_form_is_not_dirty(): void
    {
        $probe = TzProbeEntity::create(['happens_at' => '2026-12-01 21:00:00']);

        $probe->happens_at = '2026-12-01T15:00:00-06:00';

        $this->assertFalse($probe->isDirty('happens_at'));
    }

    #[Test]
    public function it_converts_to_the_app_timezone_not_to_utc(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        try {
            $probe = new TzProbeEntity(['happens_at' => '2026-12-01T15:00:00-06:00']);
            $this->assertSame('2026-12-01 22:00:00', $probe->getAttributes()['happens_at']);

            $probe = new TzProbeEntity(['happens_at' => '2026-12-01 15:00:00']);
            $this->assertSame('2026-12-01 15:00:00', $probe->getAttributes()['happens_at'], 'naive keeps meaning app time');
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public static function calendarDates(): array
    {
        return [
            'plain date' => ['2026-12-01'],
            // a calendar date is not an instant: 1 December in Tokyo is not 30 November
            'midnight with a positive offset' => ['2026-12-01T00:00:00+09:00'],
            'late evening with a negative offset' => ['2026-12-01T23:30:00-06:00'],
            'Carbon late in the evening in Chicago' => [Carbon::parse('2026-12-01 23:30:00', 'America/Chicago')],
            'Laravel date serialization (midnight UTC)' => ['2026-12-01T00:00:00.000000Z'],
        ];
    }

    #[Test]
    #[DataProvider('calendarDates')]
    public function a_date_cast_keeps_the_calendar_date_it_was_given(mixed $value): void
    {
        $probe = TzProbeEntity::create(['happens_on' => $value]);

        $this->assertSame('2026-12-01', $probe->fresh()->happens_on->format('Y-m-d'));
    }

    /**
     * A date cast is serialized as the calendar date ('2026-12-01'), not as midnight UTC
     * ('2026-12-01T00:00:00.000000Z'), which a browser west of UTC shows as 30 November.
     */
    #[Test]
    #[DataProvider('calendarDates')]
    public function a_date_cast_is_serialized_as_a_plain_calendar_date(mixed $value): void
    {
        $probe = TzProbeEntity::create(['happens_on' => $value])->fresh();

        $this->assertSame('2026-12-01', $probe->toArray()['happens_on']);
        $this->assertStringContainsString('"happens_on":"2026-12-01"', $probe->toJson());
        $this->assertSame('2026-12-01', $probe->jsonSerialize()['happens_on']);
    }

    #[Test]
    public function datetimes_and_timestamps_are_still_serialized_as_instants(): void
    {
        $probe = TzProbeEntity::create([
            'happens_at' => '2026-12-01T15:00:00-06:00',
            'settles_at' => '2026-12-01T15:00:00-06:00',
            'happens_on' => null,
        ])->fresh();
        $array = $probe->toArray();

        $this->assertSame('2026-12-01T21:00:00.000000Z', $array['happens_at']);
        $this->assertSame('2026-12-01T21:00:00.000000Z', $array['settles_at']);
        $this->assertNull($array['happens_on']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', $array['created_at']);
    }

    #[Test]
    public function a_date_set_in_memory_is_serialized_as_a_calendar_date_too(): void
    {
        $probe = new TzProbeEntity(['happens_on' => Carbon::parse('2026-12-01 23:30:00', 'America/Chicago')]);

        $this->assertSame('2026-12-01', $probe->toArray()['happens_on']);
    }
}

class TzProbeEntity extends BaseEntity
{
    protected $table = 'tz_probe_entities';

    protected $fillable = ['record_id', 'happens_at', 'settles_at', 'happens_on'];

    protected $casts = [
        'happens_at' => 'datetime',
        'settles_at' => 'immutable_datetime',
        'happens_on' => 'date',
    ];
}
