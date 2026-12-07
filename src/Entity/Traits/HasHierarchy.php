<?php

namespace NewSolari\Core\Entity\Traits;

/**
 * Trait for models with self-referential parent-child hierarchies.
 *
 * Provides cycle detection and safe deletion for hierarchical data structures.
 * Use this trait when a model has a parent reference to itself (e.g., Task -> parent_task_id).
 *
 * Usage:
 * 1. Add the trait to your model: use HasHierarchy;
 * 2. Override getParentColumn() to return your parent column name
 * 3. Override getMaxHierarchyDepth() if needed (default: 20)
 *
 * @example
 * class Task extends BaseEntity
 * {
 *     use HasHierarchy;
 *
 *     protected function getParentColumn(): string { return 'parent_task_id'; }
 *     protected function getChildRelation(): string { return 'childTasks'; }
 * }
 */
trait HasHierarchy
{
    /**
     * Maximum hierarchy depth allowed.
     */
    protected static int $maxHierarchyDepth = 20;

    /**
     * Boot the HasHierarchy trait.
     * Adds validation before saving to prevent circular references.
     */
    public static function bootHasHierarchy(): void
    {
        static::saving(function ($model) {
            $parentColumn = $model->getParentColumn();
            $proposedParentId = $model->{$parentColumn};

            // Skip if no parent is set
            if ($proposedParentId === null || $proposedParentId === '') {
                return true;
            }

            // a parent is named by its record id (a string); anything else names no record (it
            // was a TypeError in wouldCreateCircularReference(string))
            if (! is_string($proposedParentId)) {
                throw new \InvalidArgumentException(
                    "Cannot set {$parentColumn}: not a record id"
                );
            }

            // Check for circular reference
            if ($model->wouldCreateCircularReference($proposedParentId)) {
                throw new \InvalidArgumentException(
                    "Cannot set {$parentColumn}: would create a circular reference"
                );
            }

            return true;
        });
    }

    /**
     * Get the column name for the parent reference.
     * Override in child classes.
     */
    abstract protected function getParentColumn(): string;

    /**
     * Get the relationship name for child records.
     * Override in child classes to enable safe cascade deletion.
     */
    protected function getChildRelation(): ?string
    {
        return null;
    }

    /**
     * Get the maximum allowed hierarchy depth.
     */
    protected function getMaxHierarchyDepth(): int
    {
        return static::$maxHierarchyDepth;
    }

    /**
     * Check if setting the proposed parent would create a circular reference.
     */
    public function wouldCreateCircularReference(string $proposedParentId): bool
    {
        // Self-reference check
        if ($this->exists && $proposedParentId === $this->getKey()) {
            return true;
        }

        // For new records, no cycle is possible
        if (!$this->exists) {
            return false;
        }

        $parentColumn = $this->getParentColumn();
        $currentId = $proposedParentId;
        $visited = [];
        $depth = 0;
        $maxDepth = $this->getMaxHierarchyDepth();

        while ($currentId !== null && $depth < $maxDepth) {
            // Found the current entity in the ancestor chain = cycle
            if ($currentId === $this->getKey()) {
                return true;
            }

            // Already visited this node = existing cycle in data
            if (isset($visited[$currentId])) {
                return true;
            }
            $visited[$currentId] = true;

            // Find the parent of the current node, in this record's partition, deleted or not: a
            // soft-deleted ancestor comes back with its parent column as it is when it is restored,
            // so a loop through it is a loop. The notDeleted scope ended the walk there, and a move
            // closing a loop through a soft-deleted record was saved (verification/smt/m20_trees.py
            // (T4); CORE-RESTORE, 2026-12-06). A row that is gone (archived) cannot come back: the
            // chain ends there.
            $ancestor = $this->hierarchyQuery($currentId, true)->first();

            if ($ancestor === null) {
                return false; // End of chain
            }

            // a parent id is a string; null or '' is the root (the next lookup of '' found
            // nothing, the end of the chain, as now)
            $parentId = $ancestor->getAttribute($parentColumn);
            $currentId = is_string($parentId) && $parentId !== '' ? $parentId : null;
            $depth++;
        }

        // Hit max depth - defensive: treat as potential cycle
        return $depth >= $maxDepth;
    }

    /**
     * The row with this record_id, in this record's partition when it has one; soft-deleted too
     * when $withDeleted (the loop check's walk).
     *
     * The partition condition was `property_exists($this, 'partition_id')`: an Eloquent attribute
     * is not a PHP property, so it was never applied and the walk followed parent ids into any
     * partition (system users bypass the partition scope).
     *
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    protected function hierarchyQuery(string $recordId, bool $withDeleted = false): \Illuminate\Database\Eloquent\Builder
    {
        $query = static::query()->where('record_id', $recordId);
        if ($withDeleted) {
            $query->withoutGlobalScope('notDeleted');
        }
        $partitionId = $this->getAttribute('partition_id');
        if (is_string($partitionId) && $partitionId !== '') {
            $query->where('partition_id', $partitionId);
        }

        return $query;
    }

    /**
     * Get all ancestor IDs for this entity (up the hierarchy).
     *
     * @return list<string>
     */
    public function getAncestorIds(?int $maxDepth = null): array
    {
        $maxDepth = $maxDepth ?? $this->getMaxHierarchyDepth();
        $parentColumn = $this->getParentColumn();
        $ancestors = [];
        $currentId = $this->{$parentColumn};
        $depth = 0;

        while (is_string($currentId) && $currentId !== '' && $depth < $maxDepth) {
            if (in_array($currentId, $ancestors, true)) {
                break; // Cycle detected
            }
            $ancestors[] = $currentId;

            $ancestor = $this->hierarchyQuery($currentId)->first();
            if ($ancestor === null) {
                break;
            }

            $currentId = $ancestor->{$parentColumn};
            $depth++;
        }

        return $ancestors;
    }

    /**
     * Get the hierarchy depth of this entity (0 = root, 1 = direct child, etc).
     */
    public function getHierarchyDepth(): int
    {
        return count($this->getAncestorIds());
    }

    /**
     * Check if this entity is a descendant of another entity.
     */
    public function isDescendantOf(string $ancestorId): bool
    {
        return in_array($ancestorId, $this->getAncestorIds(), true);
    }

    /**
     * Check if this entity is an ancestor of another entity.
     */
    public function isAncestorOf(string $descendantId): bool
    {
        $descendant = static::query()->find($descendantId);
        if ($descendant === null) {
            return false;
        }

        return in_array($this->getKey(), $descendant->getAncestorIds(), true);
    }

    /**
     * Safe recursive deletion that prevents infinite loops.
     * Use instead of naive recursive deletion.
     *
     * deleted_by was set only when `property_exists($this, 'deleted_by')` — never, for an
     * Eloquent attribute — so no deletion through here recorded who deleted (nothing calls this
     * today; Task and PrivateMessage declare its child relation).
     *
     * @param  string|null  $deletedBy  The user ID performing the deletion
     * @param  array<array-key, true>  $visited  Internal: tracks visited nodes (by key) to prevent cycles
     * @param  int  $depth  Internal: current recursion depth
     */
    public function safeDeleteWithChildren(?string $deletedBy = null, array &$visited = [], int $depth = 0): int
    {
        $maxDepth = $this->getMaxHierarchyDepth();

        // a saved record's key (record_id): an unsaved model has nothing to delete
        $key = $this->getKey();
        if (! is_string($key) && ! is_int($key)) {
            throw new \LogicException(static::class.'::safeDeleteWithChildren() needs a saved record');
        }

        // Prevent infinite recursion
        if ($depth >= $maxDepth || isset($visited[$key])) {
            return 0;
        }

        $visited[$key] = true;
        $deletedCount = 0;

        // Delete children first (if child relation is defined)
        $childRelation = $this->getChildRelation();
        if ($childRelation && method_exists($this, $childRelation)) {
            $relation = $this->{$childRelation}();
            if (! $relation instanceof \Illuminate\Database\Eloquent\Relations\Relation) {
                throw new \LogicException(static::class."::{$childRelation}() (getChildRelation()) is not a relation");
            }
            foreach ($relation->get() as $child) {
                if (method_exists($child, 'safeDeleteWithChildren')) {
                    $deleted = $child->safeDeleteWithChildren($deletedBy, $visited, $depth + 1);
                    $deletedCount += is_int($deleted) ? $deleted : 0;
                }
            }
        }

        // Set deleted_by if the table has it (saved by the soft delete below; the same cached
        // check as BaseEntity::deleteWithValidation())
        if ($deletedBy !== null && $deletedBy !== ''
            && \NewSolari\Core\Entity\TableColumns::has($this, 'deleted_by')) {
            $this->setAttribute('deleted_by', $deletedBy);
        }

        // Delete self
        $this->delete();
        $deletedCount++;

        return $deletedCount;
    }
}
