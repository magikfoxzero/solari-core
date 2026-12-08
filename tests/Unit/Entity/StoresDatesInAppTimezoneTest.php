<?php

namespace NewSolari\Core\Tests\Unit\Entity;

use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeZone;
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
 * bindings, which bypass casts, the same conversion.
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
