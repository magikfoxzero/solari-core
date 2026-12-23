<?php

namespace NewSolari\Core\Support;

/**
 * CSV for data exports, with spreadsheet formula injection neutralised.
 *
 * A cell such as =HYPERLINK("http://evil","click") or @SUM(A1:A9) in an exported CSV runs as a
 * formula when the file is opened in Excel or LibreOffice. escapeCell() prefixes such cells with a
 * single quote (OWASP "CSV Injection"), so the spreadsheet shows the text instead of running it.
 *
 * It does not depend on league/csv: several services do not install it, and their exporters fell
 * back to plain fputcsv(), which escaped nothing (the League branches escaped nothing either until
 * some gained an EscapeFormula formatter, which also turned negative amounts such as -5.00 into text).
 *
 * This one builder replaces the per-module CSV code (League Writer branch + fputcsv fallback) of:
 *   blocknotes        BlockNotePlugin::rowsToCsv
 *   broadcast-messages, budgets, entities, events, files, folders, hypotheses, inventory-objects,
 *   login-banners, motives, notes, people, places, private-messages, prompts, receipts,
 *   reference-materials, tags, tasks   (each <Module>Plugin::convertToCsv)
 *   youtube-transcripts   TranscriptExporter::exportToCsv (plain fputcsv; its sanitizeForCsv()
 *                     escaped only the transcript texts, so YouTube titles and channel names ran)
 * Not routed through it yet (code owned elsewhere): invoices InvoicesController::export, whose
 * escapeCsvField() escapes the two free-text columns.
 */
final class CsvExport
{
    /**
     * A cell a spreadsheet may read as a formula: optional leading whitespace (spreadsheets skip
     * it: " =1+1" runs), then = + - @ | { (the invoices exporter's rule) or their full-width forms
     * ＝ ＋ － ＠ ｜ ｛ (U+FF1D U+FF0B U+FF0D U+FF20 U+FF5C U+FF5B: spreadsheets with East Asian
     * input settings may read them as the ASCII ones). Whitespace includes every Unicode space
     * (\p{Z}: NBSP, U+1680, U+2000-U+200A, U+2028, U+2029, U+202F, U+205F, U+3000; PCRE's \s
     * adds U+0085 and U+180E). The frontend's exportFile.ts escapeCsvCell() lists the same set.
     *
     * The run of blanks is possessive (*+: no blank is a trigger, so it matches the same cells):
     * with a plain * a cell of 1,000,000 blanks and no trigger backtracked over every one, hit
     * pcre.backtrack_limit, and the error branch below escaped a cell that needs nothing, which
     * exportFile.ts leaves alone (found by CsvExportPropertyTest, 2026-11-29).
     */
    private const FORMULA_PATTERN = '/^[\s\p{Z}]*+[=+\-@|{\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}\x{FF5C}\x{FF5B}]/u';

    /**
     * Build RFC 4180 CSV: the header line, then one line per row, each ending in "\n".
     * Every cell (header included) goes through escapeCell().
     *
     * @param  array<int, mixed>  $header
     * @param  iterable<iterable<mixed>>  $rows
     */
    public static function fromRows(array $header, iterable $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Failed to open a temporary stream for CSV export');
        }

        try {
            self::writeRow($stream, $header);
            foreach ($rows as $row) {
                self::writeRow($stream, $row);
            }

            rewind($stream);

            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * The number of records in a CSV text, as a CSV reader reads them (RFC 4180, as fromRows()
     * writes them): a quoted cell's line breaks stay in that cell, a blank line is no record. The
     * header line, if any, counts as one. Counting the newlines of the text instead made a cell with
     * a line break an extra row (MiniAppControllerTrait::exportWithPlugin()'s row_count, BLK-2's
     * finding of 2026-12-05).
     */
    public static function recordCount(string $csv): int
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Failed to open a temporary stream to read a CSV');
        }

        try {
            fwrite($stream, $csv);
            rewind($stream);
            $count = 0;
            // escape '' as fromRows() writes: a quote is only ever doubled
            while (($fields = fgetcsv($stream, null, ',', '"', '')) !== false) {
                if ($fields !== [null]) { // fgetcsv's blank line
                    $count++;
                }
            }

            return $count;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Neutralise one cell: a string a spreadsheet would read as a formula gets a leading '.
     *
     * Escaped: a cell starting with TAB or CR, and one whose first non-blank character is
     * = + - @ | { or a full-width ＝ ＋ － ＠ ｜ ｛ (FORMULA_PATTERN: "  =1+1" and "＝1+1" run too).
     * Genuine numbers are left alone so they stay numbers in the spreadsheet: ints and floats,
     * and numeric strings such as "-5.00" or "+3" (decimal casts, negative amounts, coordinates).
     * A string that merely starts like one, e.g. "-2+3+cmd|' /C calc'!A0", is not numeric and is
     * escaped. A cell that already looks escaped (' then a cell that would be escaped, e.g. a
     * typed "'=x") gets one more ', so unescapeCell() gives back exactly what was exported.
     * null becomes ''; bools, ints and finite floats pass through unchanged for fputcsv. INF,
     * -INF and NAN become the text fputcsv would write and are escaped like text: "-INF" runs
     * as a formula (found by CsvExportPropertyTest, 2026-11-29).
     */
    public static function escapeCell(mixed $value): mixed
    {
        if ($value === null) {
            return '';
        }

        if ($value instanceof \Stringable) {
            $value = (string) $value; // Carbon dates etc.: fputcsv would cast them the same way
        } elseif (is_float($value) && ! is_finite($value)) {
            // 'INF', '-INF', 'NAN', as fputcsv writes them (NAN spelt out: PHP 8.5 warns on turning it into text)
            $value = is_nan($value) ? 'NAN' : (string) $value;
        }

        if (! is_string($value) || ! self::needsEscape($value)) {
            return $value;
        }

        return "'".$value;
    }

    /**
     * The inverse of escapeCell() for a cell read back from a CSV (an import of an export): one
     * leading ' is removed when what follows it is a cell escapeCell() would have escaped
     * ("'-10mm drill bit" → "-10mm drill bit", "''=x" → "'=x"). Any other cell, including a
     * leading ' before plain text ("'already quoted"), is returned unchanged.
     */
    public static function unescapeCell(string $value): string
    {
        if ($value !== '' && $value[0] === "'" && self::needsEscape(substr($value, 1))) {
            return substr($value, 1);
        }

        return $value;
    }

    private static function needsEscape(string $value): bool
    {
        // ' before a cell that needs escaping looks escaped already, so it needs one more '
        $value = ltrim($value, "'");
        if ($value === '') {
            return false;
        }

        if ($value[0] === "\t" || $value[0] === "\r") {
            return true;
        }

        $formula = preg_match(self::FORMULA_PATTERN, $value);
        if ($formula === false) {
            // Not valid UTF-8: match what a spreadsheet's decoder shows, each invalid sequence
            // replaced (mb_scrub), so "\u{2003}=1\xFF" is caught behind any Unicode space. The
            // byte pattern this replaced knew only NBSP and U+3000 (CsvExportPropertyTest).
            $formula = preg_match(self::FORMULA_PATTERN, mb_scrub($value, 'UTF-8'));
        }
        if ($formula !== 1) {
            return $formula === false; // a regex error: escape (unescapeCell() agrees either way)
        }

        // a real number (" -5", "+3", "-1.5e3") stays a number
        return ! is_numeric($value);
    }

    /**
     * @param  resource  $stream
     * @param  iterable<mixed>  $row
     */
    private static function writeRow($stream, iterable $row): void
    {
        $cells = [];
        foreach ($row as $cell) {
            $escaped = self::escapeCell($cell);
            // what escapeCell() passes through unchanged and fputcsv() cannot write (an array, an
            // object that is not Stringable) was its "Array to string conversion"; our own data
            if (! is_scalar($escaped)) {
                throw new \InvalidArgumentException('A CSV cell must be a scalar, null or Stringable, '.get_debug_type($escaped).' given');
            }
            $cells[] = $escaped;
        }

        // escape '' turns off fputcsv's backslash escape (not RFC 4180): a quote is only ever doubled
        if (fputcsv($stream, $cells, ',', '"', '') === false) {
            throw new \RuntimeException('Failed to write a CSV row');
        }
    }
}
