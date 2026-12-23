<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Support/RefreshDatabaseWithProbeTables.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Tests\Support\RefreshDatabaseWithProbeTables;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every archive table can hold its table's rows (CORE-22; CORE-REL, 2026-12-02; FIXUP-2, 2026-12-02):
 * ArchiveService copies a row's columns as they are (record_id as original_record_id) and adds
 * archived_at and archived_by. Checked for every table archive.tables configures and every other
 * table that has a <table>_archive (a dependant found by foreign key or naming convention is archived
 * into it too):
 *
 *  - the archive has every column of the table;
 *  - none of the archive's own NOT NULL columns without a default is missing from the table;
 *  - a column the table lets be NULL is nullable in the archive too;
 *  - on MySQL (SQLite reports no sizes and enforces none), the archive's column holds every value of
 *    the table's: an integer at least as wide (signed if the table's is), a string at least as long,
 *    a text at least as large, a decimal with as many digits on each side of the point; any other
 *    type the same (or datetime for a timestamp, longtext for json).
 *
 * A table that does not fit fails every archive of its rows (a failure counted per record; before
 * 2026-12-02 the run then never ended). The problems known today are pinned by their exact text in
 * KNOWN, with whose they are: any other problem (a column added to a table but not to its archive, a
 * new archive table, another problem of a known table) fails the test.
 */
class ArchiveTablesFitTest extends TestCase
{
    use RefreshDatabaseWithProbeTables;

    private const METADATA = ['archive_id', 'original_record_id', 'archived_at', 'archived_by'];

    /**
     * Problems known today, each owned by another engineer or the module's owner (reported): the
     * problem's exact text => whose it is. (entity_relationships_archive.created_by, NOT NULL while the
     * table's is nullable: fixed by core's 2026_12_02_000100 migration, FIXUP-4.)
     *
     * @var array<string, string>
     */
    private const KNOWN = [
    ];

    /** The probe tables, for the test of the check only (the first test lists every table). */
    protected function probeTables(): array
    {
        if ($this->name() !== 'test_the_check_reports_each_kind_of_misfit') {
            return [];
        }

        return [
            'fit_probe_bad' => function (Blueprint $t): void {
                $t->string('record_id', 36)->primary();
                $t->string('kept', 36);
                $t->string('dropped')->nullable();
                $t->string('maybe', 36)->nullable();
                $t->bigInteger('big');
                $t->unsignedInteger('counter');
                $t->string('label', 200);
                $t->text('body');
                $t->decimal('amount', 12, 2);
                $t->boolean('deleted')->default(false);
            },
            'fit_probe_bad_archive' => function (Blueprint $t): void {
                $t->bigIncrements('archive_id');
                $t->string('original_record_id', 36);
                $t->string('kept', 36);
                $t->string('maybe', 36);
                $t->integer('big');
                $t->integer('counter');
                $t->string('label', 50);
                $t->string('body');
                $t->decimal('amount', 10, 2);
                $t->string('own_required', 36);
                $t->string('own_defaulted')->default('x');
                $t->string('own_nullable')->nullable();
                $t->boolean('deleted')->default(false);
                $t->timestamp('archived_at')->useCurrent();
                $t->string('archived_by', 64)->default('system-archive-daemon');
            },
            'fit_probe_good' => function (Blueprint $t): void {
                $t->string('record_id', 36)->primary();
                $t->string('name', 36);
                $t->integer('count');
                $t->unsignedInteger('counter');
                $t->string('label', 200)->nullable();
                $t->json('meta')->nullable();
                $t->timestamp('seen_at')->nullable();
                $t->decimal('amount', 10, 2);
                $t->boolean('deleted')->default(false);
            },
            'fit_probe_good_archive' => function (Blueprint $t): void {
                $t->bigIncrements('archive_id');
                $t->string('original_record_id', 36);
                $t->string('name')->nullable();
                $t->bigInteger('count');
                $t->bigInteger('counter');
                $t->text('label')->nullable();
                $t->longText('meta')->nullable();
                $t->dateTime('seen_at')->nullable();
                $t->decimal('amount', 14, 4);
                $t->string('own_nullable')->nullable();
                $t->boolean('deleted')->default(false);
                $t->timestamp('archived_at')->useCurrent();
                $t->string('archived_by', 64)->default('system-archive-daemon');
            },
        ];
    }

    #[Test]
    public function test_every_archive_table_can_hold_its_tables_rows(): void
    {
        // (an entry with enabled false is never archived: it only says what a purge takes, as support_tickets')
        $tables = array_map('strval', array_keys(array_filter(config('archive.tables'), fn (array $entry): bool => $entry['enabled'] ?? true)));
        $listing = Schema::getTableListing(Schema::getCurrentSchemaName(), false);
        foreach ($listing as $name) {
            if (str_ends_with($name, '_archive') && in_array(substr($name, 0, -8), $listing, true)) {
                $tables[] = substr($name, 0, -8);
            }
        }

        $problems = [];
        $checked = 0;
        foreach (array_unique($tables) as $table) {
            if (! Schema::hasTable($table)) {
                continue; // a configured table this app does not have (ArchiveService skips it)
            }
            if (! Schema::hasTable($table.'_archive')) {
                $problems[] = "{$table}: no {$table}_archive";

                continue;
            }
            $checked++;
            array_push($problems, ...$this->problemsOf($table));
        }

        $this->assertGreaterThan(10, $checked, 'the configured tables were found');
        $unexpected = array_values(array_diff($problems, array_keys(self::KNOWN)));
        $this->assertSame([], $unexpected, 'archive tables that cannot hold their tables\' rows: ArchiveService fails every archive of such a row');
        $known = array_values(array_intersect($problems, array_keys(self::KNOWN)));
        if ($known !== []) {
            $this->markTestIncomplete('Known (reported to their owners): archive tables that cannot hold their '
                .'tables\' rows, so those rows are never archived: '.implode('; ', array_map(
                    fn (string $p): string => $p.' ('.self::KNOWN[$p].')', $known)));
        }
    }

    /**
     * The check itself: probe tables with one misfit of each kind are reported, each exactly once,
     * and an archive wider than its table in every way is not (the tables: probeTables()).
     */
    #[Test]
    public function test_the_check_reports_each_kind_of_misfit(): void
    {
        $expected = [
            'fit_probe_bad_archive lacks dropped',
            'fit_probe_bad_archive.maybe is NOT NULL and fit_probe_bad.maybe is nullable',
            'fit_probe_bad_archive.own_required is NOT NULL without a default and fit_probe_bad has no own_required',
        ];
        if (self::reportsSizes()) {
            $expected = [...$expected,
                'fit_probe_bad_archive.big is int, fit_probe_bad.big is bigint',
                'fit_probe_bad_archive.counter is int, fit_probe_bad.counter is int unsigned',
                'fit_probe_bad_archive.label is varchar(50), fit_probe_bad.label is varchar(200)',
                'fit_probe_bad_archive.body is varchar(255), fit_probe_bad.body is text',
                'fit_probe_bad_archive.amount is decimal(10,2), fit_probe_bad.amount is decimal(12,2)',
            ];
        }
        $this->assertEqualsCanonicalizing($expected, $this->problemsOf('fit_probe_bad'));
        $this->assertSame([], $this->problemsOf('fit_probe_good'));
    }

    /**
     * Why <table>_archive cannot hold every row of <table>.
     *
     * @return list<string>
     */
    private function problemsOf(string $table): array
    {
        $source = [];
        foreach (Schema::getColumns($table) as $column) {
            $source[ArrayShape::string($column, 'name')] = $column;
        }
        $archive = [];
        foreach (Schema::getColumns($table.'_archive') as $column) {
            $archive[ArrayShape::string($column, 'name')] = $column;
        }

        $problems = [];
        $missing = array_diff(array_keys($source), array_keys($archive), ['record_id']);
        sort($missing); // the same text on every driver (a column added ->after() is not last on MySQL)
        if ($missing !== []) {
            $problems[] = "{$table}_archive lacks ".implode(', ', $missing);
        }
        foreach ($archive as $name => $column) {
            $required = ($column['nullable'] ?? true) === false;
            if (! isset($source[$name])) {
                if (! in_array($name, self::METADATA, true) && $required && ($column['default'] ?? null) === null) {
                    $problems[] = "{$table}_archive.{$name} is NOT NULL without a default and {$table} has no {$name}";
                }

                continue;
            }
            if ($required && ($source[$name]['nullable'] ?? true) === true) {
                $problems[] = "{$table}_archive.{$name} is NOT NULL and {$table}.{$name} is nullable";
            }
            if (self::reportsSizes()) {
                $sourceType = strtolower(ArrayShape::string($source[$name], 'type'));
                $archiveType = strtolower(ArrayShape::string($column, 'type'));
                if (! self::holds($archiveType, $sourceType)) {
                    $problems[] = "{$table}_archive.{$name} is {$archiveType}, {$table}.{$name} is {$sourceType}";
                }
            }
        }

        return $problems;
    }

    /** MySQL reports (and enforces) column sizes; SQLite does neither. */
    private static function reportsSizes(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /** Whether a MySQL column of type $archive holds every value a column of type $source can. */
    private static function holds(string $archive, string $source): bool
    {
        if ($archive === $source) {
            return true;
        }
        $a = self::capacity($archive);
        $s = self::capacity($source);
        if ($a === null || $s === null) {
            return ($source === 'timestamp' && $archive === 'datetime')
                || ($source === 'json' && $archive === 'longtext');
        }

        return match ($s[0].'>'.$a[0]) {
            'int>int', 'decimal>decimal', 'chars>chars', 'bytes>bytes' => $a[1] >= $s[1] && $a[2] >= $s[2],
            'chars>bytes' => $a[1] >= 4 * $s[1], // utf8mb4: up to 4 bytes a character
            'enum>chars' => $a[1] >= $s[1],
            'enum>bytes' => $a[1] >= 4 * $s[1],
            default => false,
        };
    }

    /**
     * What a MySQL column type holds, as [kind, size, size2]: an integer's magnitude bits and whether
     * it holds negatives (1/0); a decimal's digits before and after the point; a char/varchar's
     * characters; a text's bytes; an enum's longest value. Null: a type compared as written.
     *
     * @return array{string, int, int}|null
     */
    private static function capacity(string $type): ?array
    {
        if (preg_match('/^(tinyint|smallint|mediumint|int|integer|bigint)(\(\d+\))?( unsigned)?( zerofill)?$/', $type, $m) === 1) {
            $bits = ['tinyint' => 8, 'smallint' => 16, 'mediumint' => 24, 'int' => 32, 'integer' => 32, 'bigint' => 64][$m[1]];
            $unsigned = ($m[3] ?? '') !== '';

            return ['int', $unsigned ? $bits : $bits - 1, $unsigned ? 0 : 1];
        }
        if (preg_match('/^decimal\((\d+),(\d+)\)( unsigned)?$/', $type, $m) === 1) {
            return ['decimal', (int) $m[1] - (int) $m[2], (int) $m[2]];
        }
        if (preg_match('/^(var)?char\((\d+)\)$/', $type, $m) === 1) {
            return ['chars', (int) $m[2], 0];
        }
        $texts = ['tinytext' => 255, 'text' => 65535, 'mediumtext' => 16777215, 'longtext' => 4294967295];
        if (isset($texts[$type])) {
            return ['bytes', $texts[$type], 0];
        }
        if (preg_match('/^enum\((.*)\)$/', $type, $m) === 1) {
            $longest = 0;
            foreach (str_getcsv($m[1], ',', "'", '\\') as $value) {
                $longest = max($longest, mb_strlen((string) $value));
            }

            return ['enum', $longest, 0];
        }

        return null;
    }
}
