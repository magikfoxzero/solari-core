<?php

namespace NewSolari\Core\Tests\Unit\Validation;

use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as LaravelValidator;
use NewSolari\Core\Validation\StorableDateValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * StorableDateValidator::compareDates() refuses only another field whose value is no date's type
 * (DateComparisonNonScalarTest); for every value of a date's type - text, a number, a DateTimeInterface,
 * null - after:, before:, after_or_equal:, before_or_equal: and date_equals: answer exactly what
 * Laravel's own validator answers, and a literal date parameter is compared as that date whatever a
 * field of the same name holds ("Only when the parameter names a field", its docblock).
 */
class DateComparisonAgreesWithLaravelTest extends TestCase
{
    private const RULES = ['after', 'before', 'after_or_equal', 'before_or_equal', 'date_equals'];

    /** @return array<string, array{mixed}> */
    public static function otherValuesOfADatesType(): array
    {
        return [
            'date text' => ['2026-01-01'],
            'later date text' => ['2027-01-01'],
            'text that is no date' => ['not a date'],
            'a unix time' => [1767225600],
            'a small int' => [20260101],
            'a float' => [1767225600.5],
            'a DateTimeImmutable' => [new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'))],
            'a Carbon' => [Carbon::parse('2027-01-01 00:00:00', 'UTC')],
            'null' => [null],
        ];
    }

    #[Test]
    #[DataProvider('otherValuesOfADatesType')]
    public function test_a_comparison_with_a_field_of_a_dates_type_is_laravels(mixed $other): void
    {
        $answers = [];
        foreach (self::RULES as $rule) {
            foreach (['2026-06-01', '2026-01-01', '2025-06-01'] as $end) {
                $data = ['start' => $other, 'end' => $end];
                $rules = ['end' => "{$rule}:start"];

                $ours = Validator::make($data, $rules);
                $this->assertInstanceOf(StorableDateValidator::class, $ours, 'the core validator is the one installed');
                $laravels = new LaravelValidator(app('translator'), $data, $rules);

                $answers[] = $ours->passes();
                $this->assertSame($laravels->passes(), end($answers), "{$rule}:start with end {$end}");
            }
        }
        // the comparisons decide something: not every one fails
        $this->assertContains(true, $answers);
    }

    #[Test]
    public function test_a_literal_date_is_compared_as_that_date_whatever_a_field_of_its_name_holds(): void
    {
        foreach (['today', '2026-01-01'] as $literal) {
            foreach (['a list' => ['x'], 'an object' => ['y' => 2026], 'a boolean' => true] as $case => $field) {
                $data = [$literal => $field, 'end' => '2099-01-01'];

                $this->assertTrue(Validator::make($data, ['end' => "after:{$literal}"])->passes(), "{$literal}, {$case}");
                $this->assertTrue(Validator::make($data, ['end' => "before:{$literal}"])->fails(), "{$literal}, {$case}");
            }
        }
    }
}
