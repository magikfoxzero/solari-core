<?php

namespace NewSolari\Core\Entity\Traits;

use NewSolari\Core\Entity\Scopes\PartitionScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trait for models that belong to a partition (multi-tenant).
 *
 * This trait adds:
 * - Global scope for automatic partition filtering
 * - Relationship to the partition
 * - Helper scopes for querying across partitions
 *
 * To opt out of partition scope (for child tables that inherit partition
 * from their parent), set the property in your model:
 *
 *     protected $hasPartitionScope = false;
 *
 * @see DB-HIGH-002 - Missing Global Partition Scopes
 */
trait BelongsToPartition
{
    /**
     * Boot the BelongsToPartition trait.
     *
     * Only adds the partition scope if the model has $hasPartitionScope = true
     * (which is the default) or if the property is not defined.
     */
    public static function bootBelongsToPartition(): void
    {
        // What the class declares, read without an instance: Laravel 13 refuses `new static` while the model is
        // booting. In boot, not in whenBooted(): that runs once the model counts as booted, so a failure there
        // would leave the model unscoped for the rest of the process; here the boot itself fails.
        $declared = (new \ReflectionClass(static::class))->getDefaultProperties();

        // Allow models to opt out of partition scope by setting $hasPartitionScope = false
        // This is useful for child tables that don't have their own partition_id column
        // (e.g., FileVersion, EntityAddress, TaskChecklist)
        if (($declared['hasPartitionScope'] ?? null) === false) {
            return;
        }

        // Check if model actually has partition_id in its fillable or table schema
        // If not, skip adding the scope to prevent SQL errors
        if (! in_array('partition_id', (array) ($declared['fillable'] ?? []), true) &&
            ! array_key_exists('hasPartitionScope', $declared)) {
            return;
        }

        static::addGlobalScope(PartitionScope::SCOPE_NAME, new PartitionScope);
    }

    /**
     * Get the partition this model belongs to.
     *
     * Note: This method is only defined if the model doesn't already have it.
     * Most models already define their own partition() relationship.
     *
     * To use: If your model doesn't have partition(), you can call:
     *   $this->getPartitionRelation()
     *
     * @return BelongsTo<\Illuminate\Database\Eloquent\Model, $this>
     */
    public function getPartitionRelation(): BelongsTo
    {
        return $this->belongsTo(\NewSolari\Core\Support\IdentityModels::partition(), 'partition_id', 'record_id');
    }

    /**
     * Scope to query records in a specific partition.
     * Removes the automatic partition scope and filters by the given partition.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeInPartition(Builder $query, string $partitionId): Builder
    {
        return $query->withoutGlobalScope(PartitionScope::SCOPE_NAME)
            ->where($this->getTable().'.partition_id', $partitionId);
    }

    /**
     * inPartition() under the name PartitionScope used to register as a Builder macro
     * (`Model::forPartition($id)`), which analysis could not see. A scope now, like the others.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForPartition(Builder $query, string $partitionId): Builder
    {
        return $this->scopeInPartition($query, $partitionId);
    }

    /**
     * Scope to query records without partition filtering.
     * Use with caution - only for admin/system operations.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithoutPartitionScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope(PartitionScope::SCOPE_NAME);
    }

    /**
     * Check if this model belongs to the given partition.
     */
    public function belongsToPartitionId(string $partitionId): bool
    {
        return $this->getAttribute('partition_id') === $partitionId;
    }
}
