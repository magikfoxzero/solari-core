<?php

namespace NewSolari\Core\Tests\Unit\Support;

use NewSolari\Core\Support\Seconds;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Tests\TestCase, not PHPUnit's: with the app booted a PHP warning is an exception, as in a request. */
class SecondsTest extends TestCase
{
    /** @return array<string, array{0: int|float|numeric-string, 1: int}> */
    public static function values(): array
    {
        return [
            'an int' => [1766500000, 1766500000],
            'digits' => ['1766500000', 1766500000],
            'a fraction, toward zero' => [-0.5, 0],
            'a float in range' => [1766500000.9, 1766500000],
            'past the range' => [1e30, Seconds::FAR],
            'below the range' => [-1e30, -Seconds::FAR],
            '2^64, as SQLite keeps it' => [18446744073709551616.0, Seconds::FAR],
            'a text past the range' => ['1e30', Seconds::FAR],
            'a text below the range' => ['-1e30', -Seconds::FAR],
            'digits past the range' => ['99999999999999999999', Seconds::FAR],
            'the last int, which has no room' => [PHP_INT_MAX, Seconds::FAR],
            'the last below it' => [Seconds::FAR - 1024, Seconds::FAR - 1024],
            'INF' => [INF, Seconds::FAR],
            'NAN' => [NAN, 0],
        ];
    }

    /** @param  int|float|numeric-string  $value */
    #[Test]
    #[DataProvider('values')]
    public function test_a_value_is_read_as_whole_seconds_and_never_warns(int|float|string $value, int $seconds): void
    {
        $this->assertSame($seconds, Seconds::of($value));
        $this->assertIsInt(Seconds::of($value) + 10_000_000_000, 'an age can be added to it');
    }

    #[Test]
    public function test_a_number_without_an_integer_value_is_no_time(): void
    {
        foreach ([1e30, -1e30, '1e30', PHP_INT_MAX, PHP_INT_MIN, '99999999999999999999', 18446744073709551616.0, INF, NAN] as $none) {
            $this->assertNull(Seconds::orNull($none), var_export($none, true));
        }
        foreach ([[1766500000, 1766500000], ['1766500000', 1766500000], [1766500000.9, 1766500000], [0, 0], [-0.5, 0]] as [$value, $seconds]) {
            $this->assertSame($seconds, Seconds::orNull($value));
        }
    }
}
