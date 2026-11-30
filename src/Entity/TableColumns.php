<?php

namespace NewSolari\Core\Entity;

use Illuminate\Database\Eloquent\Model;

/**
 * Whether a model's table has a column: asked of the schema, cached per connection and table.
 *
 * "The model fills it" is not "the table has it". deleted_by was written only when it was in
 * the model's $fillable, so on the 27 entity tables that have the column but whose model does
 * not list it (notes, tasks, files, prompts, private messages, ...) no deletion recorded who
 * made it, and nothing said so (2026-11-29). setAttribute() does not need $fillable.
 *
 * One check for the four places that write deleted_by, which it replaces:
 * BaseEntity::deleteWithValidation() and SoftDeleteCascade's delete cascade (both "in
 * getFillable()"), SoftDeleteCascade's restore cascade (the same; the clear is now
 * SoftDeletes::restore()'s, for every restored record) and HasHierarchy::safeDeleteWithChildren()
 * (which asked the schema, uncached).
 *
 * Cached for the process, like MiniAppBase's column cache: a table's columns change only with a
 * migration, for which long-running workers are restarted. forget() is for a test that creates
 * a table under a name an earlier test used with other columns.
 */
final class TableColumns
{
    /** @var array<string, array<string, true>> "connection|table" => its column names */
    private static array $columns = [];

    public static function has(Model $model, string $column): bool
    {
        $connection = $model->getConnection();
        $table = $model->getTable();
        $key = ($connection->getName() ?? '').'|'.$table;

        self::$columns[$key] ??= array_fill_keys($connection->getSchemaBuilder()->getColumnListing($table), true);

        return isset(self::$columns[$key][$column]);
    }

    public static function forget(): void
    {
        self::$columns = [];
    }
}
