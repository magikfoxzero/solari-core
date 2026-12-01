<?php

namespace NewSolari\Core\Tests\Unit\Validation;

use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A date compared with another field (after:, before:, after_or_equal:, before_or_equal:,
 * date_equals:) whose value is not a date's type: the comparison fails (a 422), for every app
 * (core's StorableDateValidator::compareDates, CRUD's R2).
 *
 * Laravel handed the other field's value to Carbon::parse() (DateTime::createFromFormat() under
 * date_format:), so an array or an object there was a TypeError, not a validation failure: a 500
 * in budgets, bottles, events, event-planning, investigations, invoices, login-banners and tasks'
 * recurrence_end_date (CRUD, 2026-11-30). A few requests guarded it themselves (budgets, entities,
 * people: `is_array($this->input(...))`); this is the one central fix.
 */
class DateComparisonNonScalarTest extends TestCase
{
    public static function comparisons(): array
    {
        $cases = [];
        foreach (['after', 'before', 'after_or_equal', 'before_or_equal', 'date_equals'] as $rule) {
            foreach (['an array' => ['2026-01-01'], 'an object' => ['y' => 2026], 'an empty array' => [], 'a boolean' => true] as $label => $other) {
                $cases["{$rule}, start {$label}"] = [$rule, $other, ''];
                $cases["{$rule}|date_format, start {$label}"] = [$rule, $other, '|date_format:Y-m-d'];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('comparisons')]
    public function test_a_comparison_with_a_field_that_is_no_date_fails_and_does_not_throw(string $rule, mixed $other, string $format): void
    {
        $validator = Validator::make(
            ['start' => $other, 'end' => '2026-06-01'],
            ['end' => "nullable|date{$format}|{$rule}:start"],
        );

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('end'));
    }

    #[Test]
    public function test_the_other_rules_are_unchanged(): void
    {
        // a date string, earlier and later
        $this->assertTrue(Validator::make(['start' => '2026-01-01', 'end' => '2026-06-01'], ['end' => 'date|after:start'])->passes());
        $this->assertTrue(Validator::make(['start' => '2026-07-01', 'end' => '2026-06-01'], ['end' => 'date|after:start'])->fails());
        $this->assertTrue(Validator::make(['start' => '2026-06-01', 'end' => '2026-06-01'], ['end' => 'date|after_or_equal:start'])->passes());
        $this->assertTrue(Validator::make(['start' => '2026-06-01', 'end' => '2026-06-01'], ['end' => 'date_format:Y-m-d|after_or_equal:start'])->passes());
        // a literal date as the parameter, not a field
        $this->assertTrue(Validator::make(['end' => '2026-06-01'], ['end' => 'date|after:2020-01-01'])->passes());
        $this->assertTrue(Validator::make(['end' => '2019-06-01'], ['end' => 'date|after:2020-01-01'])->fails());
        // the other field absent: as Laravel decides (after: passes, nothing to compare with)
        $this->assertTrue(Validator::make(['end' => '2026-06-01'], ['end' => 'nullable|date|after:start'])->passes());
        $this->assertTrue(Validator::make(['start' => null, 'end' => '2026-06-01'], ['end' => 'nullable|date|after:start'])->passes());
    }

    #[Test]
    public function test_the_whole_request_is_a_422_through_a_form_rule_set(): void
    {
        // what a module request does: the other field has its own date rule as well
        $validator = Validator::make(
            ['start_date' => ['x'], 'end_date' => '2026-06-01'],
            ['start_date' => 'nullable|date', 'end_date' => 'nullable|date|after_or_equal:start_date'],
        );

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('start_date'));
    }
}
