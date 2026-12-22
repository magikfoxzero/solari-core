<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Support/BuildsRows.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Tests\Support\BuildsRows;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every configured dependant of every archive.tables entry, at every depth, live and archived, goes with a
 * record's GDPR purge, counted, on the suite's real schema (every module's migrations; SQLite and MySQL) -
 * BACKLOG "MEDIUM (REVIEW-CORE2 MEDIUM-1, 2026-12-21)", C-GDPR 2026-12-22. Not only parent -> child pairs:
 * for each configured table, a record and below it, for each of its dependant tables (`cascade`, `purge_with`)
 * and theirs in turn, a live row naming it, an archived row naming it and an archived row naming its archived
 * row (the cases that stayed: seat_tables_archive and seat_assignments_archive kept guests' names, e-mails and
 * diets while the purge of their event plan answered success). The rows are built from the schema
 * (BuildsRows); a child names its parent by its own foreign keys to the parent's record_id, except those that
 * set null (the schema keeps such a row), and by the naming rule's column (<parent singular>_id), or by the
 * columns `purge_with` gives - read here from the database's catalogue, not through the code under test.
 */
class GdprPurgeTakesEveryLevelOfItsDependantsTest extends TestCase
{
    use BuildsRows;
    use RefreshDatabase;

    private int $seq = 0;

    /** @var list<array{table: string, columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete: string}>|null */
    private ?array $keys = null;

    #[Test]
    public function test_a_records_purge_deletes_every_level_of_its_dependants_live_and_archived(): void
    {
        // a purged file's stored bytes are deleted by the files service, queued (PurgeFileBytes): not here
        Queue::fake();
        $tables = config('archive.tables');
        $this->assertIsArray($tables);
        $problems = [];
        $depths = [];
        foreach (array_keys($tables) as $parent) {
            $parent = (string) $parent;
            if (! Schema::hasTable($parent) || $this->childrenOf($parent) === [] || isset($tables[$parent]['refuse_purge'])) {
                continue;
            }
            $id = 'chain-'.$parent;
            $this->buildRow($parent, ['record_id' => $id]);
            $built = [];
            $depths[$parent] = $this->buildBelow($parent, $id, null, [$parent], $built);

            $result = app(ArchiveService::class)->gdprPurge($parent, $id);

            if (! $result->success) {
                $problems[] = "{$parent}: {$result->message}";

                continue;
            }
            $left = array_values(array_filter($built, fn (array $row): bool => DB::table($row[0])->where($row[1], $row[2])->exists()));
            if ($left !== []) {
                $problems[] = "{$parent}: left ".implode(', ', array_map(fn (array $row): string => "{$row[0]}.{$row[1]}={$row[2]}", $left));
            }
            if ($result->cascadeDeleted !== count($built)) {
                $problems[] = "{$parent}: counted {$result->cascadeDeleted} of the ".count($built).' rows built below it';
            }
        }

        $this->assertSame([], $problems, 'configured dependants a GDPR purge leaves, or does not count');
        $this->assertGreaterThanOrEqual(20, count($depths), 'the configured tables with dependants were built');
        $this->assertGreaterThanOrEqual(3, max($depths), 'a chain three levels deep (event_plans -> seat_plans -> seat_tables -> seat_assignments)');
    }

    /**
     * Rows below $table's row $liveId (and its archived row $archivedId), for each dependant table not on $path;
     * each recorded in $built as [table, column, value]. Returns the depth built.
     *
     * @param  list<string>  $path
     * @param  list<array{string, string, string}>  $built
     */
    private function buildBelow(string $table, string $liveId, ?string $archivedId, array $path, array &$built): int
    {
        $depth = 0;
        foreach ($this->childrenOf($table) as [$child, $columns]) {
            if (in_array($child, $path, true) || ! Schema::hasTable($child)) {
                continue;
            }
            $keyed = Schema::hasColumn($child, 'record_id');
            $id = 'l'.(++$this->seq);
            $this->buildRow($child, ($keyed ? ['record_id' => $id] : []) + array_fill_keys($columns, $liveId));
            $built[] = $keyed ? [$child, 'record_id', $id] : [$child, $columns[0], $liveId];
            $archive = $child.'_archive';
            $archived = Schema::hasTable($archive) ? array_values(array_filter($columns, fn (string $c): bool => Schema::hasColumn($archive, $c))) : [];
            $archivedChild = null;
            if ($keyed && $archived !== []) {
                $archivedChild = 'a'.(++$this->seq);
                $this->buildRow($archive, ['original_record_id' => $archivedChild] + array_fill_keys($archived, $liveId));
                $built[] = [$archive, 'original_record_id', $archivedChild];
                if ($archivedId !== null) {
                    $aa = 'aa'.(++$this->seq);
                    $this->buildRow($archive, ['original_record_id' => $aa] + array_fill_keys($archived, $archivedId));
                    $built[] = [$archive, 'original_record_id', $aa];
                }
            }
            $depth = max($depth, 1 + ($keyed ? $this->buildBelow($child, $id, $archivedChild, [...$path, $child], $built) : 0));
        }

        return $depth;
    }

    /**
     * $table's dependant tables and the columns that name its record: its `cascade` children by their keys
     * and the naming rule, its `purge_with` children by the columns given.
     *
     * @return list<array{string, list<string>}>
     */
    private function childrenOf(string $table): array
    {
        $entry = config("archive.tables.{$table}");
        if (! is_array($entry)) {
            return [];
        }
        $children = [];
        foreach (is_array($entry['cascade'] ?? null) ? $entry['cascade'] : [] as $child) {
            $columns = [];
            foreach ($this->keys ??= self::catalogueForeignKeys() as $key) {
                if ($key['table'] === $child && $key['foreign_table'] === $table && $key['foreign_columns'] === ['record_id']
                    && count($key['columns']) === 1 && $key['on_delete'] !== 'set null') {
                    $columns[] = $key['columns'][0];
                }
            }
            $conventional = Str::singular($table).'_id';
            if (Schema::hasTable($child) && Schema::hasColumn($child, $conventional) && ! in_array($conventional, $columns, true)) {
                $columns[] = $conventional;
            }
            if ($columns !== []) {
                $children[] = [(string) $child, $columns];
            }
        }
        foreach (is_array($entry['purge_with'] ?? null) ? $entry['purge_with'] : [] as $child => $columns) {
            $children[] = [(string) $child, array_values((array) $columns)];
        }

        return $children;
    }
}
