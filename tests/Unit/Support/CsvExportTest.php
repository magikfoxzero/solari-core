<?php

namespace NewSolari\Core\Tests\Unit\Support;

use NewSolari\Core\Support\CsvExport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CsvExport is the one CSV builder of every module export; it must neutralise cells that a
 * spreadsheet would run as formulas (CSV injection) and still write RFC 4180 CSV.
 */
class CsvExportTest extends TestCase
{
    public static function formulaCells(): array
    {
        return [
            'equals' => ['=HYPERLINK("http://evil","click")'],
            'plus' => ['+1+cmd|\' /C calc\'!A0'],
            'minus' => ['-2+3+cmd|\' /C calc\'!A0'],
            'at' => ['@SUM(1+1)*cmd|\' /C calc\'!A0'],
            'tab' => ["\t=1+1"],
            'carriage return' => ["\r=1+1"],
            'bare minus' => ['-'],
            'minus then text' => ['-abc'],
            // 2026-11-29 review: the invoices exporter's rule (^\s*[=+\-@|{]) and full-width forms
            'space then equals' => [' =1+1'],
            'spaces then at' => ['   @SUM(1+1)'],
            'newline then equals' => ["\n=1+1"],
            'nbsp then plus' => ["\u{00A0}+1+cmd"],
            'ideographic space then equals' => ["\u{3000}=1+1"],
            'pipe' => ["|cmd' /C calc'!A0"],
            'brace' => ['{=1+1}'],
            'full-width equals' => ['＝HYPERLINK("http://evil","click")'],
            'full-width plus' => ['＋1+1'],
            'full-width minus' => ['－1+1'],
            'full-width at' => ['＠SUM(1+1)'],
            'space then full-width equals' => [' ＝1+1'],
            'invalid utf-8 after equals' => ["=cmd\xFF"],
            'space and invalid utf-8' => [" =cmd\xFF"],
            'quote before a formula' => ["'=1+1"],
            'quote before a spaced formula' => ["' =1+1"],
        ];
    }

    #[DataProvider('formulaCells')]
    public function test_escape_cell_prefixes_formula_triggers(string $cell): void
    {
        $this->assertSame("'".$cell, CsvExport::escapeCell($cell));
    }

    public static function numericCells(): array
    {
        return [
            'negative decimal string' => ['-5.00'],
            'negative integer string' => ['-42'],
            'signed positive string' => ['+3'],
            'negative exponent string' => ['-1.5e3'],
            'negative coordinate' => ['-33.86880000'],
            'signed exponent string' => ['+1e3'],
            'spaced negative number' => [' -5'],
            'quote before a number' => ["'-5"],
        ];
    }

    #[DataProvider('numericCells')]
    public function test_escape_cell_leaves_numeric_strings_alone(string $cell): void
    {
        $this->assertSame($cell, CsvExport::escapeCell($cell));
    }

    public function test_escape_cell_leaves_numbers_and_plain_text_alone(): void
    {
        $this->assertSame(-5, CsvExport::escapeCell(-5));
        $this->assertSame(-5.5, CsvExport::escapeCell(-5.5));
        $this->assertSame(0, CsvExport::escapeCell(0));
        $this->assertSame('Plain title', CsvExport::escapeCell('Plain title'));
        $this->assertSame('a=b', CsvExport::escapeCell('a=b'));
        $this->assertSame('', CsvExport::escapeCell(''));
        $this->assertSame("'already quoted", CsvExport::escapeCell("'already quoted"));
    }

    public static function roundTripCells(): array
    {
        return [
            'drill bit' => ['-10mm drill bit'],
            'at location' => ['@Garage'],
            'serial' => ['+A12-77'],
            'equals' => ['=Sign'],
            'spaced formula' => [' =1+1'],
            'full-width' => ['＝1+1'],
            'tab' => ["\tindented"],
            'typed quote before a formula' => ["'=x"],
            'two typed quotes' => ["''@x"],
            'plain quote' => ["'already quoted"],
            'number' => ['-5.00'],
            'quote before a number' => ["'-5"],
            'plain' => ['Plain title'],
            'lone quote' => ["'"],
            'empty' => [''],
        ];
    }

    /**
     * Import reads back what export wrote: unescapeCell() undoes escapeCell() exactly (inventory
     * export → import used to keep the ', so every round trip added one).
     */
    #[DataProvider('roundTripCells')]
    public function test_unescape_cell_undoes_escape_cell(string $cell): void
    {
        $this->assertSame($cell, CsvExport::unescapeCell(CsvExport::escapeCell($cell)));

        $parsed = self::parse(CsvExport::fromRows(['A'], [[$cell]]));
        $this->assertSame($cell, CsvExport::unescapeCell((string) ($parsed[1][0] ?? '')));
    }

    public function test_unescape_cell_strips_one_quote_before_a_trigger_only(): void
    {
        $this->assertSame('-10mm drill bit', CsvExport::unescapeCell("'-10mm drill bit"));
        $this->assertSame("'=x", CsvExport::unescapeCell("''=x"));
        $this->assertSame("'already quoted", CsvExport::unescapeCell("'already quoted"));
        $this->assertSame("'-5", CsvExport::unescapeCell("'-5"));
        $this->assertSame('-5', CsvExport::unescapeCell('-5'));
        $this->assertSame("'", CsvExport::unescapeCell("'"));
    }

    public function test_escape_cell_maps_null_to_empty_and_keeps_bools(): void
    {
        $this->assertSame('', CsvExport::escapeCell(null));
        $this->assertTrue(CsvExport::escapeCell(true));
        $this->assertFalse(CsvExport::escapeCell(false));
    }

    public function test_escape_cell_casts_and_escapes_stringables(): void
    {
        $date = new class implements \Stringable {
            public function __toString(): string
            {
                return '2026-11-29 10:00:00';
            }
        };
        $hostile = new class implements \Stringable {
            public function __toString(): string
            {
                return '=1+1';
            }
        };

        $this->assertSame('2026-11-29 10:00:00', CsvExport::escapeCell($date));
        $this->assertSame("'=1+1", CsvExport::escapeCell($hostile));
    }

    public function test_from_rows_writes_header_and_escaped_rows(): void
    {
        $csv = CsvExport::fromRows(
            ['ID', 'Title', 'Amount', 'Public'],
            [
                ['r1', '=HYPERLINK("http://evil","click")', '-5.00', true],
                ['r2', 'Plain', -12, false],
                ['r3', null, 7.25, 'No'],
            ]
        );

        $this->assertSame(
            "ID,Title,Amount,Public\n"
            ."r1,\"'=HYPERLINK(\"\"http://evil\"\",\"\"click\"\")\",-5.00,1\n"
            ."r2,Plain,-12,\n"
            ."r3,,7.25,No\n",
            $csv
        );
    }

    public function test_from_rows_round_trips_quotes_newlines_and_backslashes(): void
    {
        $cells = ['say "hi"', "line one\nline two", 'C:\\path\\"quoted"', 'comma, inside', "\r=1+1"];

        $parsed = self::parse(CsvExport::fromRows(['A', 'B', 'C', 'D', 'E'], [$cells]));

        $this->assertSame(['A', 'B', 'C', 'D', 'E'], $parsed[0]);
        $this->assertSame(['say "hi"', "line one\nline two", 'C:\\path\\"quoted"', 'comma, inside', "'\r=1+1"], $parsed[1]);
        $this->assertCount(2, $parsed);
    }

    public function test_from_rows_accepts_generators_and_empty_input(): void
    {
        $rows = (function () {
            yield ['x', '@cmd'];
            yield ['y', 'ok'];
        })();

        $this->assertSame("K,V\nx,'@cmd\ny,ok\n", CsvExport::fromRows(['K', 'V'], $rows));
        $this->assertSame("K,V\n", CsvExport::fromRows(['K', 'V'], []));
    }

    /**
     * @return list<list<string|null>>
     */
    private static function parse(string $csv): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csv);
        rewind($stream);

        $rows = [];
        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }
}
