<?php

namespace NewSolari\Core\Entity\Traits;

use Illuminate\Database\Eloquent\Builder;
use NewSolari\Core\Entity\DeletionLedger;

/**
 * Soft delete trait using a boolean 'deleted' column.
 *
 * This trait provides soft delete functionality by setting a 'deleted' column to true
 * instead of actually removing records from the database.
 *
 * Usage:
 * 1. Add the trait to your model: use SoftDeletes;
 * 2. Add 'deleted' to your model's $fillable array
 * 3. Ensure your table has a 'deleted' boolean column (default false)
 */
trait SoftDeletes
{
    /**
     * Indicates if the model is currently force deleting.
     *
     * @var bool
     */
    protected $forceDeleting = false;

    /**
     * Boot the soft delete trait for a model.
     */
    public static function bootSoftDeletes(): void
    {
        // Add a global scope to exclude deleted records by default
        static::addGlobalScope('notDeleted', function (Builder $builder) {
            $builder->where($builder->getModel()->getTable() . '.deleted', false);
        });
    }

    /**
     * Initialize the soft delete trait.
     */
    public function initializeSoftDeletes(): void
    {
        // Ensure deleted is cast to boolean
        if (! isset($this->casts['deleted'])) {
            $this->casts['deleted'] = 'boolean';
        }

        // Automatically add 'deleted' to fillable if not already present
        if (! in_array('deleted', $this->fillable)) {
            $this->fillable[] = 'deleted';
        }
    }

    /**
     * Perform the soft delete operation.
     * Sets deleted = true instead of removing the record.
     *
     * @return bool
     */
    public function delete(): bool
    {
        return $this->softDelete();
    }

    /**
     * Explicit soft delete method.
     * Sets deleted = true instead of removing the record.
     *
     * A recorded deletion (DeletionLedger, CORE-RESTORE 2026-12-06): one transaction, and what its
     * listeners soft-delete with it - SoftDeleteCascade's children, HasUnifiedRelationships' rows,
     * Shareable's shares - is recorded as taken by this record, so that restore() brings back
     * exactly that.
     *
     * @return bool
     */
    public function softDelete(): bool
    {
        return DeletionLedger::deleting($this, function (): bool {
            // Fire deleting event
            if ($this->fireModelEvent('deleting') === false) {
                return false;
            }

            // setAttribute()/getAttribute(): what $this->deleted does through Model::__set/__get,
            // spelled out because the trait cannot declare its host's 'deleted' column
            $this->setAttribute('deleted', true);
            $result = $this->save();

            // Fire deleted event
            $this->fireModelEvent('deleted', false);

            return $result;
        });
    }

    /**
     * Force delete the model from the database.
     * This performs an actual hard delete.
     *
     * @return bool|null
     */
    public function forceDelete(): ?bool
    {
        $this->forceDeleting = true;

        return tap(parent::delete(), function () {
            $this->forceDeleting = false;
        });
    }

    /**
     * Determine if the model is currently force deleting.
     *
     * @return bool
     */
    public function isForceDeleting(): bool
    {
        return $this->forceDeleting;
    }

    /**
     * Restore a soft-deleted model, and exactly what its deletion took with it (the owner's answer
     * W4-10, 2026-12-05): the children its cascade deleted, the relationship rows (tag links
     * included) and shares it soft-deleted - each through its own model, so what a child took
     * comes back with it; a relationship row once both its ends are live. Nothing deleted before
     * the deletion or on its own after it comes back (DeletionLedger; tla/relations).
     *
     * @return bool
     */
    public function restore(): bool
    {
        return DeletionLedger::restoring($this, function (): bool {
            // Fire restoring event
            if ($this->fireModelEvent('restoring') === false) {
                return false;
            }

            $this->setAttribute('deleted', false);
            // A restored record is deleted by no one: clear deleted_by where the table has it. Only
            // SoftDeleteCascade's restore cascade cleared it, for children whose $fillable listed it;
            // a record restored itself kept the deleter of its old deletion.
            if (\NewSolari\Core\Entity\TableColumns::has($this, 'deleted_by')) {
                $this->setAttribute('deleted_by', null);
            }
            $result = $this->save();

            // Fire restored event
            $this->fireModelEvent('restored', false);

            return $result;
        });
    }

    /**
     * Check if the model is soft deleted.
     *
     * @return bool
     */
    public function trashed(): bool
    {
        return $this->getAttribute('deleted') === true;
    }

    /**
     * This record's row as it is stored now, or null when it is gone: no row (purged) or soft-deleted.
     * For the re-read after an update's write (DECISIONS-8C, owner 2026-12-13: an update that loses a
     * race with a delete answers 404; d8c-d/HELPER.md, verification/tla/updatedelete).
     *
     * @param  list<string>  $with
     * @return static|null
     */
    public function freshIfLive(array $with = []): ?static
    {
        return $this->rowIfLive($with, false);
    }

    /**
     * freshIfLive(), read FOR UPDATE: for the transaction that writes, before it writes, so that an
     * update which lost the race with a delete stores nothing. A method of its own, not a flag: a
     * `true` at every call site would be a mutant that SQLite (no lock clause) cannot see. On SQLite it
     * takes the database's write lock first (WriteLock::takeFirst()), so that, as the first statement of
     * its transaction, what the transaction reads stays current until it commits (REVIEW8C-D F1).
     *
     * @param  list<string>  $with
     * @return static|null
     */
    public function lockIfLive(array $with = []): ?static
    {
        \NewSolari\Core\Database\WriteLock::takeFirst($this);

        return $this->rowIfLive($with, true);
    }

    /**
     * The one check of "gone". Read by the primary key without the global scopes, as fresh() (the
     * partition and notDeleted scopes would hide the row this decides on), on the write connection
     * (lock() picks it too; SQLite compiles no lock clause and its read takes no lock, so lockIfLive()
     * takes the database's write lock first). A new instance with $with loaded: $this is not changed.
     *
     * @param  list<string>  $with
     * @return static|null
     */
    private function rowIfLive(array $with, bool $lock): ?static
    {
        $row = $lock
            ? $this->newQueryWithoutScopes()->whereKey($this->getKey())->with($with)->lockForUpdate()->first()
            : $this->fresh($with);

        return $row !== null && ! $row->trashed() ? $row : null;
    }

    /**
     * Include soft deleted records in the query.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithDeleted(Builder $query): Builder
    {
        return $query->withoutGlobalScope('notDeleted');
    }

    /**
     * Only include soft deleted records in the query.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOnlyDeleted(Builder $query): Builder
    {
        return $query->withoutGlobalScope('notDeleted')
            ->where($this->getTable() . '.deleted', true);
    }

    /**
     * Register a "restoring" model event callback.
     *
     * @param  \Illuminate\Events\QueuedClosure|callable|array<array-key, mixed>|class-string  $callback  what registerModelEvent() takes (a string is a listener class)
     * @return void
     */
    public static function restoring($callback): void
    {
        static::registerModelEvent('restoring', $callback);
    }

    /**
     * Register a "restored" model event callback.
     *
     * @param  \Illuminate\Events\QueuedClosure|callable|array<array-key, mixed>|class-string  $callback  what registerModelEvent() takes (a string is a listener class)
     * @return void
     */
    public static function restored($callback): void
    {
        static::registerModelEvent('restored', $callback);
    }
}
