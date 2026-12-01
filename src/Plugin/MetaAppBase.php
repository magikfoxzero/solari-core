<?php

namespace NewSolari\Core\Plugin;

use NewSolari\Core\Contracts\ConstrainsRecordAccess;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Entity\Models\EntityTypeRegistry;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Illuminate\Support\Facades\Validator;

/**
 * Base class for meta-apps.
 *
 * Meta-apps aggregate, visualize, and contextualize data from multiple mini-apps.
 * Unlike mini-apps which manage their own data (CRUD for Tasks, Notes, People, etc.),
 * meta-apps create a higher-level abstraction layer that links to existing entities.
 *
 * Key features:
 * - Container model (Investigation, Project) that holds references to other entities
 * - Canvas/visualization state storage (positions, layouts, zoom levels)
 * - Links TO existing entities rather than creating new ones
 * - Timeline generation from linked entities with date fields
 * - Relationship graphs for visualization
 * - Share-based access control via Shareable trait
 */
abstract class MetaAppBase extends PluginBase
{
    /**
     * The actions checkDataAccess() asks the team hook (isUserInMetaAppTeam) about: a team reads
     * and updates, never deletes (2026-12-01; tla/authz MCWhatIfMetaTeam keeps every property with
     * the largest team, MCDefectMetaTeamDelete is the hook asked for delete too).
     */
    public const TEAM_ACTIONS = ['read', 'update'];

    /**
     * Mini-app dependencies for this meta-app
     *
     * @var list<string>
     */
    protected $miniAppDependencies = [];

    // (An `$integrationLogic` property was here, read and written by nothing.)

    /**
     * Whether this meta-app supports public data (partition-wide access)
     *
     * @var bool
     */
    protected $supportsPublicData = true;

    /**
     * MetaAppBase constructor
     */
    public function __construct()
    {
        parent::__construct();
        $this->pluginType = 'meta-app';
    }

    /**
     * Get mini-app dependencies
     *
     * @return list<string>
     */
    public function getMiniAppDependencies(): array
    {
        return $this->miniAppDependencies;
    }

    /**
     * Check if all dependencies are available
     *
     * @param  array<string, PluginInterface>  $availablePlugins
     */
    public function checkDependencies(array $availablePlugins): bool
    {
        foreach ($this->miniAppDependencies as $dependency) {
            if (! isset($availablePlugins[$dependency])) {
                Log::warning('Missing dependency for meta-app', [
                    'meta_app' => $this->getId(),
                    'missing_dependency' => $dependency,
                ]);

                return false;
            }

            $plugin = $availablePlugins[$dependency];
            if (! $plugin->isEnabled()) {
                Log::warning('Dependency disabled for meta-app', [
                    'meta_app' => $this->getId(),
                    'disabled_dependency' => $dependency,
                ]);

                return false;
            }
        }

        return true;
    }

    /**
     * Get integration routes
     *
     * @return array<string>
     */
    abstract public function getIntegrationRoutes(): array;

    /**
     * Initialize integration logic
     *
     * @return void
     */
    abstract protected function initializeIntegrationLogic();

    /**
     * Get the container model class (e.g., Investigation, Project).
     * This is the main model that holds references to linked entities.
     *
     * @return class-string<BaseEntity>
     */
    abstract public function getContainerModel(): string;

    /**
     * Get container data validation rules.
     *
     * @return array<string, string|object|list<string|object>>
     */
    abstract public function getValidationRules(): array;

    /**
     * Get the list of entity types that can be linked to this meta-app's containers.
     *
     * @return list<string> Array of entity type keys (e.g., ['person', 'place', 'event'])
     */
    abstract public function getLinkableEntityTypes(): array;

    /**
     * Get timeline date fields for each linkable entity type.
     *
     * @return array<string, list<string>> Associative array of entity_type => [date_field1, date_field2, ...]
     */
    abstract public function getTimelineDateFields(): array;

    /**
     * Get visual configuration for each linkable entity type.
     *
     * @return array<string, array<string, string>> Associative array of entity_type => ['icon' => '...', 'color' => '...']
     */
    abstract public function getEntityVisualConfig(): array;

    /**
     * Get public/private field name.
     */
    protected function getPrivacyField(): string
    {
        return 'is_public';
    }

    /**
     * Get the permission prefix for this plugin.
     *
     * Transforms plugin IDs like 'investigations-meta-app' to permission prefixes like 'investigations'.
     */
    public function getPermissionPrefix(): string
    {
        // Transform: investigations-meta-app -> investigations_meta_app -> investigations
        return str_replace(['-', '_meta_app'], ['_', ''], $this->getId());
    }

    /**
     * Get a fully qualified permission name for an action.
     *
     * @param  string  $action  The action (e.g., 'create', 'read', 'update', 'delete')
     * @return string The full permission name (e.g., 'investigations.create')
     */
    public function getPermissionName(string $action): string
    {
        return $this->getPermissionPrefix() . '.' . $action;
    }

    /**
     * Get the entity type name for this plugin.
     * Used for relationship queries and entity identification.
     */
    public function getEntityType(): string
    {
        return $this->getPermissionPrefix();
    }

    /**
     * Check if mini-app supports public data.
     */
    public function supportsPublicData(): bool
    {
        return $this->supportsPublicData;
    }

    /**
     * Get data from multiple mini-apps with proper access control
     *
     * @param  array<string, array{filters?: array<string, mixed>, limit?: int, offset?: int}>  $miniAppDataRequests
     * @return array<string, mixed>
     */
    public function getIntegratedData(IdentityUserContract $user, array $miniAppDataRequests): array
    {
        $integratedData = [];
        $pluginManager = app('plugin.manager');

        foreach ($miniAppDataRequests as $miniAppId => $request) {
            // miniAppDependencies lists plugin ids (its values): this was isset() by key, so
            // every request was refused and the result was always empty
            if (! in_array($miniAppId, $this->miniAppDependencies, true)) {
                Log::warning('Invalid mini-app requested', [
                    'meta_app' => $this->getId(),
                    'requested_mini_app' => $miniAppId,
                ]);

                continue;
            }

            try {
                // PluginRegistry::get(); this and the two calls below called getPlugin(), which
                // PluginRegistry has never had: an Error (not caught here) on every call.
                $miniApp = $pluginManager->get($miniAppId);

                if (! $miniApp instanceof MiniAppBase) {
                    Log::warning('Dependency is not a mini-app', [
                        'meta_app' => $this->getId(),
                        'dependency' => $miniAppId,
                        'type' => $miniApp?->getType(),
                    ]);

                    continue;
                }

                // Get data from the mini-app with proper access control
                $query = $miniApp->getDataQuery($user, $request['filters'] ?? []);

                // Apply limit with bounds validation (min 1, max 1000)
                if (isset($request['limit'])) {
                    $limit = max(1, min((int) $request['limit'], 1000));
                    $query->limit($limit);
                }

                // Apply offset with validation (must be non-negative)
                if (isset($request['offset'])) {
                    $offset = max(0, (int) $request['offset']);
                    $query->offset($offset);
                }

                $data = $query->get();
                $integratedData[$miniAppId] = $data;

            } catch (\Exception $e) {
                Log::error('Failed to get data from mini-app', [
                    'meta_app' => $this->getId(),
                    'mini_app' => $miniAppId,
                    'error' => $e->getMessage(),
                ]);
                $integratedData[$miniAppId] = [];
            }
        }

        // Apply integration logic
        $processedData = $this->applyIntegrationLogic($integratedData, $user);

        return $processedData;
    }

    /**
     * Apply integration logic to combined data
     *
     * @param  array<string, mixed>  $integratedData
     * @return array<string, mixed>
     */
    protected function applyIntegrationLogic(array $integratedData, IdentityUserContract $user): array
    {
        // This should be implemented by specific meta-apps
        // to process and combine data from multiple mini-apps
        return $integratedData;
    }

    /**
     * Create a meta-app entity that references mini-app data
     *
     * @param  array<string, mixed>  $data
     */
    public function createMetaEntity(array $data, IdentityUserContract $user): BaseEntity
    {
        try {
            // Validate that all referenced mini-app data is accessible to the user
            $this->validateMetaEntityData($data, $user);

            // Create the meta entity
            $modelClass = $this->getContainerModel();
            $validatedData = $this->validateMetaData($data, $user);
            $entity = $modelClass::createWithValidation($validatedData);

            // Create relationship records
            $this->createRelationshipRecords($entity, $data, $user);

            Log::info('Meta entity created', [
                'meta_app' => $this->getId(),
                'entity_id' => $entity->record_id,
                'user_id' => $user->getRecordId(),
            ]);

            return $entity;
        } catch (\Exception $e) {
            Log::error('Failed to create meta entity', [
                'meta_app' => $this->getId(),
                'error' => $e->getMessage(),
                'user_id' => $user->getRecordId(),
            ]);
            throw $e;
        }
    }

    /**
     * Validate that all referenced mini-app data is accessible
     *
     * @param  array<string, mixed>  $data
     * @throws \Exception
     */
    protected function validateMetaEntityData(array $data, IdentityUserContract $user): void
    {
        $pluginManager = app('plugin.manager');

        foreach ($this->miniAppDependencies as $miniAppId) {
            if (isset($data[$miniAppId])) {
                $miniApp = $pluginManager->get($miniAppId);

                if ($miniApp instanceof MiniAppBase) {
                    $modelClass = $miniApp->getDataModel();

                    $references = $data[$miniAppId];
                    if (! is_array($references)) {
                        throw new \Exception("Referenced {$miniAppId} data must be a list of ids");
                    }
                    foreach ($references as $itemId) {
                        // an id, not a list of them: find([...]) is a collection, which reached
                        // checkDataAccess(BaseEntity) as one, a TypeError
                        if (! is_string($itemId) && ! is_int($itemId)) {
                            throw new \Exception("Referenced {$miniAppId} data must be a list of ids");
                        }
                        $entity = $modelClass::find($itemId);
                        if (! $entity) {
                            throw new \Exception("Referenced {$miniAppId} data not found: {$itemId}");
                        }

                        if (! $miniApp->checkDataAccess($entity, $user, 'read')) {
                            throw new \Exception("Access denied to referenced {$miniAppId} data: {$itemId}");
                        }
                    }
                }
            }
        }
    }

    /**
     * Validate meta data before creation
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function validateMetaData(array $data, IdentityUserContract $user): array
    {
        // Basic validation - should be overridden by specific meta-apps. The partition and the
        // author are the server's, never the data's (a client body named them).
        $namedPartition = $data['partition_id'] ?? null;
        $validatedData = [
            'record_id' => $data['record_id'] ?? \Illuminate\Support\Str::uuid(),
            'partition_id' => $this->storedPartition($user, is_string($namedPartition) && $namedPartition !== '' ? $namedPartition : null),
            'created_by' => $user->getRecordId(),
            'updated_by' => $user->getRecordId(),
            'title' => $data['title'] ?? 'Untitled',
            'description' => $data['description'] ?? '',
        ];

        return $validatedData;
    }

    /**
     * Create relationship records between meta entity and mini-app data
     *
     * @param  array<string, mixed>  $data
     */
    protected function createRelationshipRecords(BaseEntity $metaEntity, array $data, IdentityUserContract $user): void
    {
        // This should be implemented by specific meta-apps
        // to create pivot tables or relationship records
    }

    /**
     * Get meta entity with all related mini-app data
     *
     * @return array{meta: array<string, mixed>, relations: array<string, array<mixed>>}
     */
    public function getMetaEntityWithRelations(BaseEntity $metaEntity, IdentityUserContract $user): array
    {
        // Check if user can access this meta entity
        if (! $this->checkDataAccess($metaEntity, $user, 'read')) {
            throw new \Exception('Access denied to meta entity');
        }

        // Get the meta entity data
        $result = [
            'meta' => $metaEntity->toArray(),
            'relations' => [],
        ];

        // Get related mini-app data
        $pluginManager = app('plugin.manager');

        foreach ($this->miniAppDependencies as $miniAppId) {
            $miniApp = $pluginManager->get($miniAppId);

            if ($miniApp instanceof MiniAppBase) {
                $relationData = $this->getRelatedMiniAppData($metaEntity, $miniApp, $user);
                $result['relations'][$miniAppId] = $relationData;
            }
        }

        return $result;
    }

    /**
     * Get related mini-app data for a meta entity
     *
     * @param  MiniAppBase<*>  $miniApp
     * @return array<mixed>
     */
    protected function getRelatedMiniAppData(BaseEntity $metaEntity, MiniAppBase $miniApp, IdentityUserContract $user): array
    {
        // This should be implemented by specific meta-apps
        // to query the pivot tables and get related data
        return [];
    }

    /**
     * Check if user can access meta entity.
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
            Log::debug('Meta-app data access denied: partition mismatch', [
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

        // A meta-app team (an override of isUserInMetaAppTeam) may read and update, never delete:
        // it was asked for every action, so a team member could delete the owner's record
        // (latent: no meta-app overrides the hook; tla/authz MCDefectMetaTeamDelete, AUTHZ 2026-11-30)
        if (in_array($action, self::TEAM_ACTIONS, true) && $this->isUserInMetaAppTeam($entity, $user)) {
            return true;
        }

        Log::debug('Meta-app data access denied', [
            'plugin' => $this->getId(),
            'user_id' => $user->getRecordId(),
            'entity_id' => $entity->record_id,
            'action' => $action,
            'is_public' => $entity->{$this->getPrivacyField()} ?? false,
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
     * Check if user is part of the meta-app team: asked by checkDataAccess() for TEAM_ACTIONS
     * only (read and update; never delete, and never privacy or sharing, which are the owner's
     * and the admins').
     */
    protected function isUserInMetaAppTeam(BaseEntity $entity, IdentityUserContract $user): bool
    {
        // This can be overridden by specific meta-apps
        // to implement team-based access control
        return false;
    }

    /**
     * Get cache key for meta-app data
     */
    protected function getCacheKey(string $scope, string|int|null $id = null): string
    {
        $key = 'metaapp_'.$this->getId().'_'.$scope;
        if ($id) {
            $key .= '_'.$id;
        }

        return $key;
    }

    /**
     * Cache meta-app data: a value the cache store serializes as it is (data, not objects)
     *
     * @param  array<array-key, mixed>|string|int|float|bool|null  $data
     */
    protected function cacheData(string $scope, string|int|null $id, array|string|int|float|bool|null $data, int $ttl = 3600): void
    {
        $cacheKey = $this->getCacheKey($scope, $id);
        Cache::put($cacheKey, $data, $ttl);
    }

    /**
     * Get cached meta-app data: whatever was cached, so the caller narrows it (a value of the
     * wrong shape is a miss)
     */
    protected function getCachedData(string $scope, string|int|null $id): mixed
    {
        $cacheKey = $this->getCacheKey($scope, $id);

        return Cache::get($cacheKey);
    }

    /**
     * Clear meta-app scoped cache
     */
    public function clearScopedCache(string $scope, string|int|null $id = null): void
    {
        $cacheKey = $this->getCacheKey($scope, $id);
        Cache::forget($cacheKey);
    }

    // =========================================================================
    // Container CRUD Operations
    // =========================================================================

    /**
     * Validate container data before creation/update.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     * @throws \Illuminate\Validation\ValidationException
     */
    public function validateContainerData(array $data, string $operation, IdentityUserContract $user, ?BaseEntity $existingEntity = null): array
    {
        $rules = $this->getValidationRules();
        $dataWithDefaults = $data;

        // A partition the data names (the client's, or the home partition a controller put in:
        // InvestigationsController did): only storedPartition() decides, as in
        // MiniAppBase::validateData()
        $namedPartition = $data['partition_id'] ?? null;
        $namedPartition = is_string($namedPartition) && $namedPartition !== '' ? $namedPartition : null;

        // Protect system fields from user input
        $protectedFields = ['record_id', 'created_by', 'partition_id', 'updated_by'];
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

            if ($newPrivacyValue !== $currentPrivacyValue && ! $this->canUserChangePrivacy($existingEntity, $user)) {
                throw new AccessDeniedHttpException('Permission denied: only the owner or an administrator can change privacy settings');
            }
        }

        // For update operations, preserve existing values for fields not provided
        if ($operation === 'update' && $existingEntity) {
            foreach ($rules as $field => $rule) {
                if (! array_key_exists($field, $data)) {
                    $dataWithDefaults[$field] = $existingEntity->$field ?? null;
                }
            }
        }

        // The partition a new container goes in: the server's. An update keeps its own
        // (immutable, removed below).
        if ($operation === 'create') {
            $dataWithDefaults['partition_id'] = $this->storedPartition($user, $namedPartition);
        }

        // Set created_by/updated_by
        if ($operation === 'create' && empty($dataWithDefaults['created_by'])) {
            $dataWithDefaults['created_by'] = $user->getRecordId();
        }
        $dataWithDefaults['updated_by'] = $user->getRecordId();

        // Set privacy field default
        if ($this->supportsPublicData && ! isset($dataWithDefaults[$this->getPrivacyField()])) {
            $dataWithDefaults[$this->getPrivacyField()] = false;
        }

        // For update operations, make most fields optional
        if ($operation === 'update') {
            $immutableFields = ['partition_id', 'record_id', 'created_by', 'created_at'];
            foreach ($immutableFields as $field) {
                unset($dataWithDefaults[$field]);
                unset($rules[$field]);
            }

            // The standalone 'required' rule only: str_replace() also turned 'required_with:x'
            // into 'sometimes_with:x' (no such rule), and strpos() on a rule given as an array
            // (strings and rule objects) was a TypeError
            foreach ($rules as $field => $rule) {
                if (is_string($rule)) {
                    $rules[$field] = implode('|', array_map(fn (string $r): string => $r === 'required' ? 'sometimes' : $r, explode('|', $rule)));
                } elseif (is_array($rule)) {
                    $rules[$field] = array_map(fn ($r) => $r === 'required' ? 'sometimes' : $r, $rule);
                }
            }
        }

        $validator = Validator::make($dataWithDefaults, $rules);

        if ($validator->fails()) {
            Log::warning('Meta-app container validation failed', [
                'plugin' => $this->getId(),
                'errors' => $validator->errors()->toArray(),
            ]);
            throw new \Illuminate\Validation\ValidationException($validator);
        }

        // keyed by the rules' attribute names (validated() is typed `array`)
        return ArrayShape::asObject($validator->validated(), DataOrigin::Input, 'data');
    }

    /**
     * Create a new container item.
     *
     * @param  array<string, mixed>  $data
     * @throws \Exception
     */
    public function createContainerItem(array $data, IdentityUserContract $user): BaseEntity
    {
        try {
            $validatedData = $this->validateContainerData($data, 'create', $user);

            $permissionName = $this->getPermissionName('create');
            if (! $this->checkUserPermission($user, $permissionName)) {
                throw new AccessDeniedHttpException('Permission denied: cannot create container');
            }

            $modelClass = $this->getContainerModel();
            $entity = $modelClass::createWithValidation($validatedData);

            Log::info('Meta-app container created', [
                'plugin' => $this->getId(),
                'entity_id' => $entity->record_id,
                'user_id' => $user->getRecordId(),
                'partition_id' => $entity->partitionIdOrNull(),
            ]);

            return $entity;
        } catch (\Exception $e) {
            Log::error('Failed to create meta-app container', [
                'plugin' => $this->getId(),
                'error' => $e->getMessage(),
                'user_id' => $user->getRecordId(),
            ]);
            throw $e;
        }
    }

    /**
     * Update a container item.
     *
     * @param  array<string, mixed>  $data
     * @throws \Exception
     */
    public function updateContainerItem(BaseEntity $entity, array $data, IdentityUserContract $user): bool
    {
        try {
            if (! $this->checkDataAccess($entity, $user, 'update')) {
                throw new AccessDeniedHttpException('Permission denied: cannot update this container');
            }

            $validatedData = $this->validateContainerData($data, 'update', $user, $entity);
            $result = $entity->updateWithValidation($validatedData);

            Log::info('Meta-app container updated', [
                'plugin' => $this->getId(),
                'entity_id' => $entity->record_id,
                'user_id' => $user->getRecordId(),
            ]);

            return $result;
        } catch (\Exception $e) {
            Log::error('Failed to update meta-app container', [
                'plugin' => $this->getId(),
                'entity_id' => $entity->record_id,
                'error' => $e->getMessage(),
                'user_id' => $user->getRecordId(),
            ]);
            throw $e;
        }
    }

    /**
     * Delete a container item.
     * Also cascade deletes all mini-app records that were created from this container.
     *
     * @throws \Exception
     */
    public function deleteContainerItem(BaseEntity $entity, IdentityUserContract $user): bool
    {
        try {
            if (! $this->checkDataAccess($entity, $user, 'delete')) {
                throw new AccessDeniedHttpException('Permission denied: cannot delete this container');
            }

            // Cascade delete all mini-app records created from this container
            $deletedCount = $this->deleteSourceLinkedRecords($entity->record_id, $user);

            $entity->deleteWithValidation($user->getRecordId());

            Log::info('Meta-app container deleted', [
                'plugin' => $this->getId(),
                'entity_id' => $entity->record_id,
                'user_id' => $user->getRecordId(),
                'cascade_deleted_count' => $deletedCount,
            ]);

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to delete meta-app container', [
                'plugin' => $this->getId(),
                'entity_id' => $entity->record_id,
                'error' => $e->getMessage(),
                'user_id' => $user->getRecordId(),
            ]);
            throw $e;
        }
    }

    /**
     * Delete all mini-app records that were created from this meta-app container.
     * Uses source_plugin and source_record_id to identify linked records.
     *
     * @param  string  $containerRecordId  The record ID of the container being deleted
     * @param  IdentityUserContract  $user  The user performing the delete
     * @return int Number of records deleted
     */
    protected function deleteSourceLinkedRecords(string $containerRecordId, IdentityUserContract $user): int
    {
        $sourcePlugin = $this->getId();
        $deletedCount = 0;

        Log::info('Starting cascade delete for source-linked records', [
            'source_plugin' => $sourcePlugin,
            'source_record_id' => $containerRecordId,
            'user_id' => $user->getRecordId(),
        ]);

        // List of all mini-app models that support source tracking (use HasSourcePlugin; not
        // Invoice, whose table has no source columns: on MySQL its query here failed, and was
        // logged, on every container delete; not BlockNote, whose blocks are never deleted:
        // removeSourceLinkedBlockNotes() below)
        $sourceTrackingModels = [
            \NewSolari\Notes\Models\Note::class,
            \NewSolari\Tasks\Models\Task::class,
            \NewSolari\Events\Models\Event::class,
            \NewSolari\People\Models\Person::class,
            \NewSolari\Entities\Models\Entity::class,
            \NewSolari\Places\Models\Place::class,
            \NewSolari\Files\Models\File::class,
            \NewSolari\Tags\Models\Tag::class,
            \NewSolari\Hypotheses\Models\Hypothesis::class,
            \NewSolari\Motives\Models\Motive::class,
            \NewSolari\InventoryObjects\Models\InventoryObject::class,
            \NewSolari\Budgets\Models\Budget::class,
            \NewSolari\ReferenceMaterials\Models\ReferenceMaterial::class,
            \NewSolari\Folders\Models\Folder::class,
        ];

        foreach ($sourceTrackingModels as $modelClass) {
            if (! class_exists($modelClass)) {
                continue;
            }

            try {
                // Find all records created from this container
                $records = $modelClass::where('source_plugin', $sourcePlugin)
                    ->where('source_record_id', $containerRecordId)
                    ->get();

                foreach ($records as $record) {
                    $record->deleteWithValidation($user->getRecordId());
                    $deletedCount++;
                }

                if ($records->count() > 0) {
                    Log::info('Cascade deleted source-linked records', [
                        'model' => $modelClass,
                        'source_plugin' => $sourcePlugin,
                        'source_record_id' => $containerRecordId,
                        'count' => $records->count(),
                    ]);
                }
            } catch (\Exception $e) {
                Log::warning('Failed to cascade delete from model', [
                    'model' => $modelClass,
                    'source_plugin' => $sourcePlugin,
                    'source_record_id' => $containerRecordId,
                    'error' => $e->getMessage(),
                ]);
                // Continue with other models even if one fails
            }
        }

        return $deletedCount + $this->removeSourceLinkedBlockNotes($containerRecordId, $user);
    }

    /**
     * The blocknotes made from a deleted container are removed, the way the API removes a note:
     * BlockNotePlugin::removeBlockNote() appends a removal block naming the note's current
     * version, readers hide the note from then on, and the chain stays valid (the removal is a
     * block of it). A block is never deleted (owner's answer 6, 2026-12-01): BlockNote::canDelete()
     * refuses, so the delete this cascade made for every other model failed for blocknotes, was
     * logged ("Failed to cascade delete from model") on every container deletion, and left the
     * container's notes on show.
     *
     * Each with the deleter's record access (removeBlockNote() asks checkDataAccess(.., 'delete'),
     * as the removal route does; no module permission is asked, as for no model here): a note they
     * may not remove (another user's, unless they administer its partition) stays, and is logged.
     * Every version keeps its source link, so the current one is removed; a removed note has none
     * (its last version is no longer current); a genesis block is refused (403) and logged. Only
     * where the blocknotes package is installed (the meta-apps' module services do not load it).
     */
    protected function removeSourceLinkedBlockNotes(string $containerRecordId, IdentityUserContract $user): int
    {
        if (! class_exists(\NewSolari\BlockNotes\BlockNotePlugin::class)) {
            return 0;
        }

        $plugin = new \NewSolari\BlockNotes\BlockNotePlugin;
        $removed = 0;
        $notes = \NewSolari\BlockNotes\Models\BlockNote::query()
            ->where('source_plugin', $this->getId())
            ->where('source_record_id', $containerRecordId)
            ->where('kind', \NewSolari\BlockNotes\Models\BlockNote::KIND_NOTE)
            ->where('is_current', true)
            ->get();

        foreach ($notes as $note) {
            try {
                $plugin->removeBlockNote($note, $user);
                $removed++;
            } catch (\Exception $e) {
                Log::warning('Failed to remove a source-linked blocknote', [
                    'source_plugin' => $this->getId(),
                    'source_record_id' => $containerRecordId,
                    'block_id' => $note->record_id,
                    'user_id' => $user->getRecordId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($removed > 0) {
            Log::info('Cascade removed source-linked blocknotes', [
                'source_plugin' => $this->getId(),
                'source_record_id' => $containerRecordId,
                'count' => $removed,
            ]);
        }

        return $removed;
    }

    /**
     * Get container items for user with proper access control.
     *
     * @param  string|null  $partitionId  Override partition context
     * @param  array<string, mixed>  $filters
     * @return \Illuminate\Database\Eloquent\Builder<covariant BaseEntity>
     */
    public function getContainerQuery(IdentityUserContract $user, array $filters = [], ?string $partitionId = null)
    {
        $modelClass = $this->getContainerModel();
        $query = $modelClass::query();

        // set server-side by the controller (the request's validated partition), a string; a
        // client's is stripped before the filters get here (MiniAppControllerTrait)
        if (array_key_exists('_partition_context', $filters)) {
            $context = $filters['_partition_context'];
            if (is_string($context) && $context !== '') {
                $partitionId = $context;
            }
            unset($filters['_partition_context']);
        }

        // The partition the user works in (the one the caller names, else the request's validated
        // partition - a system user's selected one - else the home partition), and only its
        // containers, for everyone: system users were not filtered (and PartitionScope skipped them
        // too), so their lists, searches and exports spanned every partition, as in
        // MiniAppBase::getDataQuery(). No partition at all: nothing.
        $effectivePartitionId = $partitionId ?? \NewSolari\Core\Http\PartitionContext::validated(request()) ?? $user->getPartitionId();
        $modelInstance = new $modelClass;
        $tableName = $modelInstance->getTable();
        if ($effectivePartitionId === null || $effectivePartitionId === '') {
            $query->whereRaw('1 = 0');
        } else {
            $query->where("{$tableName}.partition_id", $effectivePartitionId);
        }

        if (! $user->isSystemUser() && ! $user->isPartitionAdmin($effectivePartitionId)) {
            $morphType = $modelInstance->getMorphClass();

            $query->where(function ($q) use ($user, $tableName, $morphType) {
                $q->where('created_by', $user->getRecordId());

                if ($this->supportsPublicData) {
                    $q->orWhere($this->getPrivacyField(), true);
                }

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

        // Handle folder_id filter via relationship query
        if (isset($filters['folder_id']) && ! empty($filters['folder_id'])) {
            $folderId = $filters['folder_id'];
            unset($filters['folder_id']);

            // Security: the folder must exist in the partition and be readable (owner, admin,
            // public, shared), read from the folders table (canReadFolderRow(): this service
            // may not install the folders package)
            if (! is_string($folderId) || ! $this->canReadFolderRow($folderId, $user, $effectivePartitionId)) {
                Log::debug('Meta-app folder filter denied: folder not found, wrong partition or access denied', [
                    'folder_id' => $folderId,
                    'user_id' => $user->getRecordId(),
                ]);
                $query->whereRaw('1 = 0');

                return $query;
            }

            // Get the entity type for this meta-app (e.g., 'investigations')
            // Also get singular form from EntityTypeRegistry for backwards compatibility
            $entityTypePlural = $this->getEntityType();
            $containerModel = $this->getContainerModel();
            $entityTypeSingular = null;
            if ($containerModel && class_exists($containerModel)) {
                $registry = EntityTypeRegistry::findByModelClass($containerModel);
                if ($registry) {
                    $entityTypeSingular = $registry->type_key;
                }
            }
            // If no registry match, try singular form (remove trailing 's')
            if (! $entityTypeSingular && str_ends_with($entityTypePlural, 's')) {
                $entityTypeSingular = rtrim($entityTypePlural, 's');
            }

            // Find all record IDs that have a relationship with this folder
            // Relationships can be stored in either direction, so check both
            // Support both singular ('folder', 'investigation') and plural ('folders', 'investigations') forms
            $relatedIds = EntityRelationship::where('partition_id', $effectivePartitionId)
                ->where(function (\Illuminate\Database\Eloquent\Builder $q) use ($folderId, $entityTypePlural, $entityTypeSingular) {
                    $types = array_values(array_filter([$entityTypePlural, $entityTypeSingular]));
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
                ->map(function (EntityRelationship $rel) use ($entityTypePlural, $entityTypeSingular) {
                    // Return the entity ID (not the folder ID)
                    // Check both singular and plural forms
                    $isEntitySource = $rel->source_type === $entityTypePlural
                        || $rel->source_type === $entityTypeSingular;
                    return $isEntitySource ? $rel->source_id : $rel->target_id;
                })
                ->unique()
                ->values()
                ->all();

            // Filter to only include items with folder relationship
            $query->whereIn('record_id', $relatedIds);
        }

        // The remaining filters, as MiniAppBase::getDataQuery() applies them: `search` a string
        // (?search[]=x reached applySearchFilter(string) as an array, a TypeError), others only
        // real columns of the table with scalar values (where() on any query-string key, an
        // unknown column or an array value, was an SQL error: a 500).
        $columns = array_flip(\Illuminate\Support\Facades\Schema::getColumnListing((new $modelClass)->getTable()));
        foreach ($filters as $field => $value) {
            if ($field === 'search') {
                if (! is_string($value)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['search' => 'The search filter must be a string.']);
                }
                $this->applySearchFilter($query, $value);
            } elseif (isset($columns[$field]) && is_scalar($value)) {
                $query->where($field, $value);
            }
        }

        return $query;
    }

    /**
     * Apply search filter to query.
     * Should be overridden by specific meta-apps.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<covariant BaseEntity>  $query
     */
    protected function applySearchFilter($query, string $searchTerm): void
    {
        // Override in specific meta-apps
    }

    // =========================================================================
    // Entity Resolution & Timeline Helpers
    // =========================================================================

    /**
     * Find existing entity_relationships between entities already on a container.
     * Used for auto-link prompting when adding new entities.
     *
     * @param  array<int, array<string, string>>  $existingEntities  the entities already on the container, each ['type' => ..., 'id' => ...]
     * @param  string  $newEntityType  Type of the new entity being added
     * @param  string  $newEntityId  ID of the new entity being added
     * @param  string  $partitionId  Partition ID for filtering
     * @param  IdentityUserContract|null  $user  who asks: the rows are theirs only when they may
     *                                           read the new entity (canUserAccessLinkedEntity), as a
     *                                           relationship listing needs read access to its entity
     *                                           (RelationshipControllerTrait::listRelationships). The
     *                                           rows name the other end by type and id only — the
     *                                           listing's redaction of an unreadable far end, which
     *                                           keeps those. Without a user (internal callers) the
     *                                           rows come unchecked. Unchecked, the endpoint returned
     *                                           the relationships of any id a caller named (2026-11-29).
     * @return Collection<int, EntityRelationship>
     */
    public function findExistingRelationships(
        array $existingEntities,
        string $newEntityType,
        string $newEntityId,
        string $partitionId,
        ?IdentityUserContract $user = null
    ): Collection {
        if (empty($existingEntities)) {
            return (new EntityRelationship)->newCollection();
        }
        if ($user !== null && ! $this->canUserAccessLinkedEntity($newEntityType, $newEntityId, $user)) {
            return (new EntityRelationship)->newCollection();
        }

        $existingIds = array_column($existingEntities, 'id');

        return EntityRelationship::where('partition_id', $partitionId)
            ->where(function ($q) use ($existingIds, $newEntityType, $newEntityId) {
                $q->where(function ($sub) use ($existingIds, $newEntityType, $newEntityId) {
                    $sub->where('source_type', $newEntityType)
                        ->where('source_id', $newEntityId)
                        ->whereIn('target_id', $existingIds);
                })
                ->orWhere(function ($sub) use ($existingIds, $newEntityType, $newEntityId) {
                    $sub->where('target_type', $newEntityType)
                        ->where('target_id', $newEntityId)
                        ->whereIn('source_id', $existingIds);
                });
            })
            ->get();
    }

    /**
     * Resolve an entity by type and ID.
     *
     * @param  string  $entityType  Entity type key (e.g., 'person', 'place')
     * @param  string  $entityId  Entity record ID
     * @return BaseEntity|null The resolved entity or null if not found
     */
    public function resolveEntity(string $entityType, string $entityId): ?BaseEntity
    {
        // registry class if it exists here, else the installed modules' morph map
        $modelClass = EntityTypeRegistry::resolveModelClass($entityType);
        if (! $modelClass) {
            return null;
        }

        // the platform's records are BaseEntities; a model of another kind is no linkable entity
        $entity = $modelClass::find($entityId);

        return $entity instanceof BaseEntity ? $entity : null;
    }

    /**
     * Get the display label for an entity.
     *
     * @param  string  $entityType  Entity type key
     * @param  BaseEntity  $entity  The entity instance
     * @return string The display label
     */
    public function getEntityLabel(string $entityType, BaseEntity $entity): string
    {
        $labelFields = ['title', 'name', 'subject', 'description', 'record_id'];

        // the first of these that is non-empty text (a number reads as its digits)
        foreach ($labelFields as $field) {
            $value = $entity->getAttribute($field);
            if (is_string($value) && $value !== '' && $value !== '0') {
                return $value;
            }
            if ((is_int($value) || is_float($value)) && $value != 0) {
                return (string) $value;
            }
        }

        return 'Unknown';
    }

    /**
     * Extract timeline date from an entity based on configured date fields.
     *
     * @param  string  $entityType  Entity type key
     * @param  BaseEntity  $entity  The entity instance
     * @return array{date: mixed, field: string}|null Array with 'date' and 'field' keys, or null if no date found
     */
    public function extractTimelineDate(string $entityType, BaseEntity $entity): ?array
    {
        $dateFields = $this->getTimelineDateFields();

        if (! isset($dateFields[$entityType])) {
            return null;
        }

        foreach ($dateFields[$entityType] as $field) {
            if (! empty($entity->$field)) {
                return [
                    'date' => $entity->$field,
                    'field' => $field,
                ];
            }
        }

        return null;
    }

    /**
     * Check if a linked entity is accessible to the user.
     * Used for privacy-aware canvas rendering.
     *
     * @param  string  $entityType  Entity type key
     * @param  string  $entityId  Entity record ID
     * @param  IdentityUserContract  $user  The user to check access for
     * @return bool True if user can access, false otherwise
     */
    public function canUserAccessLinkedEntity(string $entityType, string $entityId, IdentityUserContract $user): bool
    {
        $entity = $this->resolveEntity($entityType, $entityId);
        if (! $entity) {
            return false;
        }

        // Get the mini-app for this entity type
        try {
            $pluginManager = app('plugin.manager');
            $registry = EntityTypeRegistry::where('type_key', $entityType)->first();

            // If registry has a plugin_id, use the plugin's access check
            if ($registry && $registry->plugin_id) {
                $plugin = $pluginManager->get($registry->plugin_id);

                if ($plugin instanceof MiniAppBase) {
                    // the model's own rule too, whichever plugin the registry row names
                    return $plugin->checkDataAccess($entity, $user, 'read')
                        && (! $entity instanceof ConstrainsRecordAccess || $entity->allowsRecordAccess($user, 'read'));
                }
            }

            // Fallback when no plugin is registered or loaded in this app (entity types without
            // a plugin_id, a mini-app this service does not boot): the generic rules —
            // system user, same partition and partition admin / owner / public / live share —
            // plus the model's own (ConstrainsRecordAccess: an old blocknote version is its
            // owner's and admins' only; the hand-written copy of the generic rules that was here
            // returned it to everyone when it had been public).
            return RecordAccess::canRead($entity, $user);
        } catch (\Exception $e) {
            Log::error('Error checking linked entity access', [
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Get visible nodes for a user on a container.
     * Filters out nodes for entities the user cannot access.
     * Returns node data as arrays with display_label resolved.
     *
     * A node whose entity type or id is not a string links to nothing it could read: restricted.
     *
     * @template TNode of object
     *
     * @param  Collection<int, TNode>  $nodes  node models (InvestigationNode, EventPlanNode, ...) or plain
     *         objects; a template, as Collection is invariant in its value type
     * @param  IdentityUserContract  $user  The user to check access for
     * @return array<int, array<string, mixed>> node data with access info and display labels
     */
    public function getVisibleNodesForUser(Collection $nodes, IdentityUserContract $user): array
    {
        return $nodes->map(
            /** @return array<string, mixed> */
            function (object $node) use ($user): array {
            // Convert node to array - handle both Eloquent models and stdClass
            if ($node instanceof Model) {
                // attribute names (toArray() is typed `array`)
                $nodeData = ArrayShape::asObject($node->toArray(), DataOrigin::Internal, 'node');
                $entityType = $node->getAttribute('entity_type');
                $entityId = $node->getAttribute('entity_id');
                // display_label from the accessor (resolves entity label)
                $label = $node->getAttribute('display_label') ?? $entityId;
            } else {
                // Handle stdClass (used in tests)
                $nodeData = ArrayShape::asObject(get_object_vars($node), DataOrigin::Internal, 'node');
                $entityType = $nodeData['entity_type'] ?? null;
                $entityId = $nodeData['entity_id'] ?? null;
                $label = $nodeData['display_label'] ?? $entityId ?? 'Unknown';
            }
            $nodeData['display_label'] = $label;

            $canAccess = is_string($entityType) && is_string($entityId)
                && $this->canUserAccessLinkedEntity($entityType, $entityId, $user);

            // Add access control info
            $nodeData['can_access'] = $canAccess;
            $nodeData['display_mode'] = $canAccess ? 'full' : 'restricted';

            // If user can't access, mask sensitive data but keep position for graph layout
            if (! $canAccess) {
                $nodeData = $this->maskRestrictedNode($nodeData, $node);
            }

            return $nodeData;
            }
        )->values()->all();
    }

    /**
     * A node whose record the user may not read keeps what places it on the canvas (ids, type,
     * position, size, style, flags) and nothing written about or resolved from the record:
     * the display label (which IS label_override when one is set), label_override itself, notes
     * and tags, the linked record wherever the node carries it (an appended resolved_entity, as
     * EventPlanNode has) and every relation loaded on the node.
     *
     * label_override used to be left in place while the display_label it had become was masked,
     * so every caller that output the node array showed the restricted record's label
     * (investigations stripped it itself, 2026-11-29; other callers did not).
     *
     * @param  array<string, mixed>  $nodeData
     * @return array<string, mixed>
     */
    private function maskRestrictedNode(array $nodeData, mixed $node): array
    {
        if ($node instanceof Model) {
            foreach (array_keys($node->getRelations()) as $relation) {
                unset($nodeData[$relation], $nodeData[Str::snake($relation)]);
            }
        }
        unset($nodeData['entity']);

        $nodeData['display_label'] = 'Restricted Entity';
        $nodeData['label_override'] = null;
        $nodeData['notes'] = null;
        $nodeData['tags'] = [];
        if (array_key_exists('resolved_entity', $nodeData)) {
            $nodeData['resolved_entity'] = null;
        }

        return $nodeData;
    }
}
