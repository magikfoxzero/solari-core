<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Eris\Generator;
use Eris\Generators;
use Illuminate\Console\Command;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use NewSolari\Core\Constants\ApiConstants;
use NewSolari\Core\Support\ConsoleOption;
use NewSolari\Core\Support\Pagination;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Input\ArrayInput;
use Throwable;

/**
 * The whole-number readers over generated input:
 *
 *  - Pagination::perPage / page, through what the global middleware does first (TrimStrings,
 *    ConvertEmptyStringsToNull), with `per_page` / `page` in the query (text) or a JSON body (any
 *    JSON value): accepted exactly when the value is a positive integer in range - a JSON integer,
 *    or text that is one (an optional `+`, decimal digits without a leading zero, at most
 *    PHP_INT_MAX; page also at most PAGINATION_MAX_PAGE) - and then read as it; absent, null and
 *    '' are the default (perPage: min(default, max)); a page size above $max is $max. Everything
 *    else is a 422 (ValidationException): booleans, fractions, JSON numbers written with a
 *    fraction or an exponent, zero, negatives, leading zeros, other digits, arrays. Called
 *    directly (no middleware), on any value, they throw nothing but ValidationException.
 *  - ConsoleOption::wholeNumber: absent, null and '' are the default; text of ASCII digits (leading
 *    zeros allowed) up to PHP_INT_MAX is its value; anything else (signs, blanks, exponents, other
 *    digits, too large, an array option) is an InvalidArgumentException naming the option.
 *
 * The oracles are written from those statements (regexes and string comparison for the range),
 * not from the code. Found 2026-11-30: a JSON `true` was read as 1 and `5.0` / `1e3` as 5 / 1000
 * (Laravel's integer rule casts them), and a value is_numeric() accepts but Brick\Math does not
 * ("\f5", called without the middleware) escaped as a NumberFormatException, a 500.
 */
class WholeNumberInputPropertyTest extends PropertyTestCase
{
    /** Values a client may send: positive integers in every form, and near misses. */
    private static function value(): Generator
    {
        $int = Generators::frequency(
            [3, Generators::choose(1, 200)],
            [1, Generators::choose(-3, 0)],
            [1, Generators::elements([PHP_INT_MAX, PHP_INT_MIN, ApiConstants::PAGINATION_MAX_PAGE, ApiConstants::PAGINATION_MAX_PAGE + 1,
                ApiConstants::PAGINATION_MAX, ApiConstants::PAGINATION_MAX + 1])],
        );
        $text = Generators::map(
            static fn (array $p): string => $p[0].$p[1].$p[2].$p[3],
            Generators::tuple(
                Generators::elements(['', '', '', ' ', "\t", "\n", "\v", "\f", "\u{A0}", "\0"]),
                Generators::elements(['', '', '', '+', '-', '0', '00']),
                Generators::oneOf(
                    Generators::map(static fn (int $n): string => (string) $n, $int),
                    Generators::elements(['0', '1.0', '1.5', '1e3', '0x1A', '1_0', '٥', '5٥', 'abc', '9223372036854775808', '99999999999999999999', ''])
                ),
                Generators::elements(['', '', '', ' ', "\n", "\v", "\f", "\0", 'x', '.0']),
            )
        );

        return Generators::frequency(
            [5, $text],
            [3, $int],
            [2, Generators::elements([true, false, null, 5.0, 1.5, 1.0e3, -0.0, 1.0e15, 1.0e300, [], ['1'], [5], ['a' => 1]])],
        );
    }

    /** What the global middleware leaves of a value (TrimStrings, then ConvertEmptyStringsToNull). */
    private static function throughMiddleware(Request $request): Request
    {
        $trimmed = (new TrimStrings)->handle($request, static fn (Request $r) => $r);
        /** @var Request $trimmed */
        $out = (new ConvertEmptyStringsToNull)->handle($trimmed, static fn (Request $r) => $r);

        return $out;
    }

    private static function request(string $name, mixed $value, bool $json): Request
    {
        if ($json) {
            return Request::create('/api/probe', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                json_encode([$name => $value], JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
        }

        // a query string holds text (or a list of text: ?per_page[]=1)
        $query = is_array($value) ? array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $value)
            : (is_bool($value) ? ($value ? '1' : '') : (is_scalar($value) ? (string) $value : null));

        return Request::create('/api/probe', 'GET', $query === null ? [] : [$name => $query]);
    }

    /**
     * The positive integer a value names, null for "absent" (the default), false for "refuse" -
     * from the statement above. $value is what the middleware left.
     */
    private static function positiveInteger(mixed $value, int $max): int|false|null
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value >= 1 && $value <= $max ? $value : false;
        }
        if (is_string($value) && preg_match('/\A\+?([1-9][0-9]*)\z/', $value, $m) === 1) {
            $digits = $m[1];
            $limit = (string) $max;
            $fits = strlen($digits) < strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) <= 0);

            return $fits ? (int) $digits : false;
        }

        return false;
    }

    #[Test]
    public function pagination_accepts_exactly_the_positive_integers_in_range(): void
    {
        $this->property(400)->forAll(self::value(), Generators::bool(), Generators::choose(1, 50), Generators::choose(1, 150))
            ->then(function (mixed $value, bool $json, int $default, int $max): void {
                foreach (['perPage', 'page'] as $method) {
                    $name = $method === 'perPage' ? 'per_page' : 'page';
                    $request = self::throughMiddleware(self::request($name, $value, $json));
                    $sent = $request->input($name);
                    $want = self::positiveInteger($sent, $method === 'page' ? ApiConstants::PAGINATION_MAX_PAGE : PHP_INT_MAX);
                    $label = "$method(".self::show($value).($json ? ' as JSON' : ' in the query').', after the middleware '.self::show($sent).')';
                    try {
                        $got = $method === 'perPage' ? Pagination::perPage($request, $default, $max) : Pagination::page($request);
                    } catch (ValidationException) {
                        $this->assertFalse($want, "$label refused");

                        continue;
                    } catch (Throwable $e) {
                        $this->fail("$label threw ".get_class($e).': '.$e->getMessage());
                    }
                    $this->assertNotFalse($want, "$label accepted as $got");
                    $this->assertSame($method === 'perPage' ? min($want ?? $default, $max) : ($want ?? 1), $got, $label);
                }
            });
    }

    #[Test]
    public function pagination_throws_nothing_but_validation_errors(): void
    {
        $this->property(300)->forAll(self::value(), Generators::bool())
            ->then(function (mixed $value, bool $json): void {
                foreach (['perPage' => 'per_page', 'page' => 'page'] as $method => $name) {
                    try {
                        $this->assertIsInt(Pagination::$method(self::request($name, $value, $json))); // no middleware: a direct caller
                    } catch (ValidationException) {
                        $this->addToAssertionCount(1); // a 422
                    } catch (Throwable $e) {
                        $this->fail("$method(".self::show($value).') without the middleware threw '.get_class($e).': '.$e->getMessage());
                    }
                }
            });
    }

    // ------------------------------------------------------------------ ConsoleOption

    private function command(array $options): Command
    {
        $command = new class extends Command
        {
            protected $signature = 'probe:whole-number {--days=} {--ids=*}';

            public function handle(): int
            {
                return self::SUCCESS;
            }
        };
        $command->setLaravel($this->app);
        $command->setInput(new ArrayInput($options, $command->getDefinition()));

        return $command;
    }

    /** Option text: digits (leading zeros too) and near misses; null for the option given bare. */
    private static function optionValue(): Generator
    {
        return Generators::frequency(
            [4, Generators::map(static fn (array $p): string => $p[0].$p[1].$p[2],
                Generators::tuple(
                    Generators::elements(['', '', '', '0', '00', '+', '-', ' ', "\t"]),
                    Generators::oneOf(
                        Generators::map(static fn (int $n): string => (string) $n, Generators::choose(0, 100000)),
                        Generators::elements([(string) PHP_INT_MAX, '9223372036854775808', '00009223372036854775807', '18446744073709551616',
                            '1.5', '1e3', '0x10', '٣', '1_0', 'abc', ''])
                    ),
                    Generators::elements(['', '', '', ' ', "\n", '.0', 'd', "\0"]),
                ))],
            [1, Generators::elements([null, '', '0', '000'])],
        );
    }

    /** The whole number option text names, null for the default, false for "refuse" (from the statement). */
    private static function wholeNumber(?string $text): int|false|null
    {
        if ($text === null || $text === '') {
            return null;
        }
        if (! ctype_digit($text)) {
            return false;
        }
        $digits = ltrim($text, '0');
        if ($digits === '') {
            return 0;
        }
        $limit = (string) PHP_INT_MAX;
        $fits = strlen($digits) < strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) <= 0);

        return $fits ? (int) $digits : false;
    }

    #[Test]
    public function console_option_accepts_exactly_the_whole_numbers(): void
    {
        $this->property(400)->forAll(self::optionValue(), Generators::bool(), Generators::choose(0, 90))
            ->then(function (?string $text, bool $given, int $default): void {
                $options = $given || $text !== null ? ['--days' => $text] : [];
                $want = self::wholeNumber($text);
                try {
                    $got = ConsoleOption::wholeNumber($this->command($options), 'days', $default);
                } catch (InvalidArgumentException $e) {
                    $this->assertFalse($want, '--days='.self::show($text).' refused');
                    $this->assertStringContainsString('--days', $e->getMessage());

                    return;
                }
                $this->assertNotFalse($want, '--days='.self::show($text).' accepted as '.$got);
                $this->assertSame($want ?? $default, $got, '--days='.self::show($text));
            });
    }

    #[Test]
    public function an_array_option_is_refused(): void
    {
        $this->property(50)->forAll(Generators::seq(Generators::elements(['1', '7', '', 'x'])))
            ->then(function (array $ids): void {
                try {
                    $got = ConsoleOption::wholeNumber($this->command(['--ids' => $ids]), 'ids', 30);
                    $this->fail('--ids='.self::show($ids).' accepted as '.$got);
                } catch (InvalidArgumentException $e) {
                    $this->assertStringContainsString('--ids', $e->getMessage());
                }
            });
    }

    // ------------------------------------------------------------------ regressions (found 2026-11-30)

    /** A JSON true was read as 1, 5.0 as 5 and 1e3 as 1000 (capped): Laravel's integer rule casts them. */
    #[Test]
    public function json_booleans_and_fractions_are_not_page_sizes(): void
    {
        foreach ([true, 5.0, 1.0e3] as $value) {
            foreach (['perPage' => 'per_page', 'page' => 'page'] as $method => $name) {
                try {
                    $got = Pagination::$method(self::throughMiddleware(self::request($name, $value, true)));
                    $this->fail("$method(".self::show($value).') accepted as '.$got);
                } catch (ValidationException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    /** "\f5" is numeric to PHP but not to Brick\Math (min:1): a NumberFormatException, a 500. */
    #[Test]
    public function text_brick_math_cannot_read_is_a_validation_error(): void
    {
        foreach (["\f5", "5\f", "\f5\f"] as $value) {
            foreach (['perPage' => 'per_page', 'page' => 'page'] as $method => $name) {
                try {
                    Pagination::$method(self::request($name, $value, false));
                    $this->fail("$method(".self::show($value).') accepted');
                } catch (ValidationException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }
}
