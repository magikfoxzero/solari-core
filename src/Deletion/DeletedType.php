<?php

namespace NewSolari\Core\Deletion;

use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Plugin\MetaAppBase;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Support\GraphemeText;

/**
 * One kind of record "Recently deleted" lists (RecentlyDeleted::TYPES), as this app loads it: the
 * module's plugin, its data model and table, how a record's title is made, and the permission the
 * module's own DELETE route checks.
 */
final class DeletedType
{
    /**
     * @param  string  $key  the plugin's getEntityType() ('notes', 'reference_materials'): the {type} of the restore route
     * @param  string  $label  what one record of the type is called ('Note')
     * @param  MiniAppBase<*>|MetaAppBase  $plugin
     * @param  class-string<BaseEntity>  $model  the plugin's data model
     * @param  string  $table  the model's table
     * @param  list<string>  $title  the columns a title is read from, the first non-empty one; "a+b" joins a and b
     * @param  string  $permission  the permission the module's DELETE route checks ('notes.delete')
     * @param  string  $module  the module id ('notes'): module.enabled
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly MiniAppBase|MetaAppBase $plugin,
        public readonly string $model,
        public readonly string $table,
        public readonly array $title,
        public readonly string $permission,
        public readonly string $module,
    ) {
    }

    /**
     * The record's title: the first of the title columns (or joined pair) that is non-empty text,
     * at most 200 characters, cut between two of a reader's characters (GraphemeText); null when none is.
     */
    public function titleOf(BaseEntity $record): ?string
    {
        foreach ($this->title as $spec) {
            $parts = [];
            foreach (explode('+', $spec) as $column) {
                $value = $record->getAttribute($column);
                if (is_string($value) && trim($value) !== '') {
                    $parts[] = trim($value);
                } elseif (is_int($value) || is_float($value)) {
                    $parts[] = (string) $value;
                }
            }
            if ($parts !== []) {
                return GraphemeText::cut(implode(' ', $parts), 200);
            }
        }

        return null;
    }
}
