<?php

namespace NewSolari\Core\Entity\Models;

use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Support\IdentityModels;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class EntityRelationship extends BaseEntity
{
    /**
     * The one rule for a relationship ("link") type, wherever a type enters: the create and sync
     * routes (RelationshipControllerTrait) and HasUnifiedRelationships::attachEntity() /
     * syncEntities(). Types are free text (the owner's answer of 2026-12-06): any string with a
     * non-blank character, at most the column's 64 characters, stored as given. The routes'
     * value is the request's after the input middleware (trimmed, a blank one null).
     * RelationshipTypeRuleTest.
     */
    public const TYPE_RULE = 'required|string|max:64';

    /**
     * Refuse a relationship type TYPE_RULE does not take (a ValidationException: a 422 on a
     * route). attachEntity() took any string: a blank type was stored, and one over 64
     * characters was stored on SQLite and a database error on MySQL.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public static function checkType(mixed $relationshipType): void
    {
        \Illuminate\Support\Facades\Validator::make(
            ['relationship_type' => $relationshipType],
            ['relationship_type' => self::TYPE_RULE],
        )->validate();
    }

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'entity_relationships';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'record_id',
        'partition_id',
        'source_type',
        'source_id',
        'target_type',
        'target_id',
        'relationship_type',
        'relationship_subtype',
        'metadata',
        'priority',
        'is_primary',
        'created_by',
        'updated_by',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'metadata' => 'array',
        'priority' => 'integer',
        'is_primary' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * The validation rules for the entity.
     *
     * @var array<string, string>
     */
    protected $validations = [
        'source_type' => 'required|string|max:64',
        'source_id' => 'required|string|max:36',
        'target_type' => 'required|string|max:64',
        'target_id' => 'required|string|max:36',
        'relationship_type' => self::TYPE_RULE,
        'relationship_subtype' => 'nullable|string|max:64',
        'metadata' => 'nullable|array',
        'priority' => 'nullable|integer|min:0',
        'is_primary' => 'nullable|boolean',
        'partition_id' => 'required|string|max:36|exists:identity_partitions,record_id',
        'created_by' => 'required|string|max:36|exists:identity_users,record_id',
        'updated_by' => 'nullable|string|max:36|exists:identity_users,record_id',
    ];

    /**
     * The event map for the model.
     *
     * @var array<string, class-string>
     */
    protected $dispatchesEvents = [
        'creating' => \NewSolari\Core\Events\RelationshipCreating::class,
        'created' => \NewSolari\Core\Events\RelationshipCreated::class,
        'updating' => \NewSolari\Core\Events\RelationshipUpdating::class,
        'updated' => \NewSolari\Core\Events\RelationshipUpdated::class,
        'deleting' => \NewSolari\Core\Events\RelationshipDeleting::class,
        'deleted' => \NewSolari\Core\Events\RelationshipDeleted::class,
    ];

    /**
     * Get the source entity (polymorphic relation).
     *
     * @return \Illuminate\Database\Eloquent\Relations\MorphTo<\Illuminate\Database\Eloquent\Model, $this>
     */
    public function source(): \Illuminate\Database\Eloquent\Relations\MorphTo
    {
        return $this->morphTo('source', 'source_type', 'source_id', 'record_id');
    }

    /**
     * Get the target entity (polymorphic relation).
     *
     * @return \Illuminate\Database\Eloquent\Relations\MorphTo<\Illuminate\Database\Eloquent\Model, $this>
     */
    public function target(): \Illuminate\Database\Eloquent\Relations\MorphTo
    {
        return $this->morphTo('target', 'target_type', 'target_id', 'record_id');
    }

    /**
     * Get the partition this relationship belongs to.
     *
     * @return BelongsTo<\Illuminate\Database\Eloquent\Model, $this>
     */
    public function partition(): BelongsTo
    {
        return $this->belongsTo(IdentityModels::partition(), 'partition_id', 'record_id');
    }

    /**
     * Get the user who created this relationship.
     *
     * @return BelongsTo<\Illuminate\Database\Eloquent\Model, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(IdentityModels::user(), 'created_by', 'record_id');
    }

    /**
     * Get the user who last updated this relationship.
     *
     * @return BelongsTo<\Illuminate\Database\Eloquent\Model, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(IdentityModels::user(), 'updated_by', 'record_id');
    }

    /**
     * Scope a query to only include relationships with a specific source type.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeBySourceType(Builder $query, string $sourceType): Builder
    {
        return $query->where('source_type', $sourceType);
    }

    /**
     * Scope a query to only include relationships with a specific source.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeBySource(Builder $query, string $sourceType, string $sourceId): Builder
    {
        return $query->where('source_type', $sourceType)
            ->where('source_id', $sourceId);
    }

    /**
     * Scope a query to only include relationships with a specific target type.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeByTargetType(Builder $query, string $targetType): Builder
    {
        return $query->where('target_type', $targetType);
    }

    /**
     * Scope a query to only include relationships with a specific target.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeByTarget(Builder $query, string $targetType, string $targetId): Builder
    {
        return $query->where('target_type', $targetType)
            ->where('target_id', $targetId);
    }

    /**
     * Scope a query to only include relationships of a specific type.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeByRelationshipType(Builder $query, string $relationshipType): Builder
    {
        return $query->where('relationship_type', $relationshipType);
    }

    /**
     * Scope a query to only include primary relationships.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePrimary(Builder $query): Builder
    {
        return $query->where('is_primary', true);
    }

    /**
     * Scope a query to only include relationships in a specific partition.
     *
     * @param  Builder<static>  $query  static: BelongsToPartition::scopeInPartition()'s type
     * @return Builder<static>
     */
    public function scopeInPartition(Builder $query, string $partitionId): Builder
    {
        return $query->where('partition_id', $partitionId);
    }

    /**
     * Scope a query to order by priority.
     *
     * @param  Builder<self>  $query
     * @param  'asc'|'desc'  $direction
     * @return Builder<self>
     */
    public function scopeOrderByPriority(Builder $query, string $direction = 'desc'): Builder
    {
        return $query->orderBy('priority', $direction);
    }

    /**
     * Get a metadata value by key.
     */
    public function getMetadataValue(string $key, mixed $default = null): mixed
    {
        return data_get($this->metadata, $key, $default);
    }

    /**
     * Set a metadata value by key.
     *
     * @return $this
     */
    public function setMetadataValue(string $key, mixed $value): self
    {
        // Arr::set(): data_set() on an array, typed (data_set's target is a by-reference mixed)
        $metadata = $this->metadata ?? [];
        Arr::set($metadata, $key, $value);
        $this->metadata = $metadata;

        return $this;
    }

    /**
     * Merge metadata with existing metadata.
     *
     * @param  array<string, mixed>  $metadata  free-form, per relationship type
     * @return $this
     */
    public function mergeMetadata(array $metadata): self
    {
        $this->metadata = array_merge($this->metadata ?? [], $metadata);

        return $this;
    }

    // (hasInverse() and createInverse() went with the relationship type registry on 2026-12-06,
    // C-99..C-102: no caller - a relationship is one bidirectional row - and the inverse types
    // they read were never registered.)

    /**
     * Get a human-readable description of this relationship.
     */
    public function getDescriptionAttribute(): string
    {
        return sprintf(
            '%s (%s) %s %s (%s)',
            $this->source_type,
            $this->source_id,
            $this->relationship_type,
            $this->target_type,
            $this->target_id
        );
    }

}
