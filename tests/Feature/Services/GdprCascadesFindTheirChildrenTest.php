<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Services\ArchiveService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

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
 */
class GdprCascadesFindTheirChildrenTest extends TestCase
{
    use RefreshDatabase;

    private ?ArchiveService $service = null;

    /**
     * Problems known today, by their exact text => the BACKLOG entry that holds them. Any other problem fails the
     * test, and so does a known one that is gone (remove it here and close its entry).
     *
     * entity_relationships is polymorphic (source_type/source_id, target_type/target_id: core's
     * create_core_tables migration), so no column of it names an entity alone; the rows naming a purged record
     * of any table stay (the purge of a user takes the rows the user made, by created_by).
     *
     * @var array<string, string>
     */
    private const KNOWN = [
        'entities -> entity_relationships: the purge deletes nothing from it (no foreign key to entities)' => 'BACKLOG "MEDIUM (W8A CORE-GDPR b, 2026-12-21)"',
    ];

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
            $deletes = $this->deletesOfAPurgeOf($parent, $id);
            foreach ($children as $child) {
                $this->assertIsString($child);
                $checked++;
                $columns = Schema::hasTable($child) ? Schema::getColumnListing($child) : null;
                array_push($problems, ...self::problemsOf($parent, $child, $id, $columns, $this->keysTo($child, $parent), $deletes[$child] ?? []));
            }
        }

        $this->assertGreaterThan(25, $checked, 'the configured cascades were found');
        $unexpected = array_values(array_diff($problems, array_keys(self::KNOWN)));
        $this->assertSame([], $unexpected, 'configured cascades whose children a GDPR purge does not find by their own columns and keys');
        $this->assertSame(array_keys(self::KNOWN), array_values(array_intersect($problems, array_keys(self::KNOWN))),
            'a KNOWN problem is gone: remove it from KNOWN and close its BACKLOG entry');
        $this->markTestIncomplete('Known: '.implode('; ', array_map(
            fn (string $p): string => $p.' ('.self::KNOWN[$p].')', array_keys(self::KNOWN))));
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
     * The deletes a purge of $parent's record $id runs, by table: each its WHERE's columns and its bindings.
     *
     * @return array<string, list<array{list<string>, array<mixed>}>>
     */
    private function deletesOfAPurgeOf(string $parent, string $id): array
    {
        // one service for every purge: it reads the schema's foreign keys once
        $this->service ??= app(ArchiveService::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $this->service->gdprPurge($parent, $id);
        DB::disableQueryLog();
        $this->assertTrue($result->success, "{$parent}: {$result->message}");

        $deletes = [];
        foreach (DB::getQueryLog() as $query) {
            if (preg_match('/^delete from [`"](\w+)[`"] where (.+)$/is', $query['query'], $m) === 1) {
                preg_match_all('/[`"](\w+)[`"]\s*=\s*\?/', $m[2], $where);
                $deletes[$m[1]][] = [$where[1], $query['bindings']];
            }
        }

        return $deletes;
    }

    /** @return list<string> $child's single-column foreign keys to $parent.record_id (none when it is missing) */
    private function keysTo(string $child, string $parent): array
    {
        $keys = [];
        foreach (Schema::hasTable($child) ? Schema::getForeignKeys($child) : [] as $key) {
            if ($key['foreign_table'] === $parent && $key['foreign_columns'] === ['record_id'] && count($key['columns']) === 1) {
                $keys[] = $key['columns'][0];
            }
        }

        return $keys;
    }
}
