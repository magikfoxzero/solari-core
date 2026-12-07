<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Brick\Math\BigDecimal;
use Eris\Generators;
use Illuminate\Support\Facades\Validator;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * A number sent as JSON is compared exactly by the size rules (C-108; CORE-6, coverage/core.md
 * CORE-58): max:, min:, between:, size:, gt:, gte:, lt:, lte: (a literal or another field) and
 * multiple_of: under numeric, for a float input, compare the decimal the client wrote - the
 * shortest decimal that is that float (StorableDateValidator::trim()) - not PHP's 14-digit print of
 * it. Laravel printed it so ((string) $float), so a JSON number of 15 significant digits read as a
 * rounded one: 9999999999999.99, a DECIMAL(15,2) column's largest value, read as 1.0E+13 and was
 * refused by max:9999999999999.99 (and min:, gt: ... read it as 10000000000000 too).
 *
 * The values are decimals of up to 15 significant digits (13 before the point, 2 after: every
 * money column) as json_decode() gives them (a float), around limits of the same kind, often a
 * cent or two apart; the reference compares the decimals exactly (brick/math).
 */
class NumericSizeExactPropertyTest extends PropertyTestCase
{
    /** A decimal 'I.CC' from its whole-cent count (0 .. 999999999999999), as text. */
    private static function decimal(int $cents): string
    {
        $text = str_pad((string) intdiv($cents, 100), 1, '0', STR_PAD_LEFT).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);

        return $text;
    }

    /** The float json_decode() gives for the decimal (what a JSON body holds after decoding). */
    private static function asJson(string $decimal): float
    {
        $value = json_decode($decimal);
        self::assertIsFloat($value);

        return $value;
    }

    private static function passes(array $data, string $rule): bool
    {
        return Validator::make($data, ['x' => $rule])->passes();
    }

    #[Test]
    public function test_the_size_rules_compare_the_decimal_the_client_wrote(): void
    {
        $max = 999999999999999; // 9999999999999.99 in cents: 15 significant digits
        $cents = Generators::frequency(
            [3, Generators::choose($max - 300, $max)],
            [2, Generators::choose(0, $max)],
            [2, Generators::elements([0, 1, 99, 100, 101, $max - 1, $max])],
        );
        $reached = ['at the column\'s limit' => 0, 'a cent over' => 0, 'a cent under' => 0];

        $this->property(300)
            ->forAll($cents, Generators::choose(-3, 3), Generators::choose(0, 4))
            ->then(function (int $value, int $delta, int $otherDelta) use ($max, &$reached): void {
                $limit = max(0, min($max, $value + $delta));
                $other = max(0, min($max, $value + $otherDelta - 2));
                [$v, $l, $o] = [self::decimal($value), self::decimal($limit), self::decimal($other)];
                $x = self::asJson($v);
                $y = self::asJson($o);
                $cmp = BigDecimal::of($v)->compareTo(BigDecimal::of($l));
                $cmpOther = BigDecimal::of($v)->compareTo(BigDecimal::of($o));
                $low = self::decimal(max(0, $limit - 1));
                $context = "value {$v} (float ".var_export($x, true)."), limit {$l}, other field {$o}";

                $this->assertSame($cmp <= 0, self::passes(['x' => $x], "numeric|max:{$l}"), "max: {$context}");
                $this->assertSame($cmp >= 0, self::passes(['x' => $x], "numeric|min:{$l}"), "min: {$context}");
                $this->assertSame($cmp === 0, self::passes(['x' => $x], "numeric|size:{$l}"), "size: {$context}");
                $this->assertSame(BigDecimal::of($v)->isGreaterThanOrEqualTo($low) && $cmp <= 0,
                    self::passes(['x' => $x], "numeric|between:{$low},{$l}"), "between: {$context}");
                $this->assertSame($cmp > 0, self::passes(['x' => $x], "numeric|gt:{$l}"), "gt literal: {$context}");
                $this->assertSame($cmp <= 0, self::passes(['x' => $x], "numeric|lte:{$l}"), "lte literal: {$context}");
                foreach (['gt' => $cmpOther > 0, 'gte' => $cmpOther >= 0, 'lt' => $cmpOther < 0, 'lte' => $cmpOther <= 0] as $rule => $expected) {
                    $this->assertSame($expected, Validator::make(['x' => $x, 'y' => $y], ['x' => "numeric|{$rule}:y", 'y' => 'numeric'])->passes(),
                        "{$rule} another field: {$context}");
                }
                $this->assertSame(BigDecimal::of($v)->remainder('0.01')->isZero(), self::passes(['x' => $x], 'numeric|multiple_of:0.01'),
                    "multiple_of: {$context}");

                if ($cmp === 0 && $limit === $max) {
                    $reached['at the column\'s limit']++;
                }
                if ($cmp > 0 && $value - $limit === 1) {
                    $reached['a cent over']++;
                }
                if ($cmp < 0 && $limit - $value === 1) {
                    $reached['a cent under']++;
                }
            });

        foreach ($reached as $what => $count) {
            $this->assertGreaterThan(0, $count, "coverage: no run reached '{$what}'");
        }
    }

    #[Test]
    public function test_a_number_that_is_already_text_or_an_integer_is_compared_as_before(): void
    {
        $this->assertTrue(self::passes(['x' => '9999999999999.99'], 'numeric|max:9999999999999.99'));
        $this->assertFalse(self::passes(['x' => '10000000000000.00'], 'numeric|max:9999999999999.99'));
        $this->assertTrue(self::passes(['x' => 9999999999999], 'numeric|max:9999999999999.99'));
        $this->assertFalse(self::passes(['x' => 10000000000000], 'numeric|max:9999999999999.99'));
        // a float that is no client's 15 digits: its shortest decimal, 1.0E+25 exactly
        $this->assertFalse(self::passes(['x' => 1.0E+25], 'numeric|max:9999999999999.99'));
        $this->assertTrue(self::passes(['x' => 1.0E+25], 'numeric|min:9999999999999.99'));
        // a string is not touched (its own text is compared): "1e3" is 1000
        $this->assertTrue(self::passes(['x' => '1e3'], 'numeric|size:1000'));
    }
}
