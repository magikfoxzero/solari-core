<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Eris\Generator;
use Eris\Generators;
use League\Csv\Reader;
use NewSolari\Core\Support\CsvExport;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Properties of CsvExport (every module's CSV export) over generated cells: formula triggers
 * (= + - @ | { and full-width ＝ ＋ － ＠ ｜ ｛) behind leading ASCII whitespace and every \p{Z}
 * character, TAB/CR, typed quotes, numeric strings in every PHP is_numeric shape, quotes, commas,
 * CR/LF, NUL, BOM, invalid UTF-8 (truncated sequences included), ints, floats (INF/NAN too),
 * null, bools and Stringables.
 *
 *  - unescapeCell(escapeCell(x)) === x for every string;
 *  - what is written for a cell never starts with TAB or CR, nor (after optional whitespace /
 *    \p{Z}) with a trigger, unless it is a real number left exactly as it was;
 *  - a string gets the ' exactly when it needs it (nothing is escaped for nothing);
 *  - real numbers (ints, finite floats, numeric strings) are left unchanged (a numeric string
 *    starting with TAB or CR is escaped: TAB/CR first is always escaped);
 *  - fromRows() read back with League's Reader (RFC 4180: setEscape('')) + unescapeCell() gives
 *    the cells as fputcsv casts them (null and false '', true '1', numbers as PHP prints them).
 *
 * The checker is independent of CsvExport's regexes: it decodes UTF-8 itself (an invalid
 * sequence is U+FFFD, as a spreadsheet's decoder shows it) and lists the blanks and triggers as
 * code points. Blanks = ASCII whitespace + \p{Z} (Zs, Zl, Zp). CsvExport's PCRE \s also counts
 * U+0085 and U+180E, so it escapes a little more than the checker demands; that is allowed.
 *
 * Reading back: includeInputBOM() (League drops a leading U+FEFF of the first cell by default:
 * the CSV holds it, a default reader loses it; export headers are fixed names, so no export is
 * affected) and includeEmptyRecords() (a row of one empty cell is an empty line, which a default
 * reader skips, and which reads back as [] — the same line as a row of no cells).
 *
 * Exhaustively for one-character leads: every Unicode scalar value before '=1', 'x', '5' and
 * '-5' is escaped exactly as the checker says (this pins PCRE's \s, which exportFile.ts copies).
 *
 * The golden corpus (verification/pbt/fixtures/csv-golden.json) is what escapeCell()/fromRows()
 * give for a fixed list of valid-UTF-8 cells, plus the code-point scan's lists; the frontend's
 * exportFile.property.test.ts checks that escapeCsvCell()/csvCell()/rowsToCsv() agree with it.
 * PBT_REGENERATE_CSV_GOLDEN=1 rewrites it.
 */
class CsvExportPropertyTest extends PropertyTestCase
{
    /** ASCII whitespace + \p{Z} (Zs, Zl, Zp), as code points. */
    private const BLANK_CPS = [0x09, 0x0A, 0x0B, 0x0C, 0x0D, 0x20, 0xA0, 0x1680,
        0x2000, 0x2001, 0x2002, 0x2003, 0x2004, 0x2005, 0x2006, 0x2007, 0x2008, 0x2009, 0x200A,
        0x2028, 0x2029, 0x202F, 0x205F, 0x3000];

    /** = + - @ | { and their full-width forms. */
    private const TRIGGER_CPS = [0x3D, 0x2B, 0x2D, 0x40, 0x7C, 0x7B, 0xFF1D, 0xFF0B, 0xFF0D, 0xFF20, 0xFF5C, 0xFF5B];

    public const BLANKS = [' ', "\t", "\n", "\r", "\x0B", "\x0C", "\u{00A0}", "\u{1680}", "\u{2000}",
        "\u{2001}", "\u{2002}", "\u{2003}", "\u{2004}", "\u{2005}", "\u{2006}", "\u{2007}", "\u{2008}",
        "\u{2009}", "\u{200A}", "\u{2028}", "\u{2029}", "\u{202F}", "\u{205F}", "\u{3000}"];

    /** Characters next to the blanks that are not \p{Z}, or are blank only to PCRE. */
    public const NEAR_BLANKS = ["\u{0085}", "\u{180E}", "\u{FEFF}", "\u{200B}", "\u{2060}", "\0"];

    public const TRIGGERS = ['=', '+', '-', '@', '|', '{', "\u{FF1D}", "\u{FF0B}", "\u{FF0D}", "\u{FF20}", "\u{FF5C}", "\u{FF5B}"];

    /** Invalid UTF-8: stray bytes, truncated sequences (of U+2003, U+3000, a full-width form), overlong '=', a surrogate. */
    public const BAD_BYTES = ["\xFF", "\x80", "\xC2", "\xE2\x80", "\xE3\x80", "\xEF\xBC", "\xC0\xBD", "\xED\xA0\x80", "\xF4\x90\x80\x80"];

    public const TEXT = ['a', 'cmd', 'SUM(A1)', 'HYPERLINK("http://x","y")', '1+1', '5', '.5', 'e3', ',', ';', '"', '""',
        "'", '\\', '\\"', "\r\n", "\n", "\r", ' ', "\t", 'é', '日本', '😀', "\u{FF1D}", 'x y'];

    #[Test]
    public function unescape_undoes_escape_for_every_string(): void
    {
        $this->property(500)->forAll(self::cellString())->then(function (string $x): void {
            $escaped = CsvExport::escapeCell($x);
            $this->assertSame($x, CsvExport::unescapeCell($escaped), 'unescapeCell(escapeCell(x)) !== x for x = '.self::show($x).', escaped '.self::show($escaped));
        });
    }

    #[Test]
    public function no_cell_is_written_as_a_formula(): void
    {
        $this->property(500)->forAll(self::cellValue())->then(function ($x): void {
            $text = self::written(CsvExport::escapeCell($x));
            if (! self::startsLikeFormula($text)) {
                $this->assertTrue(true);

                return;
            }
            $this->assertFalse($text[0] === "\t" || $text[0] === "\r", 'written with TAB/CR first: '.self::show($text).' for x = '.self::show($x));
            $this->assertTrue(self::isRealNumber($text) && $text === self::written($x),
                'written as a formula: '.self::show($text).' for x = '.self::show($x));
        });
    }

    /**
     * Exactly the cells that need it get the ': after the typed quotes, TAB/CR first, or blanks
     * (here with PCRE's U+0085 and U+180E) then a trigger in what a decoder reads, and not a
     * number. Nothing else changes (an invalid byte alone does not make a cell a formula).
     */
    #[Test]
    public function exactly_the_cells_that_need_it_are_escaped(): void
    {
        $this->property(500)->forAll(self::cellString())->then(function (string $x): void {
            $needs = self::needsEscape($x);
            $this->assertSame($needs ? "'".$x : $x, CsvExport::escapeCell($x), ($needs ? 'not escaped: ' : 'escaped for nothing: ').self::show($x));
        });
    }

    /**
     * The same, exhaustively for one-character leads: every Unicode scalar value c before each
     * probe ('=1', 'x', '5', '-5'). The generators draw blanks from lists; this covers every code
     * point, so CsvExport treating any other one as a blank or a trigger fails here, and so does
     * a PCRE upgrade that changes what \s matches (exportFile.ts would then have to follow; the
     * golden corpus holds these lists for it). Only blanks, triggers, TAB, CR and ' can give
     * the checker anything to escape, so only those are worked out by it.
     */
    #[Test]
    public function every_code_point_as_a_lead_is_escaped_as_the_checker_says(): void
    {
        $candidates = array_values(array_unique([...self::BLANK_CPS, 0x85, 0x180E, ...self::TRIGGER_CPS, 0x27]));
        sort($candidates);
        $hex = static fn (array $cps): string => implode(' ', array_map(static fn (int $cp): string => sprintf('%04X', $cp), $cps));
        foreach (self::escapedLeads() as $probe => $actual) {
            $probe = (string) $probe; // '5' and '-5' are int keys
            $expected = array_values(array_filter($candidates, static fn (int $cp): bool => self::needsEscape(mb_chr($cp, 'UTF-8').$probe)));
            $this->assertSame($hex($expected), $hex($actual), 'the code points c for which escapeCell(c.'.self::show($probe).') is escaped');
        }
    }

    #[Test]
    public function real_numbers_are_left_unchanged(): void
    {
        $this->property(400)->forAll(self::realNumber())->then(function ($x): void {
            $escaped = CsvExport::escapeCell($x);
            if (is_string($x) && ($x[0] === "\t" || $x[0] === "\r")) {
                $this->assertSame("'".$x, $escaped, 'TAB/CR first must be escaped, number or not: '.self::show($x));

                return;
            }
            $this->assertSame($x, $escaped, 'a real number changed: '.self::show($x).' became '.self::show($escaped));
        });
    }

    /** The checker's number rule is PHP's is_numeric (so "real number" means one thing here). */
    #[Test]
    public function the_checkers_number_rule_is_is_numeric(): void
    {
        $this->property(400)->forAll(Generators::oneOf(self::cellString(), self::realNumberString()))->then(function (string $x): void {
            $this->assertSame(is_numeric($x), self::isRealNumber($x), 'is_numeric and the checker disagree on '.self::show($x));
        });
    }

    #[Test]
    public function a_csv_read_back_gives_the_original_cells(): void
    {
        $row = Generators::seq(self::cellValue());
        // rows, cells and pieces each up to 30 (Eris's default 200 made tables of 200 x 200 cells);
        // no shrinking: Eris 1.3 throws "This GeneratedValueOptions is empty" shrinking a seq of
        // seqs of frequency(), which would hide the failing table behind a LogicException
        $this->property(200)->forAll($row, Generators::seq($row))->withMaxSize(30)->disableShrinking()->then(function (array $header, array $rows): void {
            $csv = CsvExport::fromRows($header, $rows);
            $records = iterator_to_array(
                Reader::fromString($csv)->setEscape('')->includeInputBOM()->includeEmptyRecords()->getRecords(),
                false,
            );
            $expected = array_map(static function (array $row): array {
                $cells = array_map(self::written(...), $row);

                return $cells === [''] ? [] : $cells; // one empty cell is an empty line
            }, [$header, ...$rows]);
            $read = array_map(static fn (array $record): array => array_map(
                static fn ($cell) => CsvExport::unescapeCell((string) $cell),
                $record,
            ), $records);
            $this->assertSame($expected, $read, 'CSV '.self::show($csv).' of header '.self::show($header).' rows '.self::show($rows));
        });
    }

    /**
     * Counterexamples the properties found (2026-11-29), kept as fixed cases:
     *  - "\u{2003}=1\xFF": invalid UTF-8 made the /u pattern fail, and the byte fallback knew only
     *    NBSP and U+3000 as blanks, so a formula behind any other \p{Z} space went out as is;
     *  - -INF: fputcsv writes a float as PHP prints it, "-INF", which a spreadsheet runs;
     *  - 1,000,000 blanks then "x": the blank run backtracked into pcre.backtrack_limit and the
     *    regex-error branch escaped it (exportFile.ts does not); the run is possessive now.
     */
    #[Test]
    public function the_counterexamples_found_stay_fixed(): void
    {
        foreach (["\u{2003}=1\xFF", "\u{2028}+1\xFF", "\u{1680}@x\xC2", "\u{202F}\u{FF1D}1\xE2\x80", "' \u{2009}-x\xFF"] as $cell) {
            $this->assertSame("'".$cell, CsvExport::escapeCell($cell), self::show($cell));
            $this->assertSame($cell, CsvExport::unescapeCell("'".$cell), self::show($cell));
        }
        $this->assertSame("'-INF", CsvExport::escapeCell(-INF));
        $this->assertSame('INF', CsvExport::escapeCell(INF));
        $this->assertSame('NAN', CsvExport::escapeCell(NAN));
        $this->assertSame("'-INF\n", CsvExport::fromRows([-INF], []));
        // still left alone: invalid UTF-8 without a formula, and a number
        $this->assertSame("\u{2003}a\xFF", CsvExport::escapeCell("\u{2003}a\xFF"));
        $this->assertSame(-5.5, CsvExport::escapeCell(-5.5));

        // 1,000,000 blanks and no trigger (found by the mutant "regex error -> plain", which survived:
        // the pattern backtracked over every blank, hit pcre.backtrack_limit, and the error branch
        // escaped a cell that needs nothing, which exportFile.ts leaves alone); with a trigger it is
        // escaped, as before
        foreach ([' ', "\u{2003}"] as $blank) {
            $run = str_repeat($blank, 1000000);
            $this->assertTrue(CsvExport::escapeCell($run.'x') === $run.'x', '1,000,000 x '.self::show($blank).' then x: escaped for nothing');
            $this->assertTrue(CsvExport::escapeCell($run.'=1') === "'".$run.'=1', '1,000,000 x '.self::show($blank).' then =1: not escaped');
            $this->assertTrue(CsvExport::unescapeCell("'".$run.'=1') === $run.'=1', 'unescape of the escaped =1');
        }
    }

    /**
     * The fixture both suites read: escapeCell() of every corpus cell and fromRows() of a few
     * tables. It must equal what CsvExport gives now; PBT_REGENERATE_CSV_GOLDEN=1 rewrites it.
     */
    #[Test]
    public function the_golden_corpus_is_what_CsvExport_writes_now(): void
    {
        $path = self::goldenPath();
        $json = self::goldenJson();
        if (getenv('PBT_REGENERATE_CSV_GOLDEN') === '1') {
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }
            json_decode($json, true, 512, JSON_THROW_ON_ERROR); // valid before it replaces anything
            file_put_contents($path.'.tmp', $json);
            if (is_file($path)) { // keep the file's owner and mode (the test runs as root in docker)
                @chown($path.'.tmp', fileowner($path));
                @chgrp($path.'.tmp', filegroup($path));
                @chmod($path.'.tmp', fileperms($path) & 0777);
            }
            rename($path.'.tmp', $path);
        }
        $this->assertFileExists($path);
        $this->assertSame($json, file_get_contents($path),
            'verification/pbt/fixtures/csv-golden.json is not what CsvExport writes now: regenerate it '
            .'(PBT_REGENERATE_CSV_GOLDEN=1, see verification/README.md) and make the frontend\'s csvCell agree');
    }

    // ---------------------------------------------------------------- generators

    /** Any cell text: formula-shaped (blanks/quotes, a head, a tail), numeric, or pieces. */
    public static function cellString(): Generator
    {
        return Generators::frequency(
            [5, self::formulaShaped()],
            [2, self::realNumberString()],
            [3, self::numberBehindBlanks()],
            [2, self::pieces()],
            [1, Generators::string()],
        );
    }

    /**
     * A number right behind / before a non-ASCII blank (" -5" is a number, NBSP + "-5" is not:
     * is_numeric() knows ASCII whitespace only), or behind a run of blanks.
     */
    public static function numberBehindBlanks(): Generator
    {
        $unicode = array_values(array_filter([...self::BLANKS, ...self::NEAR_BLANKS], static fn (string $c): bool => strlen($c) > 1));

        return Generators::map(
            static fn (array $t): string => $t[0].$t[1].$t[2].$t[3],
            Generators::tuple(
                Generators::frequency(
                    [4, Generators::elements($unicode)],
                    [1, Generators::map(static fn (array $b): string => implode('', $b), Generators::seq(Generators::elements([...self::BLANKS, ...self::NEAR_BLANKS])))],
                ),
                Generators::elements(['-', '+', '-', '']),
                Generators::frequency([3, Generators::elements(['5', '0', '.5', '1e3', '42.0', '5.'])], [1, self::realNumberString()]),
                Generators::elements(['', '', '', ' ', "\n", ...$unicode]),
            ),
        );
    }

    /** blanks / near-blanks / quotes / bad bytes, then a trigger (mostly), then any pieces */
    public static function formulaShaped(): Generator
    {
        return Generators::map(
            static fn (array $t): string => implode('', $t[0]).$t[1].$t[2],
            Generators::tuple(
                Generators::seq(Generators::frequency(
                    [6, Generators::elements(self::BLANKS)],
                    [2, Generators::elements(self::NEAR_BLANKS)],
                    [2, Generators::elements(["'", "''"])],
                    [1, Generators::elements(self::BAD_BYTES)],
                )),
                Generators::frequency(
                    [6, Generators::elements(self::TRIGGERS)],
                    [1, Generators::elements(['5', '.', 'a', '"', "'", "\0", "\xFF", '-5', '+3', '-.5e1', '-0x1A', '-INF'])],
                ),
                self::pieces(),
            ),
        );
    }

    public static function pieces(): Generator
    {
        return Generators::map(
            static fn (array $parts): string => implode('', $parts),
            Generators::seq(Generators::frequency(
                [6, Generators::elements(self::TEXT)],
                [2, Generators::elements(self::BLANKS)],
                [2, Generators::elements(self::TRIGGERS)],
                [1, Generators::elements(self::NEAR_BLANKS)],
                [1, Generators::elements(self::BAD_BYTES)],
            )),
        );
    }

    /** A string in one of PHP's numeric shapes: [ws][sign](digits[.digits]|.digits)[exponent][ws]. */
    public static function realNumberString(): Generator
    {
        $ws = ['', '', ' ', '  ', "\t", "\n", "\r", "\x0B", "\x0C", "\n "];

        return Generators::map(
            static function (array $t): string {
                [$lead, $sign, $int, $frac, $exp, $trail] = $t;
                if ($int === '' && ($frac === '' || $frac === '.')) {
                    $int = '0';
                }

                return $lead.$sign.$int.$frac.$exp.$trail;
            },
            Generators::tuple(
                Generators::elements($ws),
                Generators::elements(['', '', '-', '+']),
                Generators::frequency([3, Generators::elements(['0', '5', '42', '007', '', '9999999999999999999999'])], [1, Generators::map('strval', Generators::nat())]),
                Generators::elements(['', '', '.', '.5', '.25', '.000']),
                Generators::elements(['', '', 'e5', 'E-3', 'e+10', 'e0']),
                Generators::elements($ws),
            ),
        );
    }

    /** Real numbers: ints, finite floats, numeric strings. */
    public static function realNumber(): Generator
    {
        return Generators::frequency(
            [3, self::realNumberString()],
            [2, Generators::int()],
            [2, Generators::float()],
            [1, Generators::elements([0, -1, PHP_INT_MIN, PHP_INT_MAX, -0.0, 1e25, -1e-10, -5.5, PHP_FLOAT_MAX, -PHP_FLOAT_MIN])],
        );
    }

    /** Any value an exporter passes: mostly text, also null, numbers (INF/NAN too), bools, Stringables. */
    public static function cellValue(): Generator
    {
        return Generators::frequency(
            [10, self::cellString()],
            [1, Generators::constant(null)],
            [1, Generators::int()],
            [1, Generators::float()],
            [2, Generators::elements([-INF, INF, NAN, -0.0, 1e25, -1e-10, 0.1, -5.5])],
            [1, Generators::bool()],
            [1, Generators::map(static fn (string $s) => new CsvCellStringable($s), self::cellString())],
        );
    }

    // ---------------------------------------------------------------- the checker

    /** What fputcsv writes for a value escapeCell() returned. */
    public static function written(mixed $value): string
    {
        return match (true) {
            $value === null, $value === false => '',
            $value === true => '1',
            default => (is_float($value) && is_nan($value) ? 'NAN' : (string) $value),
        };
    }

    /**
     * Does the string need the '? After the typed quotes: TAB/CR first, or blanks (with PCRE's
     * U+0085 and U+180E) then a trigger in what a decoder reads, and not a number.
     */
    public static function needsEscape(string $x): bool
    {
        $v = ltrim($x, "'");

        return $v !== '' && ($v[0] === "\t" || $v[0] === "\r"
            || (self::startsLikeFormula($v, [0x85, 0x180E]) && ! self::isRealNumber($v)));
    }

    /** What follows each one-character lead in the code-point scan. */
    public const LEAD_PROBES = ['=1', 'x', '5', '-5'];

    /** @var array<string, list<int>>|null */
    private static ?array $escapedLeads = null;

    /**
     * For each probe, the code points c (every Unicode scalar value: U+0000-U+10FFFF without the
     * surrogates) for which escapeCell(c.probe) adds the '. About 1 s.
     *
     * @return array<string, list<int>>
     */
    public static function escapedLeads(): array
    {
        if (self::$escapedLeads === null) {
            $escaped = array_fill_keys(self::LEAD_PROBES, []);
            for ($cp = 0; $cp <= 0x10FFFF; $cp++) {
                if ($cp === 0xD800) {
                    $cp = 0xE000;
                }
                $c = mb_chr($cp, 'UTF-8');
                foreach (self::LEAD_PROBES as $probe) {
                    if (CsvExport::escapeCell($c.$probe) !== $c.$probe) {
                        $escaped[$probe][] = $cp;
                    }
                }
            }
            self::$escapedLeads = $escaped;
        }

        return self::$escapedLeads;
    }

    /** PHP's numeric strings, written out: [ws][sign](digits[.digits]|.digits)[e[sign]digits][ws]. */
    public static function isRealNumber(string $text): bool
    {
        return preg_match('/^[ \t\n\r\x0B\x0C]*[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?[ \t\n\r\x0B\x0C]*$/D', $text) === 1;
    }

    /**
     * TAB or CR first, or a trigger as the first code point that is not a blank.
     *
     * @param  list<int>  $moreBlanks  code points to count as blanks too
     */
    public static function startsLikeFormula(string $text, array $moreBlanks = []): bool
    {
        if ($text === '') {
            return false;
        }
        if ($text[0] === "\t" || $text[0] === "\r") {
            return true;
        }
        $blanks = [...self::BLANK_CPS, ...$moreBlanks];
        foreach (self::codePoints($text) as $cp) {
            if (! in_array($cp, $blanks, true)) {
                return in_array($cp, self::TRIGGER_CPS, true);
            }
        }

        return false;
    }

    /**
     * The code points a UTF-8 decoder reads from $bytes, an invalid sequence as U+FFFD (one per
     * maximal invalid subpart; overlongs, surrogates and > U+10FFFF are invalid).
     *
     * @return \Generator<int>
     */
    public static function codePoints(string $bytes): \Generator
    {
        $n = strlen($bytes);
        $i = 0;
        while ($i < $n) {
            $b = ord($bytes[$i]);
            [$len, $min, $lo, $hi] = match (true) {
                $b < 0x80 => [1, 0, 0x80, 0xBF],
                $b >= 0xC2 && $b <= 0xDF => [2, 0x80, 0x80, 0xBF],
                $b === 0xE0 => [3, 0x800, 0xA0, 0xBF],
                $b === 0xED => [3, 0x800, 0x80, 0x9F],
                $b >= 0xE1 && $b <= 0xEF => [3, 0x800, 0x80, 0xBF],
                $b === 0xF0 => [4, 0x10000, 0x90, 0xBF],
                $b >= 0xF1 && $b <= 0xF3 => [4, 0x10000, 0x80, 0xBF],
                $b === 0xF4 => [4, 0x10000, 0x80, 0x8F],
                default => [0, 0, 0, 0],
            };
            if ($len === 1) {
                yield $b;
                $i++;

                continue;
            }
            if ($len === 0) {
                yield 0xFFFD;
                $i++;

                continue;
            }
            $cp = $b & (0xFF >> ($len + 1));
            $j = 1;
            for (; $j < $len; $j++) {
                if ($i + $j >= $n) {
                    break;
                }
                $c = ord($bytes[$i + $j]);
                [$l, $h] = $j === 1 ? [$lo, $hi] : [0x80, 0xBF];
                if ($c < $l || $c > $h) {
                    break;
                }
                $cp = ($cp << 6) | ($c & 0x3F);
            }
            if ($j < $len) {
                yield 0xFFFD;
                $i += $j;

                continue;
            }
            yield $cp;
            $i += $len;
        }
    }

    // ---------------------------------------------------------------- the golden corpus

    public static function goldenPath(): string
    {
        return dirname(__DIR__, 5).'/verification/pbt/fixtures/csv-golden.json';
    }

    /**
     * Deterministic (no Eris, no global RNG): hand-picked cells, every blank x head x tail, and
     * strings drawn from the pieces with a fixed LCG. Valid UTF-8 only (JSON cannot hold anything
     * else, and the frontend works on decoded text); invalid UTF-8 is covered by the properties.
     *
     * @return list<string>
     */
    public static function goldenCells(): array
    {
        $cells = ['', ' ', 'plain', 'a=b', "'", "''", "'plain", "'=x", "''=x", "' =1", "'-5", '-5', '-5.00', '+3', ' -5',
            '-5 ', "\n-5", "\x0B-5", "\x0C-5", "\t-5", "\r-5", "\t", "\r", "\r\n", "\n=1", '-1.5e3', '+.5e-3', '5.', '.5', '.',
            '-', '+', '-.', '-0x1A', '0x1A', 'INF', '-INF', 'NAN', '1e', '-1e', '-1e+', '1_000', '- 5', '+-5', '00', '-00.0e-00',
            '9999999999999999999999', '-9223372036854775808', "\u{00A0}-5", "5\u{00A0}", "-5\u{3000}",
            '=HYPERLINK("http://evil","click")', '+1+cmd|\' /C calc\'!A0', '-2+3+cmd|\' /C calc\'!A0', '@SUM(1+1)',
            "|cmd' /C calc'!A0", '{=1+1}', '-10mm drill bit', '@Garage', '+A12-77', '=Sign', 'say "hi"', '"', '""',
            'a,b', "two\nlines", 'C:\\path\\"quoted"', '\\', '\\"', "\0", "\0=1", "=\0", 'é=', '日本語', '😀=1',
            "\u{FEFF}=1", "\u{200B}=1", "\u{2060}=1", "\u{0085}=1", "\u{180E}=1", "\u{FEFF}", "a\u{2028}b"];
        $heads = [...self::TRIGGERS, "'", '5', '-5', '+3', '.5', 'a', '"', "\u{FEFF}"];
        $leads = ['', ' ', '  ', "\t", "\n", "\r", "\u{00A0}", "\u{2003}", "\u{2028}", "\u{3000}", "\u{1680}", "\u{0085}", "\u{180E}", "\u{FEFF}", "'", "' "];
        foreach ($leads as $lead) {
            foreach ($heads as $head) {
                foreach (['', '1+1', ' x'] as $tail) {
                    $cells[] = $lead.$head.$tail;
                }
            }
        }
        $pool = [...self::BLANKS, ...array_slice(self::NEAR_BLANKS, 0, 5), ...self::TRIGGERS, ...self::TEXT, "'", "'", '-5', '1e3'];
        $state = PropertyTestCase::DEFAULT_SEED;
        $next = static function (int $bound) use (&$state): int {
            $state = ($state * 1103515245 + 12345) & 0x7FFFFFFF;

            return intdiv($state, 7) % $bound;
        };
        for ($k = 0; $k < 250; $k++) {
            $s = '';
            for ($len = 1 + $next(6); $len > 0; $len--) {
                $s .= $pool[$next(count($pool))];
            }
            $cells[] = $s;
        }

        return array_values(array_unique($cells));
    }

    public static function goldenJson(): string
    {
        $cells = self::goldenCells();
        $lines = [];
        foreach ($cells as $cell) {
            $lines[] = '    '.self::encodeJson(['input' => $cell, 'escaped' => CsvExport::escapeCell($cell)]);
        }
        $tables = [];
        $chunks = array_chunk($cells, 12);
        foreach ([1, 2, 3, 4, 7, 11, 23, 37] as $t => $pick) {
            $chunk = $chunks[$pick % count($chunks)];
            $width = 1 + $t % 4;
            $header = array_slice(['ID', 'Title', ' =Total', 'Notes'], 0, $width);
            $rows = array_map(static fn (array $r): array => array_pad($r, $width, null), array_chunk($chunk, $width));
            $rows[] = array_slice(array_pad([$t, null], $width, ''), 0, $width);
            if ($width === 1) {
                $rows[] = ['']; // a one-column row with an empty cell: an empty line
            }
            $tables[] = '    '.self::encodeJson(['header' => $header, 'rows' => $rows, 'csv' => CsvExport::fromRows($header, $rows)]);
        }

        $leads = [];
        foreach (self::escapedLeads() as $probe => $cps) {
            $leads[] = '    '.self::encodeJson((string) $probe).': '.self::encodeJson($cps); // '5' and '-5' are int keys
        }

        return "{\n"
            .'  "about": '.self::encodeJson('Generated by webos/packages/core/tests/Property/CsvExportPropertyTest.php (PBT_REGENERATE_CSV_GOLDEN=1); do not edit. leads[probe] = every code point c (U+0000-U+10FFFF, no surrogates) for which CsvExport::escapeCell(c . probe) adds the quote; escaped = CsvExport::escapeCell(input); csv = CsvExport::fromRows(header, rows). Valid UTF-8 only. Checked by that test and by frontend/src/api/exportFile.property.test.ts.').",\n"
            ."  \"leads\": {\n".implode(",\n", $leads)."\n  },\n"
            ."  \"cells\": [\n".implode(",\n", $lines)."\n  ],\n"
            ."  \"tables\": [\n".implode(",\n", $tables)."\n  ]\n"
            ."}\n";
    }

    private static function encodeJson(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}

/** A Stringable cell (Carbon dates etc. in real exports). */
final class CsvCellStringable implements \Stringable
{
    public function __construct(public readonly string $text)
    {
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
