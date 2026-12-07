<?php

namespace NewSolari\Core\Entity\Traits;

use Illuminate\Support\Facades\Log;

/**
 * Trait for cascading soft deletes to child relationships.
 *
 * This trait works with the SoftDeletes trait to automatically soft-delete
 * child records when a parent is soft-deleted. Restoring the parent brings back
 * exactly the children its deletion took (SoftDeletes::restore(), DeletionLedger),
 * not a child deleted on its own.
 *
 * Usage:
 * 1. Add the trait to your model (after SoftDeletes): use SoftDeleteCascade;
 * 2. Define relationships to cascade: protected static array $cascadeOnDelete = ['children', 'items'];
 * ($cascadeOnRestore, which chose between restoring every deleted child and none, is no longer read.)
 */
trait SoftDeleteCascade
{
    /**
     * Boot the soft delete cascade trait for a model.
     */
    public static function bootSoftDeleteCascade(): void
    {
        static::deleting(function ($model) {
            // Only cascade on soft delete, not force delete
            if (! $model->isForceDeleting()) {
                $model->cascadeSoftDelete();
            }
        });

        // A restore brings back exactly the children this cascade deleted (SoftDeletes::restore()
        // through the DeletionLedger, since 2026-12-06: the owner's answer W4-10). Until then a
        // 'restoring' listener here restored EVERY deleted child of the cascade relations when the
        // model set $cascadeOnRestore - a child deleted on its own before came back - and none
        // without it (CORE-REL's F3; tla/relations MCDefectRestoreAllChildren /
        // MCDefectRestoreNoChildren). $cascadeOnRestore is no longer read.
    }

    /**
     * Get the relationships to cascade delete.
     * Override in model: protected static array $cascadeOnDelete = ['children'];
     *
     * @return list<string>
     */
    protected static function getCascadeOnDelete(): array
    {
        $declared = property_exists(static::class, 'cascadeOnDelete') ? static::$cascadeOnDelete : [];
        if (! is_array($declared)) {
            throw new \LogicException(static::class.'::$cascadeOnDelete must be a list of relation names');
        }

        $relations = [];
        foreach ($declared as $relation) {
            if (! is_string($relation)) {
                throw new \LogicException(static::class.'::$cascadeOnDelete must be a list of relation names');
            }
            $relations[] = $relation;
        }

        return $relations;
    }

    /**
     * The model's relation of that name (a declared cascade relation that is not one is our own
     * declaration error).
     *
     * @return \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model, mixed>
     */
    private function cascadeRelation(string $relation): \Illuminate\Database\Eloquent\Relations\Relation
    {
        $related = $this->$relation();
        if (! $related instanceof \Illuminate\Database\Eloquent\Relations\Relation) {
            throw new \LogicException(static::class."::{$relation}() (in \$cascadeOnDelete) is not a relation");
        }

        return $related;
    }

    /**
     * Cascade soft delete to all defined relationships.
     */
    protected function cascadeSoftDelete(): void
    {
        $cascadeRelations = static::getCascadeOnDelete();

        if (empty($cascadeRelations)) {
            return;
        }

        // Get deleted_by value if available (a user id; '' is none, as before)
        $deletedBy = $this->getAttribute('deleted_by');
        $deletedBy = is_string($deletedBy) && $deletedBy !== '' ? $deletedBy : null;

        foreach ($cascadeRelations as $relation) {
            $this->cascadeDeleteRelation($relation, $deletedBy);
        }
    }

    /**
     * Cascade soft delete to a specific relationship.
     */
    protected function cascadeDeleteRelation(string $relation, ?string $deletedBy): void
    {
        if (! method_exists($this, $relation)) {
            Log::warning('SoftDeleteCascade: Relation not found', [
                'model' => static::class,
                'relation' => $relation,
                'record_id' => $this->getKey(),
            ]);

            return;
        }

        try {
            // a relation's rows are models (method_exists() also accepted a class name). Walked by
            // key, not by OFFSET pages: each() read 1,000 rows a page, and the relation leaves out
            // the rows just deleted, so every page's deletes moved later rows into the pages read -
            // past 1,000 children some were never deleted nor recorded (1,005 left 5 live; RESTORE-RAW's
            // finding, 2026-12-06; coverage/core.md CORE-53)
            $this->cascadeRelation($relation)->eachById(function (\Illuminate\Database\Eloquent\Model $child) use ($deletedBy) {
                // Skip a child that is already deleted (a relation that includes deleted rows):
                // deleting it again would overwrite its deleted_by and re-fire its cascade.
                // 'deleted' is an Eloquent attribute, not a PHP property: the property_exists()
                // check this replaced was always false, so no child was ever skipped.
                if (self::isDeletedRow($child)) {
                    return;
                }

                // Propagate deleted_by if the child's table has the column (not "if the child's
                // $fillable lists it": most do not, and their cascaded deletions recorded no one)
                if ($deletedBy && \NewSolari\Core\Entity\TableColumns::has($child, 'deleted_by')) {
                    $child->setAttribute('deleted_by', $deletedBy);
                }

                // Perform soft delete (will trigger cascade on child if it has the trait)
                $child->delete();
            });
        } catch (\Exception $e) {
            Log::error('SoftDeleteCascade: Failed to cascade delete', [
                'model' => static::class,
                'relation' => $relation,
                'record_id' => $this->getKey(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Whether a row's boolean 'deleted' column is set: true with the SoftDeletes trait's boolean
     * cast, 1 or '1' as the driver returns it on a model without the cast.
     */
    private static function isDeletedRow(\Illuminate\Database\Eloquent\Model $row): bool
    {
        $deleted = $row->getAttribute('deleted');

        return $deleted === true || $deleted === 1 || $deleted === '1';
    }
}
