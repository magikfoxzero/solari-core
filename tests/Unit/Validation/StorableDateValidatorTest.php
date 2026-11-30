<?php

namespace NewSolari\Core\Tests\Unit\Validation;

use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use NewSolari\Core\Validation\StorableDateValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The `date` rule refuses a date MySQL's DATE/DATETIME cannot store (past 9999-12-31): it
 * passed validation and failed at the INSERT, a 500 (see StorableDateValidator).
 */
class StorableDateValidatorTest extends TestCase
{
    #[Test]
    public function every_validator_is_the_storable_date_one(): void
    {
        $this->assertInstanceOf(StorableDateValidator::class, Validator::make([], []));
    }

    public static function unstorable(): array
    {
        return [
            "JavaScript's toISOString() of year 10000" => ['+010000-01-01T00:00:00.000Z'],
            'signed five-digit year' => ['+10000-01-01'],
            // PHP reads these as 2000-01-01 10:00 and 2009-12-31: stored silently as the wrong date
            'five-digit year, as a date input sends it' => ['10000-01-01'],
            'five-digit year with a time' => ['10000-06-01T12:00'],
            'six-digit year' => ['99999-12-31'],
            'a date object past 9999' => [Carbon::create(10000, 1, 1)],
        ];
    }

    #[Test]
    #[DataProvider('unstorable')]
    public function a_date_past_9999_fails_the_date_rule(mixed $value): void
    {
        $this->assertTrue(Validator::make(['d' => $value], ['d' => 'date'])->fails());
        $this->assertTrue(Validator::make(['d' => $value], ['d' => 'nullable|date|after:2020-01-01'])->fails());
    }

    public static function storable(): array
    {
        return [
            'the last storable day' => ['9999-12-31'],
            'the last storable second' => ['9999-12-31 23:59:59'],
            'the SPA cap' => ['9999-12-30'],
            'an ISO instant with an offset' => ['2026-12-01T15:00:00-06:00'],
            "JavaScript's toISOString()" => ['2026-12-01T21:00:00.000Z'],
            'a plain date' => ['2026-12-01'],
            'an early date' => ['0001-01-01'],
            'a date object' => [Carbon::create(9999, 12, 31)],
        ];
    }

    #[Test]
    #[DataProvider('storable')]
    public function a_storable_date_still_passes(mixed $value): void
    {
        $this->assertTrue(Validator::make(['d' => $value], ['d' => 'date'])->passes());
    }

    #[Test]
    public function what_was_no_date_is_still_no_date(): void
    {
        foreach (['not a date', '2026-13-01', '0000-01-01', ''] as $value) {
            $this->assertTrue(Validator::make(['d' => $value], ['d' => 'required|date'])->fails(), var_export($value, true));
        }
    }
}
