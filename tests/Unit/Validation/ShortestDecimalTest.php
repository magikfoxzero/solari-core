<?php

namespace NewSolari\Core\Tests\Unit\Validation;

use Brick\Math\BigDecimal;
use NewSolari\Core\Validation\StorableDateValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * StorableDateValidator::shortestDecimal(), the text the size rules compare for a float (C-108): it
 * reads back as the float exactly, no decimal of fewer significant digits does, and of the two
 * notations of that decimal it is the shorter, plain on a tie. 10.0 is '10': it was '1.0E+1'
 * (sprintf's %.1H) until 2026-12-12 (MUT8-OTHER100). A million stays '1.0E+6', one character
 * shorter than '1000000'. Named examples, then a seeded sample over the whole range of doubles.
 */
class ShortestDecimalTest extends TestCase
{
    /** @return array<string, array{0: float, 1: string}> */
    public static function examples(): array
    {
        return [
            'ten: plain, not 1.0E+1' => [10.0, '10'],
            'ninety' => [90.0, '90'],
            'a hundred thousand: a tie, plain' => [1e5, '100000'],
            'a million: scientific is shorter' => [1e6, '1.0E+6'],
            'a tenth' => [0.1, '0.1'],
            'minus twelve and a half' => [-12.5, '-12.5'],
            "a DECIMAL(15,2) column's largest value" => [9999999999999.99, '9999999999999.99'],
            'tiny: scientific' => [5e-300, '5.0E-300'],
            // the smallest double (4.94...E-324): 5.0E-324 and 4.9E-324 both read back as it; one digit is fewer
            'the smallest double: one digit' => [5e-324, '5.0E-324'],
            'zero' => [0.0, '0'],
            'minus zero keeps its sign' => [-0.0, '-0'],
        ];
    }

    #[Test]
    #[DataProvider('examples')]
    public function test_a_named_example(float $value, string $text): void
    {
        $this->assertSame($text, StorableDateValidator::shortestDecimal($value));
        $this->assertTheShortestDecimal($value);
    }

    #[Test]
    public function test_a_seeded_sample_over_the_whole_range(): void
    {
        mt_srand(20261212);
        try {
            for ($i = 0; $i < 3000; $i++) {
                $value = match ($i % 3) {
                    0 => mt_rand(1, 999) * 10.0 ** mt_rand(-8, 22),                // few digits, in any place
                    1 => (mt_rand() / mt_getrandmax()) * 10.0 ** mt_rand(-300, 300), // many digits, any size
                    default => mt_rand(-99999999, 99999999) / 100,                    // money
                };
                if ($value == 0) {
                    continue; // zero: a named example
                }
                $this->assertTheShortestDecimal((mt_rand(0, 1) === 1 ? -1 : 1) * (float) $value);
            }
        } finally {
            mt_srand();
        }
    }

    private function assertTheShortestDecimal(float $value): void
    {
        $text = StorableDateValidator::shortestDecimal($value);
        $this->assertSame($value, (float) $text, "{$text} reads back as the value");

        $digits = self::significantDigits($text);
        for ($fewer = 1; $fewer < $digits; $fewer++) {
            $this->assertNotSame($value, (float) sprintf("%.{$fewer}H", $value), "{$text}: {$fewer} significant digits read back");
        }

        // the two notations of that decimal: PHP's own (%H) and plain; the shorter, plain on a tie
        $php = sprintf("%.{$digits}H", $value);
        $plain = $value == 0 ? $text : (string) BigDecimal::of($php)->strippedOfTrailingZeros();
        $this->assertSame(strlen($plain) <= strlen($php) ? $plain : $php, $text, "{$value}: PHP's {$php}, plain {$plain}");
    }

    private static function significantDigits(string $text): int
    {
        $mantissa = explode('E', strtoupper(ltrim($text, '-')))[0];

        return max(1, strlen(trim(str_replace('.', '', $mantissa), '0')));
    }
}
