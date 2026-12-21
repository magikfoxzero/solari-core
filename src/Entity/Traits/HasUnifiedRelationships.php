<?php

namespace NewSolari\Core\Entity\Traits;

use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Entity\Models\EntityTypeRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;

trait HasUnifiedRelationships
{
    /**
     * Boot the HasUnifiedRelationships trait.
     * This registers a deleting event to clean up relationships when an entity is deleted.
     */
    public static function bootHasUnifiedRelationships(): void
    {
        static::deleting(function ($model) {
            // Soft delete all relationships involving this entity
            $model->softDeleteAllRelationships();
        });
    }

    /**
     * Soft delete all relationships involving this entity.
     * This is called automatically when the entity is deleted.
     *
     * Uses batch update to avoid N+1 query performance issues.
     * Note: entity_relationships table uses simple boolean soft delete (deleted column only),
     * not the full deleted_at/deleted_by audit columns used by BaseEntity.
     *
     * The rows are recorded as taken by this entity's deletion (DeletionLedger, 2026-12-06), so its
     * restore brings exactly them back (each once its other end is live); a row unlinked before
     * is not live here, so it is not taken and stays unlinked.
     *
     * @return int Number of relationships deleted
     */
    public function softDeleteAllRelationships(): int
    {
        $entityType = $this->getEntityType();
        $entityId = $this->getKey();

        // The live rows of either end, locked (the deletion's transaction) so that the rows recorded
        // are the rows soft-deleted
        $ids = [];
        foreach (EntityRelationship::where(function ($q) use ($entityType, $entityId) {
            $q->where(function ($subQ) use ($entityType, $entityId) {
                $subQ->where('source_type', $entityType)
                    ->where('source_id', $entityId);
            })
                ->orWhere(function ($subQ) use ($entityType, $entityId) {
                    $subQ->where('target_type', $entityType)
                        ->where('target_id', $entityId);
                });
        })
            ->where('deleted', false) // Only update non-deleted records
            ->lockForUpdate()
            ->pluck('record_id') as $id) {
            if (is_string($id)) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return 0;
        }

        // One batch update instead of individual delete() calls (N+1)
        $count = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $count += EntityRelationship::withoutGlobalScopes()->whereIn('record_id', $chunk)
                ->where('deleted', false)
                ->update(['deleted' => true]);
        }
        DeletionLedger::taken($this, DeletionLedger::RELATIONSHIPS, $ids, EntityRelationship::class);

        return $count;
    }

    /**
     * Get all relationships where this entity is the source.
     *
     * @return MorphMany<EntityRelationship, $this>
     */
    public function relationshipsAsSource(): MorphMany
    {
        return $this->morphMany(
            EntityRelationship::class,
            'source',
            'source_type',
            'source_id',
            $this->getKeyName()
        );
    }

    /**
     * Get all relationships where this entity is the target.
     *
     * @return MorphMany<EntityRelationship, $this>
     */
    public function relationshipsAsTarget(): MorphMany
    {
        return $this->morphMany(
            EntityRelationship::class,
            'target',
            'target_type',
            'target_id',
            $this->getKeyName()
        );
    }

    /**
     * Get all relationships (both as source and target).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, EntityRelationship>
     */
    public function allRelationships(): Collection
    {
        // Load relationships if not already loaded to avoid N+1 queries
        if (! $this->relationLoaded('relationshipsAsSource') || ! $this->relationLoaded('relationshipsAsTarget')) {
            $this->load(['relationshipsAsSource', 'relationshipsAsTarget']);
        }

        return $this->relationshipsAsSource
            ->merge($this->relationshipsAsTarget);
    }

    /**
     * Attach an entity with a specific relationship type.
     *
     * BIDIRECTIONAL: Relationships are stored as a SINGLE record. When creating,
     * we check if a relationship already exists in EITHER direction (A->B or B->A)
     * with the same relationship_type. If found, we return/update that existing record.
     *
     * The type is free text under EntityRelationship::TYPE_RULE (a ValidationException
     * otherwise), the same rule the routes apply; no type is looked up, refused as unknown or
     * asked for metadata (the type registry went on 2026-12-06, C-99..C-102). A target named by
     * id and type is stored under its morph class, whichever morph alias names it
     * (storedEntityType(): 'folders' is stored 'folder', D-12).
     *
     * @param  Model|string  $entity  Entity model or ID
     * @param  array<string, mixed>  $options  Additional options (priority, is_primary, etc.)
     * @param  array<string, mixed>  $metadata
     *
     * @throws \Illuminate\Validation\ValidationException a type TYPE_RULE refuses
     */
    public function attachEntity(
        Model|string $entity,
        string $relationshipType,
        array $metadata = [],
        array $options = []
    ): EntityRelationship {
        EntityRelationship::checkType($relationshipType);

        // Resolve entity if it's an ID
        if (is_string($entity)) {
            $targetType = $options['target_type'] ?? null;
            if (! is_string($targetType) || $targetType === '') {
                throw new \InvalidArgumentException('target_type must be provided when entity is an ID');
            }
            $targetType = $this->storedEntityType($targetType);
            $targetId = $entity;
        } else {
            $targetType = $this->getEntityType($entity);
            $targetId = $entity->getKey();
        }

        // Determine created_by value
        $createdBy = Auth::id() ?? ($options['created_by'] ?? null);
        if (! $createdBy) {
            throw new \InvalidArgumentException('created_by is required but could not be determined from Auth::id() or options');
        }

        $partitionId = $this->partition_id ?? ($options['partition_id'] ?? null);
        $sourceType = $this->getEntityType();
        $sourceId = $this->getKey();

        // Validate target entity belongs to the same partition (multi-tenancy isolation)
        if ($entity instanceof Model && isset($entity->partition_id) && $partitionId !== null) {
            if ($entity->partition_id !== $partitionId) {
                throw new \InvalidArgumentException('Cannot create relationship with entity from different partition');
            }
        }

        // The row a new link writes: the same columns whether it is created or revived
        $row = [
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'relationship_type' => $relationshipType,
            'relationship_subtype' => $options['relationship_subtype'] ?? null,
            'metadata' => $metadata,
            'priority' => $options['priority'] ?? 0,
            'is_primary' => $options['is_primary'] ?? false,
            'partition_id' => $partitionId,
            'created_by' => $createdBy,
        ];

        // BIDIRECTIONAL: Check for existing relationship in EITHER direction atomically
        // This ensures we have only ONE record for a bidirectional relationship
        // Use DB transaction with locking to prevent race conditions (LOGIC-MED-004).
        // (A type the registry marked allows_duplicates skipped this lookup; none was ever
        // registered, and the registry is gone.)
        $relationship = \NewSolari\Core\Database\WriteLock::transaction(EntityRelationship::class, function () use (
            $partitionId, $relationshipType, $sourceType, $sourceId, $targetType, $targetId,
            $options, $metadata, $createdBy, $row
        ) {
            // Check forward direction first with lock
            $existingRelationship = EntityRelationship::where('partition_id', $partitionId)
                ->where('relationship_type', $relationshipType)
                ->where(function ($query) use ($sourceType, $sourceId, $targetType, $targetId) {
                    // Check forward direction: this entity -> target
                    $query->where(function ($q) use ($sourceType, $sourceId, $targetType, $targetId) {
                        $q->where('source_type', $sourceType)
                            ->where('source_id', $sourceId)
                            ->where('target_type', $targetType)
                            ->where('target_id', $targetId);
                    })
                    // OR check reverse direction: target -> this entity
                        ->orWhere(function ($q) use ($sourceType, $sourceId, $targetType, $targetId) {
                            $q->where('source_type', $targetType)
                                ->where('source_id', $targetId)
                                ->where('target_type', $sourceType)
                                ->where('target_id', $sourceId);
                        });
                })
                ->lockForUpdate()
                ->first();

            if ($existingRelationship) {
                // Update existing relationship with new metadata/options
                $existingRelationship->update([
                    'relationship_subtype' => $options['relationship_subtype'] ?? $existingRelationship->relationship_subtype,
                    'metadata' => $metadata ?: $existingRelationship->metadata,
                    'priority' => $options['priority'] ?? $existingRelationship->priority,
                    'is_primary' => $options['is_primary'] ?? $existingRelationship->is_primary,
                    'updated_by' => $createdBy,
                ]);

                // read under the row lock taken above: it cannot have been deleted
                return $existingRelationship->fresh()
                    ?? throw new \LogicException("Relationship {$existingRelationship->record_id} vanished under its row lock");
            }

            // Create new relationship (single record, no inverse needed)
            return $this->createOrReviveRelationship($row);
        });

        // (create_inverse is ignored: a relationship is one bidirectional row.)

        return $relationship;
    }

    /**
     * The type a relationship row stores for an end named $type: what getEntityType() stores for
     * a record of the class $type names (its morph class), whichever of the class's morph aliases
     * $type is. The routes took target_type as sent: the SPA sends the plural ('notes',
     * 'folders'), stored as such, while a record's own side is stored under its morph class
     * ('note', 'folder'). The same link then had two spellings: relationshipsAsTarget() (a morph
     * relation: the morph class) did not see the plural rows, and folders' item counts
     * (FolderItemCounts, by morph class) missed items linked as 'folders' (D-12, 2026-12-06). A
     * type the morph map does not know is stored as given.
     */
    protected function storedEntityType(string $type): string
    {
        $class = Relation::getMorphedModel($type);
        if ($class === null) { // (a morph map entry is a model class: class-string<Model>)
            return $type;
        }

        return $this->getEntityType(new $class);
    }

    /**
     * A new relationship row, or the soft-deleted row of the same key brought back as that new
     * row. idx_unique_relationship (source type and id, target type and id, relationship_type,
     * partition_id) covers deleted rows too, while the lookups before this see live rows only:
     * linking two records again after their link was removed (DELETE .../relationships/{id}, a
     * sync, detachTag(), or a deletion of one of them) wrote a second row with the same key, an
     * integrity-constraint violation answered 500 (CORE-REL, 2026-12-02). The revived row is what
     * create() would write: this request's subtype, metadata, priority, primary flag and creator,
     * created now, updated by no one.
     *
     * Runs inside the caller's transaction (the deleted row is locked).
     *
     * @param  array<string, mixed>  $row  the columns create() would write
     */
    private function createOrReviveRelationship(array $row): EntityRelationship
    {
        $deleted = EntityRelationship::withoutGlobalScope('notDeleted')
            ->where('deleted', true)
            ->where('source_type', $row['source_type'])
            ->where('source_id', $row['source_id'])
            ->where('target_type', $row['target_type'])
            ->where('target_id', $row['target_id'])
            ->where('relationship_type', $row['relationship_type'])
            ->where('partition_id', $row['partition_id'])
            ->lockForUpdate()
            ->first();

        if ($deleted === null) {
            return EntityRelationship::create($row);
        }

        $deleted->forceFill($row + ['deleted' => false, 'updated_by' => null]);
        $deleted->setCreatedAt($deleted->freshTimestamp());
        $deleted->save();
        // a new link: no deletion holds the row any more (its unlink's entry, DeletionLedger)
        $revivedId = $deleted->getKey();
        if (is_string($revivedId)) {
            DeletionLedger::forget($deleted->getConnection(), DeletionLedger::RELATIONSHIPS, [$revivedId]);
        }

        return $deleted;
    }

    /**
     * Detach an entity (archives to history before deleting).
     * BIDIRECTIONAL: Finds and deletes relationships in EITHER direction.
     *
     * @param  Model|string|null  $entity  Entity model, ID, or null for all
     * @param  string|null  $relationshipType  Specific type or null for all types
     * @param  string|null  $deletedBy  User ID who is deleting (defaults to Auth::id())
     * @return int Number of relationships deleted
     */
    public function detachEntity(Model|string|null $entity = null, ?string $relationshipType = null, ?string $deletedBy = null): int
    {
        $deletedBy = $deletedBy ?? Auth::id();
        if (! $deletedBy) {
            throw new \InvalidArgumentException('deletedBy is required for audit trail');
        }

        $sourceType = $this->getEntityType();
        $sourceId = $this->getKey();

        // Build query to find relationships in EITHER direction
        $query = EntityRelationship::where(function ($q) use ($sourceType, $sourceId, $entity) {
            if ($entity) {
                $targetId = is_string($entity) ? $entity : $entity->getKey();
                $targetType = is_string($entity) ? null : $this->getEntityType($entity);

                // Check forward direction: this entity -> target
                $q->where(function ($subQ) use ($sourceType, $sourceId, $targetId, $targetType) {
                    $subQ->where('source_type', $sourceType)
                        ->where('source_id', $sourceId)
                        ->where('target_id', $targetId);
                    if ($targetType) {
                        $subQ->where('target_type', $targetType);
                    }
                })
                // OR check reverse direction: target -> this entity
                    ->orWhere(function ($subQ) use ($sourceType, $sourceId, $targetId, $targetType) {
                        $subQ->where('target_type', $sourceType)
                            ->where('target_id', $sourceId)
                            ->where('source_id', $targetId);
                        if ($targetType) {
                            $subQ->where('source_type', $targetType);
                        }
                    });
            } else {
                // No specific entity - find all relationships involving this entity
                $q->where(function ($subQ) use ($sourceType, $sourceId) {
                    $subQ->where('source_type', $sourceType)
                        ->where('source_id', $sourceId);
                })
                    ->orWhere(function ($subQ) use ($sourceType, $sourceId) {
                        $subQ->where('target_type', $sourceType)
                            ->where('target_id', $sourceId);
                    });
            }
        });

        if ($relationshipType) {
            $query->where('relationship_type', $relationshipType);
        }

        // Soft delete each relationship
        $relationships = $query->get();
        $count = 0;

        foreach ($relationships as $relationship) {
            $relationship->delete();
            $count++;
        }

        return $count;
    }

    /**
     * Sync entities for a specific relationship type.
     * BIDIRECTIONAL: Checks both directions when looking for existing relationships.
     *
     * The type is checked as attachEntity() checks it (EntityRelationship::TYPE_RULE), and
     * $entityType read as attachEntity() stores it (storedEntityType()), so a link made under
     * another alias of the same class is the same link, not one to detach and attach again.
     *
     * @param  array<Model|string>  $entities  Array of entity IDs or models
     * @param  array<string, mixed>  $options
     * @return array{attached: list<string>, detached: list<string>, updated: list<string>} ['attached' => [], 'detached' => [], 'updated' => []]
     *
     * @throws \Illuminate\Validation\ValidationException a type TYPE_RULE refuses
     */
    public function syncEntities(
        string $entityType,
        array $entities,
        string $relationshipType,
        array $options = []
    ): array {
        EntityRelationship::checkType($relationshipType);
        $entityType = $this->storedEntityType($entityType);

        $results = [
            'attached' => [],
            'detached' => [],
            'updated' => [],
        ];

        $sourceType = $this->getEntityType();
        $sourceId = $this->getKey();

        // BIDIRECTIONAL: Get existing relationships in BOTH directions
        $existingRelationships = EntityRelationship::where('relationship_type', $relationshipType)
            ->where(function ($q) use ($sourceType, $sourceId, $entityType) {
                // Forward: this entity -> target of entityType
                $q->where(function ($subQ) use ($sourceType, $sourceId, $entityType) {
                    $subQ->where('source_type', $sourceType)
                        ->where('source_id', $sourceId)
                        ->where('target_type', $entityType);
                })
                // Reverse: entityType -> this entity
                    ->orWhere(function ($subQ) use ($sourceType, $sourceId, $entityType) {
                        $subQ->where('source_type', $entityType)
                            ->where('target_type', $sourceType)
                            ->where('target_id', $sourceId);
                    });
            })
            ->get();

        // Build a map of existing relationships by "the other entity's ID"
        $existing = [];
        foreach ($existingRelationships as $rel) {
            // Determine the "other" entity ID (the one that's not this entity)
            $otherId = ($rel->source_id === $sourceId) ? $rel->target_id : $rel->source_id;
            $existing[$otherId] = $rel;
        }

        // Normalize entities to IDs (a record's key is its record_id, a string)
        $entityIds = [];
        foreach ($entities as $entity) {
            $id = $entity instanceof Model ? $entity->getKey() : $entity;
            if (! is_string($id)) {
                throw new \InvalidArgumentException('syncEntities() takes records or record ids; a record without a string key was given');
            }
            $entityIds[] = $id;
        }

        // The metadata to set: the caller's (request) data, an object. A list or another type
        // is the client's error (422), as the attach would have stored it unchecked.
        $metadata = ArrayShape::objectOrNull($options, 'metadata', DataOrigin::Input) ?? [];

        // Determine what to attach, update, and detach
        $existingIds = array_keys($existing);
        $toAttach = array_diff($entityIds, $existingIds);
        $toDetach = array_diff($existingIds, $entityIds);
        $toUpdate = array_intersect($entityIds, $existingIds);

        // Attach new relationships
        foreach ($toAttach as $entityId) {
            $relationship = $this->attachEntity(
                $entityId,
                $relationshipType,
                $metadata,
                array_merge($options, ['target_type' => $entityType])
            );
            $results['attached'][] = $relationship->record_id;
        }

        // Update existing relationships if metadata provided
        if ($metadata !== []) {
            foreach ($toUpdate as $entityId) {
                $relationship = $existing[$entityId];
                $relationship->update([
                    'metadata' => $metadata,
                    'updated_by' => Auth::id() ?? $relationship->created_by,
                ]);
                $results['updated'][] = $relationship->record_id;
            }
        }

        // Soft delete removed relationships
        foreach ($toDetach as $entityId) {
            $relationship = $existing[$entityId];
            $relationship->delete();
            $results['detached'][] = $relationship->record_id;
        }

        return $results;
    }

    /**
     * Check if this entity has a relationship with another entity.
     * BIDIRECTIONAL: Checks both directions (this->target OR target->this)
     */
    public function hasEntity(Model|string $entity, ?string $relationshipType = null): bool
    {
        $sourceType = $this->getEntityType();
        $sourceId = $this->getKey();

        if (is_string($entity)) {
            $targetId = $entity;
            $targetType = null; // Unknown when passed as string
        } else {
            $targetType = $this->getEntityType($entity);
            $targetId = $entity->getKey();
        }

        $query = EntityRelationship::where(function ($q) use ($sourceType, $sourceId, $targetId, $targetType) {
            // Check forward direction: this entity -> target
            $q->where(function ($subQ) use ($sourceType, $sourceId, $targetId, $targetType) {
                $subQ->where('source_type', $sourceType)
                    ->where('source_id', $sourceId)
                    ->where('target_id', $targetId);
                if ($targetType) {
                    $subQ->where('target_type', $targetType);
                }
            })
            // OR check reverse direction: target -> this entity
                ->orWhere(function ($subQ) use ($sourceType, $sourceId, $targetId, $targetType) {
                    $subQ->where('target_type', $sourceType)
                        ->where('target_id', $sourceId)
                        ->where('source_id', $targetId);
                    if ($targetType) {
                        $subQ->where('source_type', $targetType);
                    }
                });
        });

        if ($relationshipType) {
            $query->where('relationship_type', $relationshipType);
        }

        return $query->exists();
    }

    /**
     * Get all related entities of a specific type.
     *
     * @return Collection<int, Model>
     */
    public function getRelatedEntities(string $entityType, ?string $relationshipType = null): Collection
    {
        $query = $this->relationshipsAsSource()
            ->where('target_type', $entityType);

        if ($relationshipType) {
            $query->where('relationship_type', $relationshipType);
        }

        $relationships = $query->with('target')->get();

        return $relationships->map(fn ($rel) => $rel->target)->filter();
    }

    /**
     * Get relationship metadata for a specific entity.
     *
     * @return array<string, mixed>|null
     */
    public function getRelationshipMetadata(Model|string $entity, string $relationshipType): ?array
    {
        $query = $this->relationshipsAsSource()
            ->where('relationship_type', $relationshipType);

        if (is_string($entity)) {
            $query->where('target_id', $entity);
        } else {
            $query->where('target_type', $this->getEntityType($entity))
                ->where('target_id', $entity->getKey());
        }

        $relationship = $query->first();

        // stored metadata is an object (attachEntity() takes array<string, mixed>); a list is our
        // own malformed data, a logged 500
        return $relationship?->metadata === null
            ? null
            : ArrayShape::asObject($relationship->metadata, DataOrigin::Internal, 'metadata');
    }

    /**
     * Update relationship metadata.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function updateRelationshipMetadata(Model|string $entity, string $relationshipType, array $metadata): bool
    {
        $query = $this->relationshipsAsSource()
            ->where('relationship_type', $relationshipType);

        if (is_string($entity)) {
            $query->where('target_id', $entity);
        } else {
            $query->where('target_type', $this->getEntityType($entity))
                ->where('target_id', $entity->getKey());
        }

        $relationship = $query->first();

        if (! $relationship) {
            return false;
        }

        // (Metadata is free-form: no registered type's schema checks it any more.)
        return $relationship->update([
            'metadata' => $metadata,
            'updated_by' => Auth::id() ?? $relationship->created_by,
        ]);
    }

    /**
     * Get the entity type key for a model.
     *
     * This method determines the entity type identifier used for polymorphic relationships.
     * It prioritizes the EntityTypeRegistry, then falls back to Laravel's morph map alias,
     * which ensures consistency with MorphMany/MorphTo queries.
     */
    protected function getEntityType(?Model $model = null): string
    {
        $model = $model ?? $this;
        $class = get_class($model);

        // Try to find in registry first
        $registry = EntityTypeRegistry::findByModelClass($class);

        if ($registry) {
            return $registry->type_key;
        }

        // Fallback: use Laravel's morph class (respects morphMap in AppServiceProvider)
        // This ensures consistency between attachEntity() and MorphMany queries
        return $model->getMorphClass();
    }

    /**
     * Get relationships grouped by type.
     *
     * @return Collection<array-key, \Illuminate\Database\Eloquent\Collection<int, EntityRelationship>>
     */
    public function getRelationshipsByType(): Collection
    {
        // Load relationship if not already loaded to avoid N+1 query
        if (! $this->relationLoaded('relationshipsAsSource')) {
            $this->load('relationshipsAsSource');
        }

        return $this->relationshipsAsSource->groupBy('relationship_type');
    }

    /**
     * Get count of relationships by type.
     *
     * @return Collection<array-key, int> count per relationship type
     */
    public function getRelationshipCounts(): Collection
    {
        // count(*) comes back as the driver's integer or numeric string: as an int
        return $this->relationshipsAsSource()
            ->select('relationship_type', DB::raw('count(*) as count'))
            ->groupBy('relationship_type')
            ->pluck('count', 'relationship_type')
            ->map(fn ($count): int => is_numeric($count) ? (int) $count : 0);
    }
}
