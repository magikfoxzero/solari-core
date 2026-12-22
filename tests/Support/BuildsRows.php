<?php

namespace NewSolari\Core\Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rows of any table of the suite's schema, built from the schema itself (C-GDPR, 2026-12-22): the columns
 * given, and a value for every other NOT NULL column without a default - a row of the referenced table for a
 * foreign key (built the same way), the first allowed value of an enum (MySQL's column type, SQLite's CHECK),
 * else a value of the column's type, strings unique within the test. So a structural test can make a row of
 * every table a configuration names without a factory per table.
 */
trait BuildsRows
{
    private int $builtRowCount = 0;

    /**
     * Insert a row of $table and return it as inserted.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    protected function buildRow(string $table, array $given = [], int $depth = 0): array
    {
        if ($depth > 6) {
            throw new \LogicException("buildRow(): the foreign keys from {$table} lead too deep");
        }
        $keys = [];
        foreach (Schema::getForeignKeys($table) as $key) {
            if (count($key['columns']) === 1 && count($key['foreign_columns']) === 1) {
                $keys[$key['columns'][0]] = [$key['foreign_table'], $key['foreign_columns'][0]];
            }
        }
        $row = $given;
        foreach (Schema::getColumns($table) as $column) {
            $name = $column['name'];
            if (array_key_exists($name, $row) || $column['nullable'] || $column['default'] !== null || $column['auto_increment']
                || ($column['generation'] ?? null) !== null) {
                continue;
            }
            if (isset($keys[$name]) && $keys[$name][0] !== $table) {
                $row[$name] = $this->buildRow($keys[$name][0], [], $depth + 1)[$keys[$name][1]];

                continue;
            }
            $row[$name] = $this->valueOfColumn($table, $column);
        }
        DB::table($table)->insert($row);

        return $row;
    }

    /**
     * Every foreign key of the schema, read from the database's own catalogue (SQLite's
     * pragma_foreign_key_list, MySQL's information_schema), not through Laravel's Schema::getForeignKeys(),
     * which ArchiveService::foreignKeysTo() reads: so a test of the purge's keys does not share the code's
     * reading of them (BACKLOG "LOW (REVIEW-CORE2 LOW-2"). Each key: its table, columns, referenced table and
     * columns (in key order), and its ON DELETE action in lower case.
     *
     * @return list<array{table: string, columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete: string}>
     */
    protected static function catalogueForeignKeys(): array
    {
        $rows = DB::getDriverName() === 'sqlite'
            ? DB::select('select m.name as tbl, p.id as kid, p.seq as seq, p."table" as ft, p."from" as col, p."to" as fc, p.on_delete as od
                from sqlite_master m join pragma_foreign_key_list(m.name) p where m.type = \'table\' order by m.name, p.id, p.seq')
            : DB::select('select k.TABLE_NAME as tbl, k.CONSTRAINT_NAME as kid, k.ORDINAL_POSITION as seq, k.REFERENCED_TABLE_NAME as ft,
                k.COLUMN_NAME as col, k.REFERENCED_COLUMN_NAME as fc, r.DELETE_RULE as od
                from information_schema.KEY_COLUMN_USAGE k join information_schema.REFERENTIAL_CONSTRAINTS r
                  on r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA and r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
                where k.TABLE_SCHEMA = database() and k.REFERENCED_TABLE_NAME is not null
                order by k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION');
        $keys = [];
        foreach ($rows as $row) {
            $id = $row->tbl."\0".$row->kid;
            $keys[$id] ??= ['table' => (string) $row->tbl, 'columns' => [], 'foreign_table' => (string) $row->ft, 'foreign_columns' => [],
                'on_delete' => strtolower((string) $row->od)];
            $keys[$id]['columns'][] = (string) $row->col;
            $keys[$id]['foreign_columns'][] = (string) $row->fc;
        }

        return array_values($keys);
    }

    /**
     * Every column of the schema, read from the database's own catalogue (SQLite's pragma_table_info, MySQL's
     * information_schema), not through Laravel's Schema::getColumns(), which ArchiveService reads: each with its
     * table, name, lower-case type and whether it takes NULL.
     *
     * @return list<array{table: string, column: string, type: string, nullable: bool}>
     */
    protected static function catalogueColumns(): array
    {
        $rows = DB::getDriverName() === 'sqlite'
            ? DB::select('select m.name as tbl, p.name as col, p.type as typ, p."notnull" as nn
                from sqlite_master m join pragma_table_info(m.name) p where m.type = \'table\' and m.name not like \'sqlite_%\' order by m.name, p.cid')
            : DB::select('select TABLE_NAME as tbl, COLUMN_NAME as col, DATA_TYPE as typ, case when IS_NULLABLE = \'YES\' then 0 else 1 end as nn
                from information_schema.COLUMNS where TABLE_SCHEMA = database() order by TABLE_NAME, ORDINAL_POSITION');

        return array_map(fn (object $row): array => ['table' => (string) $row->tbl, 'column' => (string) $row->col,
            'type' => strtolower((string) $row->typ), 'nullable' => (int) $row->nn === 0], $rows);
    }

    /** @param  array<string, mixed>  $column  one of Schema::getColumns() */
    private function valueOfColumn(string $table, array $column): mixed
    {
        $name = (string) $column['name'];
        $type = strtolower((string) $column['type_name']);
        $full = strtolower((string) $column['type']);
        $enum = $this->enumValues($table, $name, $full);
        if ($enum !== []) {
            return $enum[0];
        }
        $this->builtRowCount++;
        $value = match (true) {
            in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'bool', 'boolean', 'bit', 'year'], true) => 0,
            in_array($type, ['decimal', 'numeric', 'float', 'double', 'real'], true) => 0,
            in_array($type, ['json', 'jsonb'], true) => '{}',
            $type === 'date' => '2026-01-01',
            in_array($type, ['datetime', 'timestamp'], true) => '2026-01-01 00:00:00',
            $type === 'time' => '00:00:00',
            default => 'v'.$this->builtRowCount,
        };
        if (is_string($value) && preg_match('/\((\d+)\)/', $full, $m) === 1 && strlen($value) > (int) $m[1]) {
            $value = substr($value, 0, (int) $m[1]);
        }

        return $value;
    }

    /** @return list<string> the values an enum column allows (MySQL: its type; SQLite: the table's CHECK), none for another column */
    private function enumValues(string $table, string $name, string $full): array
    {
        if (preg_match('/^enum\((.*)\)$/', $full, $m) === 1) {
            preg_match_all("/'((?:[^']|'')*)'/", $m[1], $values);

            return $values[1];
        }
        if (DB::getDriverName() !== 'sqlite') {
            return [];
        }
        $sql = DB::table('sqlite_master')->where('type', 'table')->where('name', $table)->value('sql');
        $quoted = preg_quote($name, '/');
        if (is_string($sql) && preg_match('/check\s*\(\s*"'.$quoted.'"\s+in\s*\(([^)]*)\)/i', $sql, $m) === 1) {
            preg_match_all("/'((?:[^']|'')*)'/", $m[1], $values);

            return $values[1];
        }

        return [];
    }
}
