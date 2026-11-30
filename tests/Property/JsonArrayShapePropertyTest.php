<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Eris\Generator;
use Eris\Generators;
use Illuminate\Support\Arr;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\Json;
use NewSolari\Core\Support\MalformedDataException;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;
use stdClass;
use Throwable;

/**
 * Json and ArrayShape (the level-10 narrowing helpers) over generated data:
 *
 *  - Json never fails with anything but MalformedDataException, whatever the text (no
 *    JsonException, TypeError or ValueError reaches the caller), and what it accepts is exactly
 *    json_decode()'s result;
 *  - decodeObject / decodeList accept exactly the JSON objects (with non-numeric keys) / arrays;
 *    an object key is numeric exactly when it is the canonical decimal text of an int (PHP's
 *    array-key rule, checked by an independent regex: '7' and '-1' are, '07', '-0', '1.5', ' 1'
 *    and '9223372036854775808' are not);
 *  - decode*(json_encode(x)) === x for every JSON-shaped array x (zero fractions kept), and
 *    decoding is stable: decode(encode(decode(t))) === decode(t) for every text t accepted;
 *  - every ArrayShape read returns the stored value exactly when it has the read's type (null or
 *    missing for the OrNull reads), and otherwise throws MalformedDataException with the caller's
 *    origin: no coercion, no TypeError. numeric() / numericOrNull() take exactly an int, a float
 *    or a numeric string (PHP 8's grammar, written out below: blanks around, a sign, digits with
 *    an optional fraction, an optional exponent), as a float; number() never takes a string;
 *  - a dot path reads exactly what Laravel's Arr::get() finds (the literal key first, else one
 *    segment per level), and reading 'a.b' equals reading 'b' of the array at 'a'; an int key
 *    reads what its decimal text reads; a refusal names the full path.
 */
class JsonArrayShapePropertyTest extends PropertyTestCase
{
    private const SCALARS = [0, 1, -1, 7, PHP_INT_MAX, 0.5, -0.0, 1.0e10, '', '0', '1', '5', 'abc', 'é', 'true', true, false, null,
        ' 7', '7 ', '1e3', '.5', '5.', '-0', '+1', '0x1A', '1_000', '12.50', "\t12.50\n", 'INF', 'NAN', '1e', '٣', "\f7", "\v7", '7a', '- 1', '1e999'];

    private const KEYS = ['a', 'b', 'id', '0', '7', 'x.y', ''];

    /** Every ArrayShape read. */
    private const READS = ['string', 'stringOrNull', 'int', 'intOrNull', 'number', 'numberOrNull', 'numeric', 'numericOrNull',
        'bool', 'boolOrNull', 'array', 'object', 'objectOrNull', 'list', 'stringList', 'objectList'];

    /** PHP 8's numeric strings (is_numeric), from the language's grammar: WS* [+-]? (LNUM | DNUM) EXPONENT? WS*. */
    private const NUMERIC_TEXT = '/\A[ \t\n\r\v\f]*[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?[ \t\n\r\v\f]*\z/';

    /** The text of an int PHP turns into an int array key: canonical decimal, no sign on zero. */
    private const INT_KEY = '/\A(?:0|-?[1-9][0-9]*)\z/';

    #[Test]
    public function json_fails_only_with_malformed_data(): void
    {
        $this->property(300)->forAll(self::text(), Generators::elements(['decodeArray', 'decodeObject', 'decodeList']))
            ->then(function (string $text, string $method): void {
                try {
                    $value = Json::$method($text, DataOrigin::Upstream);
                } catch (MalformedDataException $e) {
                    $this->assertSame(DataOrigin::Upstream, $e->origin);

                    return;
                } catch (Throwable $e) {
                    $this->fail("$method(".self::show($text).') threw '.get_class($e).': '.$e->getMessage());
                }
                $this->assertSame(json_decode($text, true), $value, "$method(".self::show($text).')');
            });
    }

    #[Test]
    public function decode_object_and_list_accept_exactly_their_shape(): void
    {
        $this->property(300)->forAll(self::tree())->withMaxSize(8)
            ->then(function (mixed $tree): void {
                $json = json_encode($tree, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
                $decoded = json_decode($json, true);
                $isObject = str_starts_with($json, '{') && is_array($decoded) && array_filter(array_keys($decoded), 'is_int') === [];
                $isList = str_starts_with($json, '[');
                $this->assertSame($isObject, self::accepts(fn () => Json::decodeObject($json)), 'decodeObject '.$json);
                $this->assertSame($isList, self::accepts(fn () => Json::decodeList($json)), 'decodeList '.$json);
                $this->assertSame(is_array($decoded), self::accepts(fn () => Json::decodeArray($json)), 'decodeArray '.$json);
            });
    }

    #[Test]
    public function reads_return_exactly_the_values_of_their_type(): void
    {
        $this->property(500)->forAll(self::array(), Generators::elements(self::KEYS), Generators::elements(self::READS),
            Generators::elements(DataOrigin::cases()))->withMaxSize(8)
            ->then(function (array $data, string $key, string $read, DataOrigin $origin): void {
                $exists = array_key_exists($key, $data);
                $value = $exists ? $data[$key] : null;
                if (! $exists && str_contains($key, '.')) {
                    return; // dot paths: the unit test covers them
                }
                $want = self::expected($read, $exists, $value);
                try {
                    $got = ArrayShape::$read($data, $key, $origin);
                } catch (MalformedDataException $e) {
                    $this->assertNull($want, "$read('$key') refused ".self::show($value).' but should return it');
                    $this->assertSame($origin, $e->origin);
                    // the key, or for a list read the element: key.index
                    $this->assertMatchesRegularExpression('/^'.preg_quote($key, '/').'(\.\d+)?$/', $e->path);

                    return;
                } catch (Throwable $e) {
                    $this->fail("$read('$key') on ".self::show($value).' threw '.get_class($e).': '.$e->getMessage());
                }
                $this->assertNotNull($want, "$read('$key') accepted ".self::show($value));
                $this->assertSame($want[0], $got, "$read('$key') on ".self::show($value));
            });
    }

    #[Test]
    public function an_object_is_a_record_exactly_when_no_key_is_an_ints_text(): void
    {
        $this->property(300)->forAll(Generators::seq(Generators::tuple(self::objectKey(), Generators::elements(self::SCALARS))))
            ->then(function (array $pairs): void {
                // the object's text by hand (a PHP array would turn '7' into 7 before encoding)
                $members = [];
                $numeric = [];
                $expected = [];
                foreach ($pairs as [$key, $value]) {
                    $members[] = json_encode($key, JSON_THROW_ON_ERROR).':'.json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
                    $isInt = preg_match(self::INT_KEY, $key) === 1 && self::fitsInt(ltrim($key, '-'), str_starts_with($key, '-'));
                    if ($isInt) {
                        $numeric[] = $key;
                    }
                    $expected[$key] = $value; // a repeated key: the last value, at the first one's place (as json_decode)
                    // the regex is PHP's own array-key rule
                    $this->assertSame($isInt, is_int(array_key_last(array_filter($expected, static fn ($k): bool => (string) $k === $key, ARRAY_FILTER_USE_KEY))),
                        'INT_KEY / fitsInt against PHP for '.self::show($key));
                }
                $json = '{'.implode(',', $members).'}';
                try {
                    $record = Json::decodeObject($json);
                } catch (MalformedDataException $e) {
                    $this->assertNotSame([], $numeric, 'decodeObject refused '.$json);
                    // keys 0..n-1 in order decode to a list: refused as an array (path '')
                    $this->assertContains($e->path, [...$numeric, ''], 'the refusal names a numeric key');

                    return;
                }
                $this->assertSame([], $numeric, 'decodeObject accepted the numeric key(s) of '.$json);
                $this->assertSame($expected, $record, $json);
            });
    }

    #[Test]
    public function decoding_round_trips_with_json_encode(): void
    {
        $this->property(300)->forAll(self::tree())->withMaxSize(10)
            ->then(function (mixed $tree): void {
                if (! is_array($tree)) {
                    $tree = [$tree];
                }
                $json = json_encode($tree, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
                $this->assertSame($tree, Json::decodeArray($json), 'decodeArray('.$json.')');
                if (array_is_list($tree)) {
                    $this->assertSame($tree, Json::decodeList($json), 'decodeList('.$json.')');
                }
                if ($tree === [] || array_filter(array_keys($tree), 'is_int') === []) {
                    // [] goes out as an object here: json_encode() writes an empty PHP array as []
                    $asObject = $tree === [] ? '{}' : $json;
                    $this->assertSame($tree, Json::decodeObject($asObject), 'decodeObject('.$asObject.')');
                }
                // the text side: what was accepted decodes to itself again
                foreach (['decodeArray', 'decodeObject', 'decodeList'] as $method) {
                    try {
                        $once = Json::$method($json);
                    } catch (MalformedDataException) {
                        continue;
                    }
                    $again = json_encode($once, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
                    $this->assertSame($once, Json::decodeArray($again), "$method($json) re-encoded");
                }
            });
    }

    #[Test]
    public function an_empty_object_is_no_list_and_an_empty_list_no_object(): void
    {
        $blank = Generators::elements(['', ' ', "\n", "\t\r\n ", '  ']);
        $this->property(50)->forAll($blank, Generators::elements(['{}', '[]', '{ }', "[\n]"]), $blank)
            ->then(function (string $before, string $empty, string $after): void {
                $json = $before.$empty.$after;
                $isObject = str_starts_with(ltrim($empty), '{');
                $this->assertSame([], Json::decodeArray($json));
                $this->assertSame($isObject, self::accepts(fn () => Json::decodeObject($json)), 'decodeObject('.self::show($json).')');
                $this->assertSame(! $isObject, self::accepts(fn () => Json::decodeList($json)), 'decodeList('.self::show($json).')');
            });
    }

    #[Test]
    public function numeric_takes_exactly_numbers_and_their_text(): void
    {
        $this->property(500)->forAll(self::numericish(), Generators::elements(DataOrigin::cases()))
            ->then(function (mixed $value, DataOrigin $origin): void {
                $data = ['n' => $value];
                $isNumber = is_int($value) || is_float($value);
                $isText = is_string($value) && preg_match(self::NUMERIC_TEXT, $value) === 1;
                foreach (['numeric', 'numericOrNull', 'number', 'numberOrNull'] as $read) {
                    $accepts = $isNumber || ($isText && str_starts_with($read, 'numeric')) || ($value === null && str_ends_with($read, 'OrNull'));
                    try {
                        $got = ArrayShape::$read($data, 'n', $origin);
                    } catch (MalformedDataException $e) {
                        $this->assertFalse($accepts, "$read refused ".self::show($value));
                        $this->assertSame($origin, $e->origin);
                        $this->assertSame('n', $e->path);

                        continue;
                    } catch (Throwable $e) {
                        $this->fail("$read(".self::show($value).') threw '.get_class($e));
                    }
                    $this->assertTrue($accepts, "$read accepted ".self::show($value));
                    if ($value === null) {
                        $this->assertNull($got);
                    } else {
                        $this->assertIsFloat($got);
                        $this->assertSame((float) $value, $got, "$read(".self::show($value).')');
                    }
                }
                $this->assertSame(is_numeric($value) && ! is_bool($value), $isNumber || $isText, 'the grammar above is is_numeric(): '.self::show($value));
            });
    }

    #[Test]
    public function dot_paths_read_like_nested_access(): void
    {
        $this->property(400)->forAll(self::array(), Generators::oneOf(self::path(), Generators::choose(0, 2147483647)), Generators::elements(self::READS))
            ->then(function (array $data, array|int $path, string $read): void {
                // a path of KEYS, or (from a seed) one that mostly follows the data's own keys
                $segments = is_array($path) ? $path : self::pathInto($data, $path);
                $key = implode('.', $segments);
                $missing = new stdClass;
                $found = Arr::get($data, $key, $missing);
                $want = self::expected($read, $found !== $missing, $found === $missing ? null : $found);
                $got = self::readOrRefusal($read, $data, $key);
                if ($want === null) {
                    $this->assertInstanceOf(MalformedDataException::class, $got, "$read('$key') on ".self::show($data));
                    $this->assertMatchesRegularExpression('/^'.preg_quote($key, '/').'(\.\d+)?$/', $got->path);
                    if ($got->path === $key) {
                        // the refusal says whether the path led nowhere or to a value of another type
                        $this->assertStringEndsWith(', '.($found === $missing ? 'nothing' : get_debug_type($found)).' given.', $got->getMessage(),
                            "$read('$key') on ".self::show($data));
                    }
                } else {
                    $this->assertNotInstanceOf(MalformedDataException::class, $got, "$read('$key') on ".self::show($data));
                    $this->assertSame($want[0], $got, "$read('$key') on ".self::show($data));
                }

                // 'a.b.c' is 'c' of the array at 'a.b' (when 'a.b.c' is not a key of its own, and no
                // segment holds a dot: 'x.y' as one segment is two to a dot path)
                $dotted = array_filter($segments, static fn (string $s): bool => str_contains($s, '.'));
                if (count($segments) > 1 && $dotted === [] && ! array_key_exists($key, $data)) {
                    $last = (string) array_pop($segments);
                    $parentKey = implode('.', $segments);
                    $parent = self::readOrRefusal('array', $data, $parentKey);
                    $nested = is_array($parent) ? self::readOrRefusal($read, $parent, $last) : null;
                    if ($nested instanceof MalformedDataException || $nested === null) {
                        $this->assertTrue($got instanceof MalformedDataException || ($got === null && str_ends_with($read, 'OrNull')),
                            "$read('$key') read ".self::outcome($got).' where the nested read gave nothing');
                    } else {
                        $this->assertSame($nested, $got, "$read('$key') against $read('$last') of '$parentKey'");
                    }
                }

                // an int key reads what its text reads
                if (preg_match(self::INT_KEY, $key) === 1 && self::fitsInt(ltrim($key, '-'), str_starts_with($key, '-'))) {
                    $asInt = self::readOrRefusal($read, $data, (int) $key);
                    $this->assertSame(self::outcome($got), self::outcome($asInt), "$read($key) as int and as text");
                }
            });
    }

    /** A read's outcome as text: the value shown, or "refused (path)". */
    private static function outcome(mixed $got): string
    {
        return $got instanceof MalformedDataException ? 'refused ('.$got->path.')' : self::show($got);
    }

    /** A read's value, or the MalformedDataException it threw (any other throwable fails the test). */
    private static function readOrRefusal(string $read, array $data, string|int $key): mixed
    {
        try {
            return ArrayShape::$read($data, $key, DataOrigin::Upstream);
        } catch (MalformedDataException $e) {
            return $e;
        }
    }

    /** Whether the digits $d (no sign) are an int's: up to PHP_INT_MAX, or PHP_INT_MIN's when negative. */
    private static function fitsInt(string $d, bool $negative): bool
    {
        $limit = $negative ? '9223372036854775808' : (string) PHP_INT_MAX;

        return strlen($d) < strlen($limit) || (strlen($d) === strlen($limit) && strcmp($d, $limit) <= 0);
    }

    /**
     * What a read should return ([value]) or null when it should refuse — written from the
     * definitions, independently of ArrayShape's code.
     *
     * @return array{mixed}|null
     */
    private static function expected(string $read, bool $exists, mixed $v): ?array
    {
        $nullable = str_ends_with($read, 'OrNull');
        if ($nullable && $v === null) {
            return [null];
        }
        $base = $nullable ? substr($read, 0, -6) : $read;
        $isRecord = static fn (mixed $x): bool => is_array($x) && array_filter(array_keys($x), 'is_int') === [];
        $ok = $exists && match ($base) {
            'string' => is_string($v),
            'int' => is_int($v),
            'number' => is_int($v) || is_float($v),
            'numeric' => is_int($v) || is_float($v) || (is_string($v) && preg_match(self::NUMERIC_TEXT, $v) === 1),
            'bool' => is_bool($v),
            'array' => is_array($v),
            'object' => $isRecord($v),
            'list' => is_array($v) && array_is_list($v),
            'stringList' => is_array($v) && array_is_list($v) && array_filter($v, 'is_string') === $v,
            'objectList' => is_array($v) && array_is_list($v) && array_filter($v, $isRecord) === $v,
        };
        if (! $ok) {
            return null;
        }

        return [$base === 'number' || $base === 'numeric' ? (float) $v : $v];
    }

    private static function accepts(callable $f): bool
    {
        try {
            $f();

            return true;
        } catch (MalformedDataException) {
            return false;
        }
    }

    /** Text: JSON of generated data, the same cut short or with a byte changed, and arbitrary bytes. */
    private static function text(): Generator
    {
        $json = Generators::map(static fn (mixed $t): string => json_encode($t, JSON_THROW_ON_ERROR), self::tree());

        return Generators::frequency(
            [4, $json],
            [2, Generators::map(static fn (array $p): string => substr($p[0], 0, max(0, strlen($p[0]) - 1 - $p[1] % 4)),
                Generators::tuple($json, Generators::nat()))],
            [1, Generators::map(static fn (array $p): string => $p[0] === '' ? $p[0] : substr_replace($p[0], chr($p[1] % 256), $p[1] % strlen($p[0]), 1),
                Generators::tuple($json, Generators::nat()))],
            [1, Generators::elements(['', ' ', 'null', '"x"', '5', '{', '[', '{"a":1,}', "\xC3\x28", '{"a":"\ud800"}', str_repeat('[', 600).str_repeat(']', 600), "[1]\0"])],
        );
    }

    /** Object keys: words, ints' text, and text that only looks like an int. */
    private static function objectKey(): Generator
    {
        return Generators::elements(['a', 'id', '', 'x.y', 'é', '0', '7', '-1', '42', '-0', '01', '07', '+1', '1.5', ' 1', '1 ', '1e3', '0x1',
            '9223372036854775807', '9223372036854775808', '-9223372036854775808', '-9223372036854775809', '99999999999999999999']);
    }

    /** A path of 1-4 segments (a segment may itself hold a dot: 'x.y'). */
    private static function path(): Generator
    {
        $segment = Generators::elements(self::KEYS);

        return Generators::frequency(
            [3, Generators::tuple($segment)],
            [3, Generators::tuple($segment, $segment)],
            [2, Generators::tuple($segment, $segment, $segment)],
            [1, Generators::tuple($segment, $segment, $segment, $segment)],
        );
    }

    /**
     * 1-4 segments that mostly follow the data: at each level a key the array has (three times in
     * four), else one of KEYS, so dotted reads reach nested values (nulls too) often.
     *
     * @return list<string>
     */
    private static function pathInto(array $data, int $seed): array
    {
        $pick = self::picker($seed);
        $segments = [];
        $current = $data;
        for ($n = 1 + $pick(4); $n > 0; $n--) {
            $keys = is_array($current) ? array_keys($current) : [];
            $segment = $keys !== [] && $pick(4) !== 0 ? (string) $keys[$pick(count($keys))] : self::KEYS[$pick(count(self::KEYS))];
            $segments[] = $segment;
            $current = is_array($current) && array_key_exists($segment, $current) ? $current[$segment] : null;
        }

        return $segments;
    }

    /** @var list<string>|null */
    private static ?array $numericTexts = null;

    /**
     * Text around PHP's numeric grammar: every combination of blanks (ASCII and not), signs,
     * integer parts (Arabic-Indic digits, an underscore), fractions, exponents and junk.
     *
     * @return list<string>
     */
    private static function numericTexts(): array
    {
        if (self::$numericTexts === null) {
            $blanks = ['', ' ', "\t", "\n\r", "\v", "\f", "\0", "\u{A0}"];
            $texts = [];
            foreach ($blanks as $before) {
                foreach (['', '+', '-', '--', '+-'] as $sign) {
                    foreach (['', '0', '7', '12', '007', '٣', '1_0', '0x1A', 'INF'] as $int) {
                        foreach (['', '.', '.5', '.50', '..5', ',5'] as $fraction) {
                            foreach (['', 'e3', 'E-2', 'e+1', 'e', 'e1.5', 'x'] as $exponent) {
                                foreach ($blanks as $after) {
                                    $texts[] = $before.$sign.$int.$fraction.$exponent.$after;
                                }
                            }
                        }
                    }
                }
            }
            self::$numericTexts = array_values(array_unique($texts));
        }

        return self::$numericTexts;
    }

    #[Test]
    public function numeric_text_grammar_sweep(): void
    {
        // every combination once (deterministic): the grammar, is_numeric() and numeric() agree
        foreach (self::numericTexts() as $text) {
            $grammar = preg_match(self::NUMERIC_TEXT, $text) === 1;
            $this->assertSame(is_numeric($text), $grammar, 'NUMERIC_TEXT against is_numeric for '.self::show($text));
            try {
                $got = ArrayShape::numeric(['n' => $text], 'n');
                $this->assertTrue($grammar, 'numeric() accepted '.self::show($text));
                $this->assertSame((float) $text, $got);
            } catch (MalformedDataException) {
                $this->assertFalse($grammar, 'numeric() refused '.self::show($text));
            }
        }
    }

    /** A value for the number reads: numbers, near-numeric text, and other types. */
    private static function numericish(): Generator
    {
        return Generators::frequency(
            [6, Generators::map(static fn (int $i): string => self::numericTexts()[$i % count(self::numericTexts())], Generators::choose(0, PHP_INT_MAX))],
            [2, Generators::elements([0, 7, -3, PHP_INT_MAX, PHP_INT_MIN, 0.5, -0.0, 1.0e300, INF, -INF, 12.5])],
            [1, Generators::elements([null, true, false, [], ['7'], '', ' '])],
        );
    }

    /*
     * Data from one integer seed, decoded by a small LCG: Eris shrinks a tuple through the
     * cartesian product of its members' shrinks, and a failing case of nested seq(tuple(...)) trees
     * ran out of 1 GB while shrinking (2026-11-30, a dot-path mutant). A seed shrinks as one int;
     * seed 0 is the empty array / the first scalar, and a smaller seed is a smaller structure.
     */

    /** A map of up to 8 keys (KEYS) to trees. */
    private static function array(): Generator
    {
        return Generators::map(static function (int $seed): array {
            $pick = self::picker($seed);

            return self::mapFrom($pick, 3, $seed % 9);
        }, Generators::choose(0, 2147483647));
    }

    /** A scalar (SCALARS), a list or a map of them, nested up to 3 deep. */
    private static function tree(): Generator
    {
        return Generators::map(static fn (int $seed): mixed => self::treeFrom(self::picker($seed), 3, $seed), Generators::choose(0, 2147483647));
    }

    /** @return callable(int): int a choice in [0, n) per call, from the seed */
    private static function picker(int $seed): callable
    {
        $state = $seed % 2147483648;

        return static function (int $n) use (&$state): int {
            $state = ($state * 1103515245 + 12345) % 2147483648;

            return intdiv($state, 65536) % $n;
        };
    }

    private static function treeFrom(callable $pick, int $depth, int $seed = -1): mixed
    {
        $kind = $seed === 0 ? 0 : $pick(6);
        if ($depth === 0 || $kind <= 2) {
            return self::SCALARS[$seed === 0 ? 0 : $pick(count(self::SCALARS))];
        }
        if ($kind === 3) {
            $list = [];
            for ($i = $pick(4); $i > 0; $i--) {
                $list[] = self::treeFrom($pick, $depth - 1);
            }

            return $list;
        }

        return self::mapFrom($pick, $depth - 1, $pick(4));
    }

    private static function mapFrom(callable $pick, int $depth, int $size): array
    {
        $array = [];
        for ($i = 0; $i < $size; $i++) {
            $array[self::KEYS[$pick(count(self::KEYS))]] = self::treeFrom($pick, $depth);
        }

        return $array;
    }
}
