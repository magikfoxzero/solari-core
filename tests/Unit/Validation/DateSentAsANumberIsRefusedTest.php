<?php

namespace NewSolari\Core\Tests\Unit\Validation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as LaravelValidator;
use NewSolari\Core\Entity\Traits\StoresDatesInAppTimezone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The `date` rule refuses a number (REVIEW8-SRC-B finding #1, 2026-12-12). Laravel's rule reads
 * 20261210 and '20261210' as 10 December 2026; the date casts read every number as a unix time,
 * so {"due_date": 20261210} passed and was stored as 1970-08-23. What the rule still takes, the
 * casts store as the day the rule read (see StorableDateValidator).
 */
class DateSentAsANumberIsRefusedTest extends TestCase
{
    /** @return array<string, array{mixed}> numbers Laravel's own rule takes as a Ymd date */
    public static function numbersTheRuleTook(): array
    {
        return [
            'digits' => ['20261210'],
            'a JSON integer' => [20261210],
            'a JSON float' => [20261210.0],
            'digits after a blank' => [' 20261210'],
            'digits before a newline' => ["20261210\n"],
            'the last storable day' => ['99991231'],
            'the last storable day as an integer' => [99991231],
            'the first day of 1970' => ['19700101'],
        ];
    }

    #[Test]
    #[DataProvider('numbersTheRuleTook')]
    public function test_a_date_sent_as_a_number_fails_the_date_rule(mixed $value): void
    {
        // the premise: Laravel's rule takes it, the date cast stores a day of 1970-1973
        $this->assertTrue((new LaravelValidator(app('translator'), ['d' => $value], ['d' => 'date']))->passes());
        $this->assertMatchesRegularExpression('/^197[0-3]-/', self::storedDay($value));

        foreach (['date', 'nullable|date', 'sometimes|date|after:2020-01-01'] as $rules) {
            $validator = Validator::make(['d' => $value], ['d' => $rules]);
            $this->assertTrue($validator->fails(), $rules);
            $this->assertArrayHasKey('Date', $validator->failed()['d'] ?? [], "{$rules}: refused by the date rule itself");
        }
    }

    /** @return array<string, array{mixed}> numbers the rule refused before: still refused */
    public static function numbersTheRuleRefused(): array
    {
        return [
            'a signed number' => ['+20261210'],
            'a negative number' => ['-20261210'],
            'a unix time' => [1733788800],
            'digits with a fraction' => ['20261210.5'],
            'zero' => [0],
        ];
    }

    #[Test]
    #[DataProvider('numbersTheRuleRefused')]
    public function test_a_signed_or_other_number_is_still_no_date(mixed $value): void
    {
        $this->assertTrue(Validator::make(['d' => $value], ['d' => 'date'])->fails());
    }

    /** @return array<string, array{mixed, string}> text the rule takes, and the day it names */
    public static function textTheCastsReadAsTheRuleDoes(): array
    {
        return [
            'a plain date' => ['2026-12-10', '2026-12-10'],
            'an ISO instant' => ['2026-12-10T10:00:00Z', '2026-12-10'],
            'digits with a time' => ['20261210T1000', '2026-12-10'],
            'digits, a blank and a time' => ['20261210 10:00', '2026-12-10'],
            // '@' names a unix time for the rule (strtotime) and for the casts (Date::parse) alike
            'a unix time after @' => ['@1781092800', '2026-06-10'],
        ];
    }

    #[Test]
    #[DataProvider('textTheCastsReadAsTheRuleDoes')]
    public function test_text_the_casts_read_as_the_rule_does_still_passes(string $value, string $day): void
    {
        $this->assertTrue(Validator::make(['d' => $value], ['d' => 'date'])->passes());
        $this->assertSame($day, self::storedDay($value), 'the date cast stores the day the rule read');
    }

    /** The day a 'date' cast (StoresDatesInAppTimezone, as every model) stores for $value. */
    private static function storedDay(mixed $value): string
    {
        $model = new class extends Model
        {
            use StoresDatesInAppTimezone;

            protected $guarded = [];

            protected $dateFormat = 'Y-m-d H:i:s';

            protected $casts = ['on' => 'date'];
        };
        $model->setAttribute('on', $value);

        return substr((string) $model->getAttributes()['on'], 0, 10);
    }
}
