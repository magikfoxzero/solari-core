<?php

namespace NewSolari\Core\Plugin;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * A mini-app: one data model (its records), CRUD, access rules, list queries.
 *
 * Generic in the data model, so callers get the plugin's own model type from getDataModel(),
 * getDataQuery() and createDataItem(): a plugin declares it with `@extends MiniAppBase<Note>`.
 * Undeclared, it is BaseEntity, as before (the template's default, so a plugin that does not
 * declare it is not missing a type). Code that takes any mini-app (MiniAppControllerTrait) takes
 * `MiniAppBase<*>`.
 *
 * @template TEntity of BaseEntity = BaseEntity
 */
abstract class MiniAppBase extends PluginBase
{
    // (A `$dataModel` property was here, read and written by nothing: the model is
    // getDataModel()'s.)

    /**
     * Whether this mini-app supports public data (partition-wide access)
     *
     * @var bool
     */
    protected $supportsPublicData = true;

    /**
     * Column names per table (as array keys), for whitelisting query-string filters.
     *
     * @var array<string, array<string, int>>
     */
    private static array $columnCache = [];

    /**
     * MiniAppBase constructor
     */
    public function __construct()
    {
        parent::__construct();
        $this->pluginType = 'mini-app';
    }

    /**
     * Get the data model class
     *
     * @return class-string<TEntity>
     */
    abstract public function getDataModel(): string;

    /**
     * Get data validation rules: attribute => rule string, a rule object, or a list of rules
     * (strings and rule objects).
     *
     * @return array<string, string|object|list<string|object>>
     */
    abstract public function getValidationRules(): array;

    /**
     * Get public/private field name
     */
    protected function getPrivacyField(): string
    {
        return 'is_public';
    }

    /**
     * Check if user can access data item.
     * Includes share-based access for entities that use the Shareable trait.
     */
    public function checkDataAccess(BaseEntity $entity, IdentityUserContract $user, string $action = 'read'): bool
    {
        // System admins can do anything
        if ($user->isSystemUser()) {
            return true;
        }

        // Must be in same partition (a record with no partition is in no one's)
        $entityPartitionId = $entity->partitionIdOrNull();
        if ($entityPartitionId === null || $user->getPartitionId() !== $entityPartitionId) {
            Log::debug('Data access denied: partition mismatch', [
                'plugin' => $this->getId(),
                'user_id' => $user->getRecordId(),
                'entity_id' => $entity->record_id,
                'action' => $action,
                'user_partition' => $user->getPartitionId(),
                'entity_partition' => $entityPartitionId,
            ]);
            return false;
        }

        // Check partition admin status
        if ($user->isPartitionAdmin($entityPartitionId)) {
            return true;
        }

        // Check ownership
        if ($entity->createdByOrNull() === $user->getRecordId()) {
            return true;
        }

        // For read/view actions, check if data is public
        if ($action === 'read' && $this->supportsPublicData && $entity->{$this->getPrivacyField()}) {
            return true;
        }

        // Check share-based access for entities that support sharing
        if (method_exists($entity, 'userHasShareAccess')) {
            $shareAction = ($action === 'read') ? 'view' : $action;
            if ($entity->userHasShareAccess($user, $shareAction)) {
                return true;
            }
        }

        Log::debug('Data access denied', [
            'plugin' => $this->getId(),
            'user_id' => $user->getRecordId(),
            'entity_id' => $entity->record_id,
            'action' => $action,
            'is_public' => $entity->{$this->getPrivacyField()} ?? false,
            'user_partition' => $user->getPartitionId(),
            'entity_partition' => $entityPartitionId,
        ]);

        return false;
    }

    /**
     * Check if user can change privacy settings for an entity.
     * Only owner, partition admin, or system admin can make records public/private.
     */
    public function canUserChangePrivacy(BaseEntity $entity, IdentityUserContract $user): bool
    {
        // System admins can do anything
        if ($user->isSystemUser()) {
            return true;
        }

        // Must be in same partition (a record with no partition is in no one's)
        $entityPartitionId = $entity->partitionIdOrNull();
        if ($entityPartitionId === null || $user->getPartitionId() !== $entityPartitionId) {
            return false;
        }

        // Partition admin
        if ($user->isPartitionAdmin($entityPartitionId)) {
            return true;
        }

        // Owner
        return $entity->createdByOrNull() === $user->getRecordId();
    }

    /**
     * Validate data before creation/update
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     * @throws \Illuminate\Validation\ValidationException
     */
    public function validateData(array $data, string $operation, IdentityUserContract $user, ?BaseEntity $existingEntity = null): array
    {
        $rules = $this->getValidationRules();

        // Add source tracking fields for meta-app created entities (e.g., from Investigations)
        // These fields are defined in HasSourcePlugin trait and should be validated for all mini-apps
        $rules['source_plugin'] = 'nullable|string|max:64';
        $rules['source_record_id'] = 'nullable|string|max:36';

        // Set default values before validation
        $dataWithDefaults = $data;

        // A partition the data names. It was taken as "the session partition, from the
        // X-Partition-ID header": it is whatever the caller put in $data - the client's body
        // (storeWithPlugin() passed $request->all()), a FormRequest's validated partition_id, a
        // plugin's home partition. Now only storedPartition() decides (the request's validated
        // partition; a named one only where there is none).
        $namedPartition = $data['partition_id'] ?? null;
        $namedPartition = is_string($namedPartition) && $namedPartition !== '' ? $namedPartition : null;

        // Protect system fields from user input (deleted_by: only a deletion sets it -
        // BaseEntity::deleteWithValidation(), which now writes it whatever $fillable lists; no
        // plugin's rules name it, and validated() keeps only rule fields, so this is the backstop)
        $protectedFields = ['record_id', 'created_by', 'partition_id', 'updated_by', 'deleted_by'];
        foreach ($protectedFields as $field) {
            if (isset($dataWithDefaults[$field])) {
                unset($dataWithDefaults[$field]);
            }
        }

        // Prevent non-owner/non-admin users from changing privacy settings
        $privacyField = $this->getPrivacyField();
        if ($operation === 'update' && $existingEntity && array_key_exists($privacyField, $dataWithDefaults)) {
            $newPrivacyValue = (bool) $dataWithDefaults[$privacyField];
            $currentPrivacyValue = (bool) $existingEntity->{$privacyField};

            // Only check permission if privacy value is actually changing
            if ($newPrivacyValue !== $currentPrivacyValue && ! $this->canUserChangePrivacy($existingEntity, $user)) {
                throw new AccessDeniedHttpException('Permission denied: only the owner or an administrator can change privacy settings');
            }
        }

        // For update operations, preserve existing values for fields not provided
        if ($operation === 'update' && $existingEntity) {
            foreach ($rules as $field => $rule) {
                // If field is not in the update data, preserve existing value
                if (! array_key_exists($field, $data)) {
                    $dataWithDefaults[$field] = $existingEntity->$field ?? null;
                }
            }
        }

        // The partition a new record goes in: the server's (storedPartition()). An update keeps the
        // record's own (partition_id is immutable, removed below).
        if ($operation === 'create') {
            $dataWithDefaults['partition_id'] = $this->storedPartition($user, $namedPartition);
        }

        // Set created_by/updated_by if not provided
        if ($operation === 'create' && empty($dataWithDefaults['created_by'])) {
            $dataWithDefaults['created_by'] = $user->getRecordId();
        }

        $dataWithDefaults['updated_by'] = $user->getRecordId();

        // Set privacy field default
        if ($this->supportsPublicData && ! isset($dataWithDefaults[$this->getPrivacyField()])) {
            $dataWithDefaults[$this->getPrivacyField()] = false; // Default to private
        }

        // For update operations, make most fields optional and prevent changing immutable fields
        if ($operation === 'update') {
            // These fields cannot be changed after creation - remove from data and rules
            $immutableFields = ['partition_id', 'record_id', 'created_by', 'created_at'];

            foreach ($immutableFields as $field) {
                unset($dataWithDefaults[$field]);
                unset($rules[$field]);
            }

            // Make remaining required fields optional on update
            // Only replace standalone 'required', not 'required_with', 'required_if', etc.
            foreach ($rules as $field => $rule) {
                // Handle both string rules and array rules
                if (is_array($rule)) {
                    // For array rules, replace standalone 'required' with 'sometimes' if present
                    $rules[$field] = array_map(function ($r) {
                        if ($r === 'required') {
                            return 'sometimes';
                        }
                        if (is_string($r) && preg_match('/^required(\||$)/', $r)) {
                            return preg_replace('/^required(\||$)/', 'sometimes$1', $r) ?? $r; // null: a PCRE error
                        }
                        return $r;
                    }, $rule);
                } elseif (is_string($rule)) {
                    // Only replace standalone 'required' at start of rule string, not 'required_with' etc.
                    $rules[$field] = preg_replace('/^required(\||$)/', 'sometimes$1', $rule) ?? $rule;
                }
            }
        }

        // exists: rules point into the record's partition: the new record's (set above) or, on
        // update, the stored record's. The update path removed partition_id just above, so its
        // exists: rules went unscoped - an update could link another tenant's record (a task's
        // parent_task_id, a file's folder_id).
        $rulesPartition = $operation === 'update'
            ? $existingEntity?->partitionIdOrNull()
            : ($dataWithDefaults['partition_id'] ?? null);
        $rulesPartition = is_string($rulesPartition) ? $rulesPartition : null;
        $rules = $this->scopeExistsRulesToPartition($rules, $rulesPartition);

        // a record said to be made from an investigation: one the user may read (any user could name
        // someone else's private one, which is an id like any other here; the owner, 2026-12-23)
        $sourceRule = \NewSolari\Core\Deletion\MadeFromRecords::sourceRule($dataWithDefaults, $user, $rulesPartition, $existingEntity);
        if ($sourceRule !== null) {
            $rules['source_record_id'] = ['nullable', 'string', 'max:36', $sourceRule];
        }

        $validator = Validator::make($dataWithDefaults, $rules);

        if ($validator->fails()) {
            Log::warning('Data validation failed', [
                'plugin' => $this->getId(),
                'errors' => $validator->errors()->toArray(),
                'data' => $dataWithDefaults,
            ]);
            throw new \Illuminate\Validation\ValidationException($validator);
        }

        // Return validated data: keyed by the rules' attribute names (validated() is typed `array`)
        $validatedData = ArrayShape::asObject($validator->validated(), DataOrigin::Input, 'data');

        // Convert empty strings to null for nullable fields (except protected fields like created_by, partition_id)
        $protectedFields = ['record_id', 'created_by', 'partition_id', 'updated_by'];
        foreach ($validatedData as $field => $value) {
            if ($value === '' && $this->isFieldNullable($field) && ! in_array($field, $protectedFields)) {
                $validatedData[$field] = null;
            }
        }

        return $validatedData;
    }

    /**
     * Check if a field is nullable based on validation rules
     */
    protected function isFieldNullable(string $field): bool
    {
        $rules = $this->getValidationRules();
        if (! isset($rules[$field])) {
            return false;
        }

        // a rule is a 'a|b' string or a list of strings and rule objects (implode() of an object
        // without __toString, a closure rule, threw); only a string can say 'nullable'
        $rule = $rules[$field];
        foreach (is_array($rule) ? $rule : [$rule] as $part) {
            if (is_string($part) && str_contains($part, 'nullable')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the permission prefix for this plugin.
     *
     * Transforms plugin IDs like 'tasks-mini-app' to permission prefixes like 'tasks'.
     * This ensures consistent permission naming across all plugins.
     */
    public function getPermissionPrefix(): string
    {
        // Transform: tasks-mini-app -> tasks_mini_app -> tasks
        // Transform: private-messages-mini-app -> private_messages_mini_app -> private_messages
        return str_replace(['-', '_mini_app'], ['_', ''], $this->getId());
    }

    /**
     * Get a fully qualified permission name for an action.
     *
     * @param  string  $action  The action (e.g., 'create', 'read', 'update', 'delete')
     * @return string The full permission name (e.g., 'tasks.create')
     */
    public function getPermissionName(string $action): string
    {
        return $this->getPermissionPrefix().'.'.$action;
    }

    /**
     * Get the entity type name for this plugin.
     *
     * Used for relationship queries and entity identification.
     * Transforms plugin IDs like 'people-mini-app' to 'people'.
     */
    public function getEntityType(): string
    {
        return $this->getPermissionPrefix();
    }

    /**
     * Create a new data item
     *
     * @param  array<string, mixed>  $data  request data (validated here)
     * @return TEntity
     *
     * @throws \Exception
     */
    public function createDataItem(array $data, IdentityUserContract $user): BaseEntity
    {
        try {
            // Validate data
            $validatedData = $this->validateData($data, 'create', $user);

            // Check if user has create permission
            $permissionName = $this->getPermissionName('create');
            if (! $this->checkUserPermission($user, $permissionName)) {
                throw new AccessDeniedHttpException('Permission denied: cannot create data');
            }

            // Create the entity
            $modelClass = $this->getDataModel();
            $entity = $modelClass::createWithValidation($validatedData);

            Log::info('Data item created', [
                'plugin' => $this->getId(),
                'entity_id' => $entity->record_id,
                'user_id' => $user->getRecordId(),
                'partition_id' => $entity->partitionIdOrNull(),
            ]);

            return $entity;
        } catch (\Exception $e) {
            Log::error('Failed to create data item', [
                'plugin' => $this->getId(),
                'error' => $e->getMessage(),
                'user_id' => $user->getRecordId(),
            ]);
            throw $e;
        }
    }

    /**
     * Update a data item
     *
     * @param  array<string, mixed>  $data
     * @throws \Exception
     */
    public function updateDataItem(BaseEntity $entity, array $data, IdentityUserContract $user): bool
    {
        try {
            // Check if user can access this entity
            if (! $this->checkDataAccess($entity, $user, 'update')) {
                throw new AccessDeniedHttpException('Permission denied: cannot access this data');
            }

            // Validate data
            $validatedData = $this->validateData($data, 'update', $user, $entity);

            // Update the entity under its row's lock: the locking read, the check and the write in ONE
            // transaction (a savepoint inside the caller's; a FOR UPDATE under autocommit ends with its
            // statement). A record purged or soft-deleted since the caller read it is refused, nothing
            // written (DECISIONS-8C, owner 2026-12-13; verification/tla/updatedelete). The lock is taken
            // where the write took its own, right before it, so no caller's lock order changes (folders'
            // lockHierarchy locks the partition's folders before it writes one: an earlier row lock
            // would take them the other way round).
            $result = DB::transaction(static function () use ($entity, $validatedData): bool {
                if ($entity->lockIfLive() === null) {
                    throw new \NewSolari\Core\Entity\RecordGoneException('Item not found');
                }

                return $entity->updateWithValidation($validatedData);
            });

            Log::info('Data item updated', [
                'plugin' => $this->getId(),
                'entity_id' => $entity->record_id,
                'user_id' => $user->getRecordId(),
            ]);

            return $result;
        } catch (\NewSolari\Core\Entity\RecordGoneException $e) {
            // deleted since the caller read it: the race's normal outcome (another request's delete came
            // first), answered 404, so no error (owner, 2026-12-13, item 3)
            Log::info('Data item update refused: the item is gone', [
                'plugin' => $this->getId(),
                'entity_id' => $entity->record_id,
                'user_id' => $user->getRecordId(),
            ]);
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to update data item', [
                'plugin' => $this->getId(),
                'entity_id' => $entity->record_id,
                'error' => $e->getMessage(),
                'user_id' => $user->getRecordId(),
            ]);
            throw $e;
        }
    }

    /**
     * Delete a data item
     *
     * @throws \Exception
     */
    public function deleteDataItem(BaseEntity $entity, IdentityUserContract $user): bool
    {
        try {
            // Check if user can access this entity
            if (! $this->checkDataAccess($entity, $user, 'delete')) {
                throw new AccessDeniedHttpException('Permission denied: cannot delete this data');
            }

            // deleteWithValidation uses soft delete
            $entity->deleteWithValidation($user->getRecordId());

            Log::info('Data item deleted', [
                'plugin' => $this->getId(),
                'entity_id' => $entity->record_id,
                'user_id' => $user->getRecordId(),
            ]);

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to delete data item', [
                'plugin' => $this->getId(),
                'entity_id' => $entity->record_id,
                'error' => $e->getMessage(),
                'user_id' => $user->getRecordId(),
            ]);
            throw $e;
        }
    }

    /**
     * Turn `exists:<table>,<column>` rules into exists-in-this-partition rules for tenant tables.
     *
     * A bare `exists:tasks,record_id` accepts a record from ANY tenant, so e.g. a task could
     * name another partition's task as its parent_task_id. Tables without a partition_id
     * column are left alone, and so are identity_* tables (users belong to several
     * partitions through a pivot, not just their home partition_id).
     *
     * @param  array<string, string|object|list<string|object>>  $rules
     * @return array<string, string|object|list<string|object>>
     */
    protected function scopeExistsRulesToPartition(array $rules, ?string $partitionId): array
    {
        if (! $partitionId) {
            return $rules;
        }
        foreach ($rules as $field => $rule) {
            if (! is_string($rule) && ! is_array($rule)) {
                continue;
            }
            $parts = is_string($rule) ? explode('|', $rule) : $rule;
            $changed = false;
            foreach ($parts as $i => $part) {
                if (! is_string($part) || ! preg_match('/^exists:([a-z0-9_]+),([a-z0-9_]+)$/', $part, $m)) {
                    continue;
                }
                [, $table, $column] = $m;
                if (str_starts_with($table, 'identity_') || ! Schema::hasColumn($table, 'partition_id')) {
                    continue;
                }
                $parts[$i] = \Illuminate\Validation\Rule::exists($table, $column)->where('partition_id', $partitionId);
                $changed = true;
            }
            if ($changed) {
                $rules[$field] = $parts;
            }
        }

        return $rules;
    }

    /**
     * Restrict a list query to what this user may see: system users and partition admins see
     * the whole partition; everyone else sees own + public + shared-with-them records.
     * Plugins that override getDataQuery() must call this too (BlockNotePlugin did not, so
     * every user's list/search returned other users' private blocknotes).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TEntity>  $query
     */
    protected function applyVisibilityScope($query, IdentityUserContract $user, ?string $effectivePartitionId): void
    {
        if ($user->isSystemUser() || $user->isPartitionAdmin($effectivePartitionId)) {
            return;
        }

        $modelInstance = $query->getModel();
        $tableName = $modelInstance->getTable();
        $morphType = $modelInstance->getMorphClass();

        // Regular users can see: own records + public records + shared records
        $query->where(function ($q) use ($user, $tableName, $morphType) {
            // Own records
            $q->where("{$tableName}.created_by", $user->getRecordId());

            // Public records
            if ($this->supportsPublicData) {
                $q->orWhere("{$tableName}.".$this->getPrivacyField(), true);
            }

            // Shared records
            $q->orWhereExists(function ($subQuery) use ($user, $tableName, $morphType) {
                $subQuery->select(DB::raw(1))
                    ->from('record_shares')
                    ->whereColumn('record_shares.shareable_id', "{$tableName}.record_id")
                    ->where('record_shares.shareable_type', $morphType)
                    ->where('record_shares.shared_with_user_id', $user->getRecordId())
                    ->where('record_shares.deleted', false)
                    ->where(function ($expQ) {
                        $expQ->whereNull('record_shares.expires_at')
                            ->orWhere('record_shares.expires_at', '>', now());
                    });
            });
        });
    }

    /**
     * Get data items for user with proper access control
     *
     * @param  array<string, mixed>  $filters  request filters (column => value, 'search', 'folder_id', control keys)
     * @param  string|null  $partitionId  Override partition context (from X-Partition-ID header)
     * @return \Illuminate\Database\Eloquent\Builder<TEntity> the same (invariant) type that
     *         applyVisibilityScope(), applySearchFilter() and applySearchTerm() take, so the query
     *         can be passed on; every plugin declares its TEntity (`@extends MiniAppBase<Note>`)
     */
    public function getDataQuery(IdentityUserContract $user, array $filters = [], ?string $partitionId = null)
    {
        $modelClass = $this->getDataModel();
        $query = $modelClass::query();

        // Get the table name for later use
        $modelInstance = new $modelClass;
        $tableName = $modelInstance->getTable();

        // Extract partition context from filters if provided (set by controller trait: the
        // request's validated partition, a string)
        if (array_key_exists('_partition_context', $filters)) {
            $context = $filters['_partition_context'];
            if (is_string($context) && $context !== '') {
                $partitionId = $context;
            }
            unset($filters['_partition_context']); // Remove from filters so it's not applied as a where clause
        }

        // The partition the user works in: the one the caller names (the controller trait's
        // request context), else the request's validated partition (a system user's selected one;
        // for anyone else their home), else the user's home partition (console, queue)
        $effectivePartitionId = $partitionId ?? \NewSolari\Core\Http\PartitionContext::validated(request()) ?? $user->getPartitionId();

        // Only that partition's records, for everyone. System users were not filtered (and
        // PartitionScope skipped them too), so their lists, searches and exports spanned every
        // partition; cross-partition visibility is explicit administration's alone (identity's
        // `partition.all` routes). No partition at all: nothing.
        if ($effectivePartitionId === null || $effectivePartitionId === '') {
            $query->whereRaw('1 = 0');
        } else {
            $query->where("{$tableName}.partition_id", $effectivePartitionId);
        }

        // Apply access control based on user permissions
        $this->applyVisibilityScope($query, $user, $effectivePartitionId);

        // Handle folder_id filter via relationship query
        if (isset($filters['folder_id']) && ! empty($filters['folder_id'])) {
            $folderId = $filters['folder_id'];
            unset($filters['folder_id']);

            // Security: the folder must exist in the partition and be readable (owner, admin,
            // public, shared), read from the folders table (canReadFolderRow(): this service
            // may not install the folders package)
            if (! is_string($folderId) || ! $this->canReadFolderRow($folderId, $user, $effectivePartitionId)) {
                Log::debug('Folder filter denied: folder not found, wrong partition or access denied', [
                    'folder_id' => $folderId,
                    'user_id' => $user->getRecordId(),
                ]);
                $query->whereRaw('1 = 0');

                return $query;
            }

            // Get the entity type for this plugin (e.g., 'people', 'notes', 'files')
            // Also get singular form from EntityTypeRegistry for backwards compatibility
            $entityTypePlural = $this->getEntityType();
            $modelClass = $this->getDataModel();
            $entityTypeSingular = null;
            if ($modelClass && class_exists($modelClass)) {
                $registry = \NewSolari\Core\Entity\Models\EntityTypeRegistry::findByModelClass($modelClass);
                if ($registry) {
                    $entityTypeSingular = $registry->type_key;
                }
            }

            // Every morph alias of the model ('note' and 'notes') names this plugin's records: a
            // link stores its ends under the morph class (HasUnifiedRelationships::
            // storedEntityType(), D-12, 2026-12-06), which the plugin's own type (the plural) and
            // the empty registry missed - an item linked from its own side ('note' -> folder) was
            // not listed by the folder's filter; the plural rows written before are matched too
            $aliases = array_keys(array_filter(
                \Illuminate\Database\Eloquent\Relations\Relation::morphMap(),
                fn ($class) => $class === $modelClass,
            ));
            $types = array_values(array_unique(array_filter([$entityTypePlural, $entityTypeSingular, ...$aliases])));

            // Find all record IDs that have a relationship with this folder
            // Relationships can be stored in either direction, so check both
            // Support both singular ('folder', 'note') and plural ('folders', 'notes') forms
            $relatedIds = EntityRelationship::where('partition_id', $effectivePartitionId)
                ->where(function (\Illuminate\Database\Eloquent\Builder $q) use ($folderId, $types) {
                    // Folder is the source, entity is the target
                    $q->where(function (\Illuminate\Database\Eloquent\Builder $sub) use ($folderId, $types) {
                        $sub->where('source_id', $folderId)
                            ->whereIn('source_type', ['folder', 'folders'])
                            ->whereIn('target_type', $types);
                    })
                    // Or entity is the source, folder is the target
                    ->orWhere(function (\Illuminate\Database\Eloquent\Builder $sub) use ($folderId, $types) {
                        $sub->where('target_id', $folderId)
                            ->whereIn('target_type', ['folder', 'folders'])
                            ->whereIn('source_type', $types);
                    });
                })
                ->get()
                ->map(function (EntityRelationship $rel) use ($folderId) {
                    // Return the entity ID (not the folder ID): the end that is not the folder
                    // (by id: by type, a folder linked to a folder read as either end)
                    return $rel->source_id === $folderId ? $rel->target_id : $rel->source_id;
                })
                ->unique()
                ->values()
                ->all();

            // Filter to only include items with folder relationship
            $query->whereIn('record_id', $relatedIds);
        }

        // Extract and apply export limit if set (for DoS prevention)
        $exportLimit = null;
        if (array_key_exists('_export_limit', $filters)) {
            // set by the controller trait's export (ApiConstants::EXPORT_MAX_ROWS), an int
            $exportLimit = is_int($filters['_export_limit']) ? $filters['_export_limit'] : null;
            unset($filters['_export_limit']);
        }

        // Handle source_plugin filtering:
        // - If 'source_plugin' is explicitly provided, filter by that value
        // - If 'include_all_sources' is true, don't filter by source (show everything)
        // - If 'exclude_meta_app' is true, filter out meta-app items (show only native)
        // - If 'exclude_meta_app' is false, show all items including meta-app created ones
        // - If neither flag is provided, check the partition app setting
        // Note: Only apply if the table has the source_plugin column
        // The two flags come from the query string ("true"/"false"/"1"/"0"): `(bool) "false"` and a
        // truthiness test made `?exclude_meta_app=false` exclude and `?include_all_sources=false`
        // include. A value that is not a boolean is a 422.
        $hasSourcePluginFilter = isset($filters['source_plugin']);
        $includeAllSources = self::booleanFilter($filters, 'include_all_sources') ?? false;

        // Determine exclude_meta_app value: request > partition setting > default (false)
        $excludeMetaApp = self::booleanFilter($filters, 'exclude_meta_app')
            // Check partition setting for this app (use effective partition, not user's default;
            // no partition: no setting)
            ?? ($effectivePartitionId !== null && $this->getPartitionExcludeMetaAppSetting($effectivePartitionId));
        unset($filters['include_all_sources']); // Remove from filters
        unset($filters['exclude_meta_app']); // Remove from filters - it's a control flag, not a column

        // Apply source_plugin filter only when exclude_meta_app is true
        if (!$hasSourcePluginFilter && !$includeAllSources && $excludeMetaApp && Schema::hasColumn($tableName, 'source_plugin')) {
            // Hide entities created by meta-apps from native mini-app views
            $query->whereNull('source_plugin');
        }

        // Apply additional filters: only real columns of this table, scalar values. Every
        // query-string key reaches this loop, and where() on an unknown column (a typo, a
        // cache-buster, `?foo=1`) or with an array value made the whole list/export a 500.
        // A column the model hides from its JSON ($hidden: a note's encryption_key, a file's
        // storage_path) is not a filter either: `?encryption_key=<guess>` narrowed the list to
        // the records whose hidden value matched, an oracle for every record the caller can
        // list. It is ignored like a column the table does not have (HiddenColumnFilterTest).
        $columns = array_diff_key(
            self::$columnCache[$tableName] ??= array_flip(Schema::getColumnListing($tableName)),
            array_flip($modelInstance->getHidden()),
        );
        $casts = $modelInstance->getCasts();
        foreach ($filters as $field => $value) {
            if (! is_scalar($value)) {
                continue;
            }
            if ($field === 'search') {
                // Handle search across multiple fields
                $this->applySearchFilter($query, (string) $value);
            } elseif (isset($columns[$field])) {
                // A boolean column is compared with a boolean: the query string's `?is_public=true`
                // compared as the text 'true', which MySQL converts to 0 - the list returned the
                // PRIVATE records (SQLite matched nothing). Read as every boolean list filter is
                // (BooleanFilter): a value that is not a boolean has made the query match nothing.
                if (in_array($casts[$field] ?? null, ['bool', 'boolean'], true)) {
                    $value = \NewSolari\Core\Support\BooleanFilter::wanted($query, $value);
                    if ($value === null) {
                        // the scalar named no boolean (non-scalars were skipped above)

                        continue;
                    }
                }
                $query->where("{$tableName}.{$field}", $value);
            }
        }

        // Apply export limit if set (used by export endpoints to prevent DoS)
        if ($exportLimit !== null && $exportLimit > 0) {
            $query->limit($exportLimit);
        }

        return $query;
    }

    /**
     * A boolean control flag of the list filters (the query string's "true"/"false"/"1"/"0", or a
     * bool a caller passed), null when absent or null.
     *
     * @param  array<string, mixed>  $filters
     *
     * @throws \Illuminate\Validation\ValidationException a 422 when it is not a boolean
     */
    private static function booleanFilter(array $filters, string $name): ?bool
    {
        $value = $filters[$name] ?? null;
        if ($value === null || is_bool($value)) {
            return $value;
        }
        $flag = \NewSolari\Core\Support\BooleanFilter::parse($value); // the list filters' one reading
        if ($flag === null) {
            throw \Illuminate\Validation\ValidationException::withMessages([$name => "The {$name} filter must be true or false."]);
        }

        return $flag;
    }

    /**
     * Apply search filter to query
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TEntity>  $query
     */
    protected function applySearchFilter($query, string $searchTerm): void
    {
        // This should be overridden by specific mini-apps
        // to search relevant fields
    }

    /**
     * applySearchFilter() for callers outside the plugin (MiniAppControllerTrait::searchWithPlugin).
     * applySearchFilter() is protected here and most plugins override it as public, so the
     * controller called it directly: an Error ("Call to protected method") for a plugin that
     * keeps the protected one. This is the public way in, whatever the plugin's visibility.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TEntity>  $query
     */
    public function applySearchTerm($query, string $searchTerm): void
    {
        $this->applySearchFilter($query, $searchTerm);
    }

    /**
     * Escape LIKE pattern special characters to prevent pattern injection.
     *
     * The term then matches as written: the backslash is the LIKE escape on MySQL by default and on SQLite
     * in every LIKE where clause (Database\LikeEscapingSQLiteGrammar; a whereRaw LIKE must name it itself).
     *
     * @param string $searchTerm The raw search term from user input
     * @return string The escaped search term safe for LIKE queries
     */
    protected function escapeLikePattern(string $searchTerm): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $searchTerm);
    }

    /**
     * Get count of data items accessible to user
     *
     * @param  array<string, mixed>  $filters
     */
    public function getDataCount(IdentityUserContract $user, array $filters = []): int
    {
        return $this->getDataQuery($user, $filters)->count();
    }

    /**
     * Check if mini-app supports public data
     */
    public function supportsPublicData(): bool
    {
        return $this->supportsPublicData;
    }

    /**
     * Set public data support
     */
    public function setSupportsPublicData(bool $supports): void
    {
        $this->supportsPublicData = $supports;
    }

    /**
     * Get the partition's exclude_meta_app setting for this plugin.
     */
    protected function getPartitionExcludeMetaAppSetting(string $partitionId): bool
    {
        try {
            $service = app(\NewSolari\Core\Contracts\PartitionAppServiceContract::class);

            return $service->shouldExcludeMetaApp($partitionId, $this->getId());
        } catch (\Exception $e) {
            // If service is unavailable or error occurs, default to false (show all data)
            Log::debug('Failed to get exclude_meta_app setting, defaulting to false', [
                'plugin' => $this->getId(),
                'partition_id' => $partitionId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
