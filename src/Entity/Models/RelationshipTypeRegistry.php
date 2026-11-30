<?php

namespace NewSolari\Core\Entity\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;

class RelationshipTypeRegistry extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'relationship_type_registry';

    /**
     * The primary key for the model.
     *
     * @var string
     */
    protected $primaryKey = 'type_key';

    /**
     * The "type" of the primary key ID.
     *
     * @var string
     */
    protected $keyType = 'string';

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'type_key',
        'category',
        'display_name',
        'description',
        'inverse_type',
        'allows_duplicates',
        'requires_metadata',
        'metadata_schema',
        'supports_priority',
        'supports_primary',
        'is_active',
        'is_system',
        'plugin_id',
        'config',
        'created_by',
        'updated_by',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'allows_duplicates' => 'boolean',
        'requires_metadata' => 'boolean',
        'metadata_schema' => 'array',
        'supports_priority' => 'boolean',
        'supports_primary' => 'boolean',
        'is_active' => 'boolean',
        'is_system' => 'boolean',
        'config' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Cache key prefix for relationship types.
     *
     * @var string
     */
    const CACHE_KEY = 'relationship_type_registry';

    /**
     * Cache TTL in seconds (1 hour).
     *
     * @var int
     */
    const CACHE_TTL = 3600;

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        // Clear cache when relationship types are modified
        static::saved(function () {
            Cache::forget(self::CACHE_KEY);
        });

        static::deleted(function () {
            Cache::forget(self::CACHE_KEY);
        });
    }

    /**
     * Get the inverse relationship type.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<self, $this>
     */
    public function inverseType()
    {
        return $this->belongsTo(RelationshipTypeRegistry::class, 'inverse_type', 'type_key');
    }

    /**
     * Scope a query to only include active relationship types.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope a query to only include system relationship types.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSystem(Builder $query): Builder
    {
        return $query->where('is_system', true);
    }

    /**
     * Scope a query to only include custom (non-system) relationship types.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCustom(Builder $query): Builder
    {
        return $query->where('is_system', false);
    }

    /**
     * Scope a query to filter by category.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInCategory(Builder $query, string $category): Builder
    {
        return $query->where('category', $category);
    }

    /**
     * Scope a query to filter by plugin.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForPlugin(Builder $query, string $pluginId): Builder
    {
        return $query->where('plugin_id', $pluginId);
    }

    /**
     * Get the category for this relationship type.
     */
    public function getCategory(): string
    {
        return $this->category;
    }

    /**
     * Get the metadata schema.
     *
     * @return array<string, mixed>|null
     */
    public function getMetadataSchema(): ?array
    {
        // a JSON Schema is an object; a stored list is our own malformed data (a logged 500)
        return $this->metadata_schema === null
            ? null
            : ArrayShape::asObject($this->metadata_schema, DataOrigin::Internal, 'metadata_schema');
    }

    /**
     * Check if this relationship type allows duplicates.
     */
    public function allowsDuplicates(): bool
    {
        return $this->allows_duplicates;
    }

    /**
     * Check if this relationship type requires metadata.
     */
    public function requiresMetadata(): bool
    {
        return $this->requires_metadata;
    }

    /**
     * Check if this relationship type supports priority.
     */
    public function supportsPriority(): bool
    {
        return $this->supports_priority;
    }

    /**
     * Check if this relationship type supports primary designation.
     */
    public function supportsPrimary(): bool
    {
        return $this->supports_primary;
    }

    /**
     * Get the inverse type key.
     */
    public function getInverseType(): ?string
    {
        return $this->inverse_type;
    }

    /**
     * Validate metadata against the schema.
     *
     * @param  array<string, mixed>  $metadata
     * @throws \Illuminate\Validation\ValidationException
     */
    public function validateMetadata(array $metadata): bool
    {
        $schema = $this->getMetadataSchema();
        if (! $schema) {
            return true;
        }

        // Convert JSON Schema to Laravel validation rules
        $rules = $this->jsonSchemaToValidationRules($schema);

        if (empty($rules)) {
            return true;
        }

        $validator = Validator::make($metadata, $rules);

        if ($validator->fails()) {
            throw new \Illuminate\Validation\ValidationException($validator);
        }

        return true;
    }

    /**
     * Convert JSON Schema to Laravel validation rules.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, list<string>>
     */
    protected function jsonSchemaToValidationRules(array $schema): array
    {
        $rules = [];

        // A stored schema is our own data: a part of the wrong shape (properties not an object, a
        // property definition not an object, required not a list of names) is a logged 500
        // (DataOrigin::Internal), not a TypeError or a silently skipped rule.
        $properties = ArrayShape::objectOrNull($schema, 'properties');
        if ($properties === null) {
            return $rules;
        }
        $required = isset($schema['required']) ? ArrayShape::stringList($schema, 'required') : [];

        foreach (array_keys($properties) as $field) {
            $definition = ArrayShape::object($properties, $field);
            $fieldRules = [];

            // Check if field is required
            if (in_array($field, $required, true)) {
                $fieldRules[] = 'required';
            } elseif (ArrayShape::boolOrNull($definition, 'required') === true) {
                $fieldRules[] = 'required';
            } else {
                $fieldRules[] = 'nullable';
            }

            // Add type validation
            $type = ArrayShape::stringOrNull($definition, 'type');
            if ($type !== null) {
                switch ($type) {
                    case 'string':
                        $fieldRules[] = 'string';
                        if (ArrayShape::stringOrNull($definition, 'format') === 'date-time') {
                            $fieldRules[] = 'date';
                        }
                        break;
                    case 'integer':
                        $fieldRules[] = 'integer';
                        break;
                    case 'number':
                        $fieldRules[] = 'numeric';
                        break;
                    case 'boolean':
                        $fieldRules[] = 'boolean';
                        break;
                    case 'array':
                        $fieldRules[] = 'array';
                        break;
                }
            }

            $rules[$field] = $fieldRules;
        }

        return $rules;
    }

    /**
     * Get a configuration value by key.
     */
    public function getConfigValue(string $key, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }

    /**
     * Set a configuration value by key.
     *
     * @return $this
     */
    public function setConfigValue(string $key, mixed $value): self
    {
        // Arr::set(): data_set() on an array, typed (data_set's target is a by-reference mixed)
        $config = $this->config ?? [];
        Arr::set($config, $key, $value);
        $this->config = $config;

        return $this;
    }

    /**
     * Get all active relationship types (cached).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, self>
     */
    public static function getAllActive()
    {
        return Cache::remember(
            self::CACHE_KEY.':active',
            self::CACHE_TTL,
            fn () => static::active()->get()
        );
    }

    /**
     * Get all relationship types grouped by category (cached).
     *
     * @return \Illuminate\Support\Collection<array-key, \Illuminate\Database\Eloquent\Collection<int, self>>
     */
    public static function getAllByCategory()
    {
        return Cache::remember(
            self::CACHE_KEY.':by_category',
            self::CACHE_TTL,
            fn () => static::active()->get()->groupBy('category')
        );
    }

    /**
     * Find a relationship type by type key (cached).
     *
     * @return self|null from the cached getAllActive() (base-class instances)
     */
    public static function findByTypeKey(string $typeKey): ?self
    {
        $allTypes = static::getAllActive();

        return $allTypes->firstWhere('type_key', $typeKey);
    }

    /**
     * Register a new relationship type.
     *
     * @param  array<string, mixed>  $attributes  column values ($fillable)
     * @return static
     */
    public static function register(array $attributes): self
    {
        return static::query()->create($attributes);
    }

    /**
     * Unregister a relationship type (only if not system type).
     *
     * @throws \Exception
     */
    public function unregister(): ?bool
    {
        if ($this->is_system) {
            throw new \Exception("Cannot unregister system relationship type: {$this->type_key}");
        }

        return $this->delete();
    }
}
