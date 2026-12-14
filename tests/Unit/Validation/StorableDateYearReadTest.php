<?php

namespace NewSolari\Core\Tests\Unit\Validation;

use Illuminate\Support\Facades\Validator;
use NewSolari\Core\Validation\StorableDateValidator;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Where StorableDateValidator looks for a written five-digit year: at the start of the date,
 * after any whitespace around it (PHP's parser skips it, so ' 10000-01-01' is the same
 * 2000-01-01 10:00 that '10000-01-01' is), and nowhere else - the six digits of a fraction
 * before an offset ('...00.123456-05:00') are no year.
 */
class StorableDateYearReadTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function spacedFiveDigitYears(): array
    {
        return [
            'a leading space' => [' 10000-01-01'],
            'a leading tab' => ["\t10000-01-01"],
            'a leading newline, slashes' => ["\n99999/12/31"],
            'spaces around' => ['  +10000-01-01  '],
        ];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('spacedFiveDigitYears')]
    public function test_whitespace_before_a_five_digit_year_does_not_hide_it(string $value): void
    {
        $this->assertTrue(Validator::make(['d' => $value], ['d' => 'date'])->fails(), json_encode($value));
        $this->assertFalse(StorableDateValidator::yearIsStorable($value));
    }

    /** @return array<string, array{string}> */
    public static function digitsAfterTheYear(): array
    {
        return [
            'microseconds before a negative offset' => ['2026-12-01T10:00:00.123456-05:00'],
            'milliseconds and more before an offset' => ['2026-12-01 10:00:00.12345-0300'],
        ];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('digitsAfterTheYear')]
    public function test_digits_later_in_the_date_are_no_year(string $value): void
    {
        $this->assertTrue(Validator::make(['d' => $value], ['d' => 'date'])->passes(), $value);
        $this->assertTrue(StorableDateValidator::yearIsStorable($value));
    }

    #[Test]
    public function test_a_value_that_is_no_date_text_or_number_raises_no_year_question(): void
    {
        // the date rule has refused these already; yearIsStorable() reads no text out of them
        foreach (['a list' => ['10000-01-01'], 'an object' => new \stdClass, 'null' => null, 'a bool' => true] as $case => $value) {
            $this->assertTrue(StorableDateValidator::yearIsStorable($value), $case);
            $this->assertTrue(Validator::make(['d' => $value], ['d' => 'date'])->fails(), $case);
        }
    }

    #[Test]
    public function test_text_php_cannot_read_raises_no_year_question(): void
    {
        // nothing is stored from it: the date rule refuses it, and no year of it is too large
        $this->assertTrue(StorableDateValidator::yearIsStorable('31/31/2026'));
        $this->assertTrue(Validator::make(['d' => '31/31/2026'], ['d' => 'date'])->fails());
    }
}
