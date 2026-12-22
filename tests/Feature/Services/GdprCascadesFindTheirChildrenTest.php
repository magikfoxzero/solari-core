<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Tests\Support\BuildsRows;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

require_once __DIR__.'/../../Support/BuildsRows.php';

/**
 * Every cascade of webos/config/archive.php (archive.tables.<parent>.cascade) reaches its child table on the
 * suite's real schema (every module's migrations; SQLite and MySQL): a record's GDPR purge deletes from each
 * child table by columns that table has, at least one, with the record's id as every value, and by each of the
 * child's foreign keys to the parent's record_id (a key it does not delete by refuses the record's delete, or
 * cascades it unaccounted). Seen through the purge itself: each parent's purge of a record that is not there
 * (nothing to delete, so nothing refused), its queries logged. So a misspelt child, an irregular plural or a key
 * of another name can no longer hide.
 *
 * Until 2026-12-21 (W8A CORE-GDPR; lane CORE-MUT2 found the people case) the purge found a child by the naming
 * rule alone, <parent singular>_id: it looked for people_id, chat_room_id, prompt_chain_id and youtube_channel_id
 * where the children name their record by person_id, room_id, chain_id and channel_id, foreign keys that refused
 * the purge of any person, chat room or prompt chain with a child (the videos' key cascades: they went
 * unaccounted, and their archive copies stayed), and it deleted task_dependencies by task_id alone, not by
 * dependent_task_id, a key to tasks too. Since then it takes ArchiveService::columnsNaming(), the archive's own.
 *
 * The child's keys are read from the database's catalogue (BuildsRows::catalogueForeignKeys()), not through
 * Schema::getForeignKeys() as ArchiveService::foreignKeysTo() reads them, and a key that sets null is not one the
 * purge must delete by (the schema keeps the row): BACKLOG "LOW (REVIEW-CORE2 LOW-2, 2026-12-21)", C-GDPR. The
 * deeper levels, and the archive copies at each, are GdprPurgeTakesEveryLevelOfItsDependantsTest's. Until C-GDPR
 * one problem was known here: entities -> entity_relationships, a polymorphic table no column of which names an
 * entity alone; the purges now delete the links naming any purged row (ArchiveService::gdprPurgeLinks()), and the
 * entry is gone from archive.php.
 *
 * And every foreign key of the schema to a configured table is decided (C-GDPR item 5, 2026-12-22): its rows are
 * the record's own, deleted with it (a `cascade` child, checked above, or a `purge_with` child by that column);
 * or other rows that keep their data and lose the reference (an `unlink` column the purge nulls, or a key that
 * sets null); or its table refuses the purge (`refuse_purge`). Until then such a key made the purge fail on
 * the database's refusal (prompts.forked_from, prompt_chain_executions.chain_id, identity's link tables), or
 * cascaded rows away uncounted (chat_message_reactions, private_message_recipients, the node connections).
 */
class GdprCascadesFindTheirChildrenTest extends TestCase
{
    use BuildsRows;
    use RefreshDatabase;

    private ?ArchiveService $service = null;

    /** @var list<array{table: string, columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete: string}>|null */
    private ?array $catalogue = null;

    #[Test]
    public function test_every_configured_cascade_deletes_its_child_by_the_childs_own_columns_and_keys(): void
    {
        $tables = config('archive.tables');
        $this->assertIsArray($tables);
        $problems = [];
        $checked = 0;
        foreach ($tables as $parent => $entry) {
            $children = is_array($entry) && is_array($entry['cascade'] ?? null) ? $entry['cascade'] : [];
            if ($children === []) {
                continue;
            }
            $parent = (string) $parent;
            if (! Schema::hasTable($parent)) {
                $problems[] = "{$parent}: no such table";

                continue;
            }
            $id = 'gdpr-cascade-'.$parent;
            [$deletes] = $this->writesOfAPurgeOf($parent, $id);
            foreach ($children as $child) {
                $this->assertIsString($child);
                $checked++;
                $columns = Schema::hasTable($child) ? Schema::getColumnListing($child) : null;
                array_push($problems, ...self::problemsOf($parent, $child, $id, $columns, $this->keysTo($child, $parent), $deletes[$child] ?? []));
            }
        }

        $this->assertGreaterThan(25, $checked, 'the configured cascades were found');
        $this->assertSame([], $problems, 'configured cascades whose children a GDPR purge does not find by their own columns and keys');
    }

    /** The check itself, on made-up deletes: each kind of problem is reported once, and a right cascade is not. */
    #[Test]
    public function test_the_check_reports_each_kind_of_problem(): void
    {
        $columns = ['record_id', 'thing_id', 'other_thing_id'];
        $keys = ['thing_id', 'other_thing_id'];

        $this->assertSame([], self::problemsOf('things', 'parts', 'x', $columns, $keys, [[['thing_id', 'other_thing_id'], ['x', 'x']]]));
        $this->assertSame([], self::problemsOf('things', 'parts', 'x', $columns, [], [[['thing_id'], ['x']]]));
        $this->assertSame(['things -> parts: no such table'], self::problemsOf('things', 'parts', 'x', null, [], []));
        $this->assertSame(['things -> parts: the purge deletes nothing from it (no foreign key to things)'],
            self::problemsOf('things', 'parts', 'x', $columns, [], []));
        // a delete by another value is not the record's
        $this->assertSame(['things -> parts: the purge deletes nothing from it (its foreign keys to things: other_thing_id, thing_id)'],
            self::problemsOf('things', 'parts', 'x', $columns, $keys, [[['thing_id'], ['y']], [[], []]]));
        $this->assertSame([
            'things -> parts: the purge deletes by thing_ids, which it has no column of',
            'things -> parts: the purge does not delete by other_thing_id, its foreign key to things',
        ], self::problemsOf('things', 'parts', 'x', $columns, ['other_thing_id'], [[['thing_ids'], ['x']]]));
    }

    /**
     * Every foreign key on the schema comes as ArchiveService::foreignKeysTo() takes it: its columns a list of
     * strings, its referenced table a string, and one column when it references record_id alone. Laravel reads a
     * key's columns and the columns they reference from the same rows, comma-joined and split again (vendor
     * Illuminate/Database/Query/Processors/SQLiteProcessor.php:90,93, MySqlProcessor.php:93,96), so a key to
     * record_id has more than one column only when a column's name has a comma. The three foreignKeysTo()
     * LogicalAnd entries of verification/mutation/equivalent/core-archive.json rest on this (W8A CORE-GDPR).
     */
    #[Test]
    public function test_every_foreign_key_to_a_record_id_has_one_column(): void
    {
        $keys = 0;
        $misread = [];
        foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $info) {
            foreach (Schema::getForeignKeys($info['schema_qualified_name']) as $key) {
                $keys++;
                if (self::misread($key)) {
                    $misread[] = $info['name'].': '.json_encode($key);
                }
            }
        }
        $this->assertGreaterThan(100, $keys, "the schema's foreign keys were read");
        $this->assertSame([], $misread, 'foreign keys foreignKeysTo() could take otherwise than its condition says');

        // the check itself: a key on a column named "a,b" comes as two columns
        $this->assertTrue(self::misread(['columns' => ['a', 'b'], 'foreign_table' => 'p', 'foreign_columns' => ['record_id']]));
        $this->assertTrue(self::misread(['columns' => ['a'], 'foreign_table' => null, 'foreign_columns' => ['record_id']]));
        $this->assertTrue(self::misread(['columns' => null, 'foreign_table' => 'p', 'foreign_columns' => ['record_id']]));
        $this->assertFalse(self::misread(['columns' => ['a'], 'foreign_table' => 'p', 'foreign_columns' => ['record_id']]));
        $this->assertFalse(self::misread(['columns' => ['a', 'b'], 'foreign_table' => 'p', 'foreign_columns' => ['record_id', 'code']]));
    }

    /**
     * Whether foreignKeysTo()'s condition (ArchiveService.php:900-901) and any of its LogicalAnd mutants could take
     * $key differently: never for a key whose columns are a non-empty list of strings and whose referenced table is a
     * string, with one column when it references record_id alone.
     *
     * @param  array<mixed>  $key
     */
    private static function misread(array $key): bool
    {
        $columns = $key['columns'] ?? null;
        if (! is_array($columns) || $columns === [] || array_filter($columns, fn ($c): bool => ! is_string($c)) !== []
            || ! is_string($key['foreign_table'] ?? null)) {
            return true;
        }

        return ($key['foreign_columns'] ?? null) === ['record_id'] && count($columns) !== 1;
    }

    /**
     * What one cascade gets wrong: $columns is null when the child is not on the schema; else the purge's deletes
     * from it (each its WHERE's columns and its bindings) against the child's columns and its keys to the parent.
     *
     * @param  list<string>|null  $columns
     * @param  list<string>  $keys  the child's single-column foreign keys to the parent's record_id
     * @param  list<array{list<string>, array<mixed>}>  $deletes
     * @return list<string>
     */
    private static function problemsOf(string $parent, string $child, string $id, ?array $columns, array $keys, array $deletes): array
    {
        $name = "{$parent} -> {$child}";
        if ($columns === null) {
            return ["{$name}: no such table"];
        }
        $by = [];
        foreach ($deletes as [$where, $bindings]) {
            if ($where !== [] && array_values(array_unique($bindings)) === [$id]) {
                array_push($by, ...$where);
            }
        }
        sort($keys);
        if ($by === []) {
            return ["{$name}: the purge deletes nothing from it ("
                .($keys === [] ? "no foreign key to {$parent}" : "its foreign keys to {$parent}: ".implode(', ', $keys)).')'];
        }
        $problems = [];
        foreach (array_unique($by) as $column) {
            if (! in_array($column, $columns, true)) {
                $problems[] = "{$name}: the purge deletes by {$column}, which it has no column of";
            }
        }
        foreach ($keys as $key) {
            if (! in_array($key, $by, true)) {
                $problems[] = "{$name}: the purge does not delete by {$key}, its foreign key to {$parent}";
            }
        }

        return $problems;
    }

    /**
     * Every foreign key of the schema to a configured table is decided (see the class docblock): deleted with the
     * record (a `cascade` child: the test above; a `purge_with` column, seen deleted by in the purge's queries),
     * nulled (an `unlink` column, seen nulled; or ON DELETE SET NULL), or its table refuses the purge. A key of
     * more than one column, or to another column than record_id, the purge does not follow: reported. And every
     * column `purge_with` and `unlink` name is on the schema.
     */
    #[Test]
    public function test_every_foreign_key_to_a_configured_table_is_decided(): void
    {
        $tables = config('archive.tables');
        $this->assertIsArray($tables);
        $problems = [];
        $decided = 0;
        $writes = [];
        foreach ($this->catalogue ??= self::catalogueForeignKeys() as $key) {
            $parent = $key['foreign_table'];
            $entry = $tables[$parent] ?? null;
            if (! is_array($entry)) {
                continue;
            }
            $name = $key['table'].'.'.implode(',', $key['columns'])." -> {$parent}";
            if ($key['foreign_columns'] !== ['record_id'] || count($key['columns']) !== 1) {
                $problems[] = "{$name}: a key the purge does not follow (not one column to record_id)";

                continue;
            }
            $decided++;
            $column = $key['columns'][0];
            if (is_string($entry['refuse_purge'] ?? null) || $key['on_delete'] === 'set null'
                || in_array($key['table'], is_array($entry['cascade'] ?? null) ? $entry['cascade'] : [], true)) {
                continue;
            }
            $id = 'gdpr-key-'.$parent;
            $writes[$parent] ??= $this->writesOfAPurgeOf($parent, $id);
            [$deletes, $updates] = $writes[$parent];
            if (in_array($column, (array) ($entry['purge_with'][$key['table']] ?? []), true)) {
                if (! self::writesBy($deletes[$key['table']] ?? [], $column, [$id])) {
                    $problems[] = "{$name}: purge_with names it, but the purge does not delete by it";
                }

                continue;
            }
            if (in_array($column, (array) ($entry['unlink'][$key['table']] ?? []), true)) {
                if (! self::writesBy($updates[$key['table']] ?? [], $column, [null, $id])) {
                    $problems[] = "{$name}: unlink names it, but the purge does not null it";
                }

                continue;
            }
            $problems[] = "{$name}: the purge neither deletes nor nulls it, and the database does not null it (on delete {$key['on_delete']})";
        }
        foreach ($tables as $parent => $entry) {
            foreach (['purge_with', 'unlink'] as $kind) {
                foreach (is_array($entry[$kind] ?? null) ? $entry[$kind] : [] as $child => $columns) {
                    foreach ((array) $columns as $column) {
                        if (! Schema::hasTable((string) $child) || ! Schema::hasColumn((string) $child, (string) $column)) {
                            $problems[] = "{$parent}.{$kind}: {$child}.{$column} is not on the schema";
                        }
                    }
                }
            }
        }

        $this->assertSame([], $problems, 'foreign keys to configured tables that a GDPR purge has no decision for');
        $this->assertGreaterThan(60, $decided, "the schema's foreign keys to configured tables were read");
    }

    /**
     * Whether one of $writes (a table's deletes or updates: each its columns and bindings) is by $column with the
     * bindings $bindings, each counted once (a delete by any of several columns binds the id to each of them).
     *
     * @param  list<array{list<string>, array<mixed>}>  $writes
     * @param  list<mixed>  $bindings
     */
    private static function writesBy(array $writes, string $column, array $bindings): bool
    {
        foreach ($writes as [$columns, $values]) {
            if (in_array($column, $columns, true) && array_values(array_unique($values, SORT_REGULAR)) === $bindings) {
                return true;
            }
        }

        return false;
    }

    /**
     * The deletes and updates a purge of $parent's record $id runs, by table: each its columns (an update's SET
     * column first, then its WHERE's) and its bindings.
     *
     * @return array{array<string, list<array{list<string>, array<mixed>}>>, array<string, list<array{list<string>, array<mixed>}>>}
     */
    private function writesOfAPurgeOf(string $parent, string $id): array
    {
        // one service for every purge: it reads the schema's foreign keys once
        $this->service ??= app(ArchiveService::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $this->service->gdprPurge($parent, $id);
        DB::disableQueryLog();
        $this->assertTrue($result->success, "{$parent}: {$result->message}");

        $deletes = [];
        $updates = [];
        foreach (DB::getQueryLog() as $query) {
            if (preg_match('/^delete from [`"](\w+)[`"] where (.+)$/is', $query['query'], $m) === 1) {
                preg_match_all('/[`"](\w+)[`"]\s*=\s*\?/', $m[2], $where);
                $deletes[$m[1]][] = [$where[1], $query['bindings']];
            } elseif (preg_match('/^update [`"](\w+)[`"] set (.+)$/is', $query['query'], $m) === 1) {
                preg_match_all('/[`"](\w+)[`"]\s*=\s*\?/', $m[2], $where);
                $updates[$m[1]][] = [$where[1], $query['bindings']];
            }
        }

        return [$deletes, $updates];
    }

    /**
     * @return list<string> $child's single-column foreign keys to $parent.record_id that do not set null (the
     *                      database's catalogue; none when it is missing)
     */
    private function keysTo(string $child, string $parent): array
    {
        $keys = [];
        foreach ($this->catalogue ??= self::catalogueForeignKeys() as $key) {
            if ($key['table'] === $child && $key['foreign_table'] === $parent && $key['foreign_columns'] === ['record_id']
                && count($key['columns']) === 1 && $key['on_delete'] !== 'set null') {
                $keys[] = $key['columns'][0];
            }
        }

        return $keys;
    }
}
