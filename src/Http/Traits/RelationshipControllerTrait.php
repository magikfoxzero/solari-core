<?php

namespace NewSolari\Core\Http\Traits;

use NewSolari\Folders\Models\Folder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Relationship endpoints for any entity type (notes, people, places, events, entities, tasks,
 * files, folders, blocknotes, …). Record-level access, not just the partition:
 *
 *  - listing (and by-type) needs read access to the entity itself;
 *  - each relationship's other end is included only when the caller may read it. Otherwise the
 *    relationship stays in the list with that end null: the relationship row's own type + id,
 *    no attributes of the linked record (see redactUnreadableRelationshipEnds());
 *  - creating, updating, deleting and syncing change the entity: they need update access to it
 *    (owner, partition admin, system user, live write share), and read access to every target
 *    (update: to the other end, which the response returns). create_inverse asks to write onto
 *    the target as well, so it needs update access to the target too (a link is one
 *    bidirectional row and attachEntity() writes no inverse, but who may ask for one is kept as
 *    it was when the type registry went: C-99..C-102 changed no access rule);
 *  - a relationship type is free text, one rule wherever it enters (EntityRelationship::TYPE_RULE);
 *  - adding to a folder (any morph alias of Folder) needs write access to that folder.
 *
 * "Access" is RecordAccess: the rules of MiniAppBase::checkDataAccess, plus the model's own rule
 * where it has one (ConstrainsRecordAccess). One plugin used here overrides checkDataAccess —
 * BlockNotePlugin: an old version is its owner's and admins' only — and that rule lives on the
 * BlockNote model, so it holds for both ends of every relationship, whichever controller lists
 * it. A controller whose plugin has rules of its own that are not on the model overrides
 * canReadRelationshipRecord() / canUpdateRelationshipRecord().
 *
 * Before 2026-11-29 only the partition was checked: a read-only user who got 403 on a private
 * note read it, and every note it linked to, through GET /api/notes/{id}/relationships; and a
 * member could link her own note to someone else's private note and read that through her own
 * note's relationships. Until the review of the same day writes needed only read access (a
 * reader of a public note attached to it, deleted and sync-detached the owner's links), the
 * generic read rule returned an old public blocknote version in full, and target_type 'folder'
 * skipped the folder write check that 'folders' got.
 */
trait RelationshipControllerTrait
{
    /**
     * Can the caller read this record? RecordAccess::canRead: the rules of checkDataAccess($record,
     * $user, 'read') — system user, partition admin, owner, public, live share — and the model's
     * own (ConstrainsRecordAccess, e.g. an old blocknote version).
     *
     * @param  mixed  $record
     * @param  IdentityUserContract  $user
     */
    protected function canReadRelationshipRecord($record, $user): bool
    {
        if (! $record instanceof \Illuminate\Database\Eloquent\Model) {
            return false;
        }

        return RecordAccess::canRead($record, $user);
    }

    /**
     * Can the caller change this record (and so its relationships)? RecordAccess::canUpdate: the
     * rules of checkDataAccess($record, $user, 'update') — system user, partition admin, owner,
     * live write share — and the model's own.
     *
     * @param  mixed  $record
     * @param  IdentityUserContract  $user
     */
    protected function canUpdateRelationshipRecord($record, $user): bool
    {
        if (! $record instanceof \Illuminate\Database\Eloquent\Model) {
            return false;
        }

        return RecordAccess::canUpdate($record, $user);
    }

    /**
     * Writing an entity's relationships needs read and update access to it. Returns the error
     * response, or null when the caller may.
     *
     * @param  mixed  $entity
     * @param  IdentityUserContract  $user
     */
    protected function relationshipWriteDenied($entity, $user): ?JsonResponse
    {
        if (! $this->canReadRelationshipRecord($entity, $user)) {
            return $this->relationshipEntityUnreadableResponse();
        }
        if (! $this->canUpdateRelationshipRecord($entity, $user)) {
            return response()->json([
                'value' => false,
                'result' => 'Permission denied: cannot modify this record',
                'code' => 403,
            ], 403);
        }

        return null;
    }

    /**
     * Is this target_type a folder? Any morph alias of the Folder class ('folder', 'folders'),
     * not a string compare: only 'folders' got the folder write check, so 'folder' let anyone add
     * items to a folder they could merely read.
     */
    protected function isFolderTargetType(?string $targetType): bool
    {
        $class = $targetType === null || $targetType === '' ? null : Relation::getMorphedModel($targetType);

        return $class !== null && is_a($class, Folder::class, true);
    }

    /**
     * Null out each relationship end the caller may not read (the entity's own end was checked
     * already). The relationship row keeps its source/target type and id, so the caller sees
     * that a link exists and can remove it from their record, but nothing of a record they may
     * not read — the same "restricted" treatment investigations give a node the viewer cannot
     * access (MetaAppBase::getVisibleNodesForUser), and what the SPA already renders for an end
     * it has no data for ("note #1a2b3c4d").
     *
     * @param  \Illuminate\Support\Collection<int, EntityRelationship>  $relationships
     * @param  \Illuminate\Database\Eloquent\Model  $entity
     * @param  IdentityUserContract  $user
     * @return \Illuminate\Support\Collection<int, EntityRelationship>
     */
    protected function redactUnreadableRelationshipEnds($relationships, $entity, $user): \Illuminate\Support\Collection
    {
        return $relationships->map(function ($rel) use ($entity, $user) {
            foreach (['source', 'target'] as $end) {
                if (! $rel->relationLoaded($end)) {
                    continue;
                }
                $record = $rel->getRelation($end);
                if ($record === null || ($record instanceof \Illuminate\Database\Eloquent\Model && $record->is($entity))) {
                    continue;
                }
                if (! $this->canReadRelationshipRecord($record, $user)) {
                    $rel->setRelation($end, null);
                }
            }

            return $rel;
        });
    }

    protected function relationshipEntityUnreadableResponse(): JsonResponse
    {
        return response()->json([
            'value' => false,
            'result' => 'Permission denied: cannot view this record',
            'code' => 403,
        ], 403);
    }

    /**
     * Relationship targets must be an entity type this app can load (its morph map) and must
     * exist, not deleted, in the source entity's partition, and the caller must be able to read
     * each of them (an unreadable target is "not found", like a missing one). Returns an error
     * response, or null when every id is valid. Without this any target_type string was stored
     * (loading it then threw `Class "x" not found`, so every later listing for the record was a
     * 500) and any target_id was accepted, including another tenant's record and another user's
     * private one. The partition holds for a system user too: an edge joins two records of one
     * partition (the row has one partition_id, the entity's). A system user's targets were looked
     * up in every partition, so a system user linked records of two tenants, and each tenant's
     * listing then showed a row naming the other's record (CORE-REL, 2026-12-02).
     *
     * @param  list<string>  $targetIds  validated ids (the actions' 'string|max:36' rules)
     * @param  \Illuminate\Database\Eloquent\Model  $entity
     * @param  IdentityUserContract  $user
     */
    protected function validateRelationshipTargets(string $targetType, array $targetIds, $entity, $user): ?JsonResponse
    {
        $targetClass = Relation::getMorphedModel($targetType);
        if (! $targetClass || ! class_exists($targetClass)) {
            return response()->json([
                'value' => false,
                'result' => 'Validation failed: unknown target_type',
                'code' => 422,
            ], 422);
        }

        $target = new $targetClass;
        $columns = $target->getConnection()->getSchemaBuilder()->getColumnListing($target->getTable());
        $ids = array_values(array_unique($targetIds));
        $query = $targetClass::withoutGlobalScopes()->whereIn($target->getKeyName(), $ids);
        if (in_array('partition_id', $columns, true)) {
            $query->where('partition_id', $entity->getAttribute('partition_id'));
        }
        if (in_array('deleted', $columns, true)) {
            $query->where('deleted', false);
        }
        $targets = $query->get();
        if ($targets->count() !== count($ids)
            || $targets->contains(fn ($target) => ! $this->canReadRelationshipRecord($target, $user))) {
            return response()->json([
                'value' => false,
                'result' => 'Target not found',
                'code' => 404,
            ], 404);
        }

        return null;
    }

    /**
     * List all relationships for an entity.
     *
     * BIDIRECTIONAL: By default, fetches relationships where the entity is either
     * the source OR the target. Each relationship is returned only once (deduplicated
     * by record_id). The response includes both source and target entities for proper
     * bidirectional display.
     *
     * GET /api/v1/{entity-type}/{id}/relationships
     *
     * @param  string  $id  Entity ID
     */
    public function listRelationships(Request $request, string $id): JsonResponse
    {
        try {
            $entity = $this->findEntity($id);

            if (! $entity) {
                return response()->json([
                    'value' => false,
                    'result' => 'Entity not found',
                    'code' => 404,
                ], 404);
            }

            // Check permissions
            // SECURITY: Get user from attributes only (set by middleware) to prevent POST body injection
            $authenticatedUser = $this->getAuthenticatedUser($request);

            // SECURITY: Validate entity belongs to user's accessible partitions
            // This prevents IDOR attacks where users access entities from other partitions by guessing IDs
            if (! $this->canAccessEntityPartition($entity, $authenticatedUser)) {
                return response()->json([
                    'value' => false,
                    'result' => 'Entity not found',
                    'code' => 404,
                ], 404);
            }

            // Security: Check folder read access when listing relationships FOR a folder
            // Private folders can only have their relationships viewed by owner/admins
            if ($entity instanceof Folder) {
                $canReadFolder = $authenticatedUser->isSystemUser()
                    || $authenticatedUser->isPartitionAdmin($entity->partition_id)
                    || $entity->created_by === $authenticatedUser->getRecordId()
                    || $entity->is_public;

                if (! $canReadFolder) {
                    return response()->json([
                        'value' => false,
                        'result' => 'Permission denied: cannot view this folder',
                        'code' => 403,
                    ], 403);
                }
            }

            // canAccessEntityPartition checks only the partition: the record itself must be one
            // the caller may read (it was not checked, so a private note's relationships — and
            // the linked records in full — were readable by anyone in the partition).
            if (! $this->canReadRelationshipRecord($entity, $authenticatedUser)) {
                return $this->relationshipEntityUnreadableResponse();
            }

            // (A per_page was computed here from the request and relationships.api.max_per_page
            // and used by nothing: the list is not paginated.) ?relationship_type[]=x was a
            // where() on an array: validated, a 422.
            $request->validate(['relationship_type' => 'nullable|string|max:64']);
            $relationshipType = $request->filled('relationship_type') ? $request->string('relationship_type')->toString() : null;
            // BIDIRECTIONAL: Default both to true for truly bidirectional relationships
            $asSource = $request->boolean('as_source', true);
            $asTarget = $request->boolean('as_target', true);

            // Build query - keyed by record_id to deduplicate
            $relationshipsById = [];

            if ($asSource) {
                $query = $entity->relationshipsAsSource();

                if ($relationshipType !== null) {
                    $query->where('relationship_type', $relationshipType);
                }

                // Load both source and target for bidirectional display
                foreach ($query->with(['source', 'target'])->get() as $rel) {
                    $relationshipsById[$rel->record_id] = $rel;
                }
            }

            if ($asTarget) {
                $query = $entity->relationshipsAsTarget();

                if ($relationshipType !== null) {
                    $query->where('relationship_type', $relationshipType);
                }

                // Load both source and target for bidirectional display; only add if not already
                // present (deduplication by record_id)
                foreach ($query->with(['source', 'target'])->get() as $rel) {
                    $relationshipsById[$rel->record_id] ??= $rel;
                }
            }

            $relationships = collect(array_values($relationshipsById));

            // API-MED-010: Filter cross-partition source/target entities from response
            $relationships = $this->filterCrossPartitionRelationships($relationships, $entity, $authenticatedUser);
            // ...and every other end the caller may not read
            $relationships = $this->redactUnreadableRelationshipEnds($relationships, $entity, $authenticatedUser);

            return response()->json([
                'value' => true,
                'result' => [
                    'relationships' => $relationships,
                    'total' => $relationships->count(),
                    'as_source' => $asSource,
                    'as_target' => $asTarget,
                ],
                'code' => 200,
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'value' => false,
                'result' => 'Entity not found',
                'code' => 404,
            ], 404);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) { // \Error too: an unknown morph type is Class-not-found, not an \Exception
            \Log::error('Failed to retrieve relationships', ['entity_id' => $id, 'error' => $e->getMessage()]);

            return response()->json([
                'value' => false,
                'result' => 'Failed to retrieve relationships',
                'code' => 500,
            ], 500);
        }
    }

    /**
     * List relationships grouped by type.
     *
     * BIDIRECTIONAL: By default, fetches relationships where the entity is either
     * the source OR the target. Each relationship is returned only once (deduplicated
     * by record_id).
     *
     * GET /api/v1/{entity-type}/{id}/relationships/by-type
     *
     * @param  string  $id  Entity ID
     */
    public function listRelationshipsByType(Request $request, string $id): JsonResponse
    {
        try {
            $entity = $this->findEntity($id);

            if (! $entity) {
                return response()->json([
                    'value' => false,
                    'result' => 'Entity not found',
                    'code' => 404,
                ], 404);
            }

            // SECURITY: Get user from attributes only (set by middleware) to prevent POST body injection
            $authenticatedUser = $this->getAuthenticatedUser($request);

            // SECURITY: Validate entity belongs to user's accessible partitions
            // This prevents IDOR attacks where users access entities from other partitions by guessing IDs
            if (! $this->canAccessEntityPartition($entity, $authenticatedUser)) {
                return response()->json([
                    'value' => false,
                    'result' => 'Entity not found',
                    'code' => 404,
                ], 404);
            }

            // Security: Check folder read access when listing relationships FOR a folder
            // Private folders can only have their relationships viewed by owner/admins
            if ($entity instanceof Folder) {
                $canReadFolder = $authenticatedUser->isSystemUser()
                    || $authenticatedUser->isPartitionAdmin($entity->partition_id)
                    || $entity->created_by === $authenticatedUser->getRecordId()
                    || $entity->is_public;

                if (! $canReadFolder) {
                    return response()->json([
                        'value' => false,
                        'result' => 'Permission denied: cannot view this folder',
                        'code' => 403,
                    ], 403);
                }
            }

            // The record itself must be readable, not just in the caller's partition
            if (! $this->canReadRelationshipRecord($entity, $authenticatedUser)) {
                return $this->relationshipEntityUnreadableResponse();
            }

            // BIDIRECTIONAL: Default both to true
            $asSource = $request->boolean('as_source', true);
            $asTarget = $request->boolean('as_target', true);

            // Keyed by record_id to deduplicate
            $relationshipsById = [];

            if ($asSource) {
                foreach ($entity->relationshipsAsSource()->with(['target', 'source'])->get() as $rel) {
                    $relationshipsById[$rel->record_id] = $rel;
                }
            }

            if ($asTarget) {
                foreach ($entity->relationshipsAsTarget()->with(['target', 'source'])->get() as $rel) {
                    // Only add if not already present (deduplication)
                    $relationshipsById[$rel->record_id] ??= $rel;
                }
            }

            $relationships = collect(array_values($relationshipsById));

            // API-MED-010: Filter cross-partition source/target entities from response
            $relationships = $this->filterCrossPartitionRelationships($relationships, $entity, $authenticatedUser);
            // ...and every other end the caller may not read
            $relationships = $this->redactUnreadableRelationshipEnds($relationships, $entity, $authenticatedUser);

            $grouped = $relationships->groupBy('relationship_type');

            return response()->json([
                'value' => true,
                'result' => [
                    /** @var array<string, list<EntityRelationship>> by relationship type; an empty list when there are none */ 'relationships_by_type' => $grouped,
                    /** @var int<0, max> */ 'total_types' => $grouped->count(),
                    'total_relationships' => $relationships->count(),
                ],
                'code' => 200,
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'value' => false,
                'result' => 'Entity not found',
                'code' => 404,
            ], 404);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) { // \Error too: an unknown morph type is Class-not-found, not an \Exception
            \Log::error('Failed to retrieve relationships by type', ['entity_id' => $id, 'error' => $e->getMessage()]);

            return response()->json([
                'value' => false,
                'result' => 'Failed to retrieve relationships by type',
                'code' => 500,
            ], 500);
        }
    }

    /**
     * Create a new relationship.
     *
     * POST /api/v1/{entity-type}/{id}/relationships
     *
     * @param  string  $id  Entity ID
     */
    public function createRelationship(Request $request, string $id): JsonResponse
    {
        try {
            $entity = $this->findEntity($id);

            if (! $entity) {
                return response()->json([
                    'value' => false,
                    'result' => 'Entity not found',
                    'code' => 404,
                ], 404);
            }

            // Validate request
            $validator = Validator::make($request->all(), [
                'target_type' => 'required|string|max:64',
                'target_id' => 'required|string|max:36',
                'relationship_type' => EntityRelationship::TYPE_RULE,
                'relationship_subtype' => 'nullable|string|max:64',
                'metadata' => 'nullable|array',
                'priority' => 'nullable|integer|min:0',
                'is_primary' => 'nullable|boolean',
                'create_inverse' => 'nullable|boolean',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'value' => false,
                    'result' => 'Validation failed: '.$validator->errors()->first(),
                    'code' => 422,
                ], 422);
            }

            // read from what the rules validated (strings, an array or null), not the raw input
            $validated = $validator->validated();
            $targetType = ArrayShape::string($validated, 'target_type', DataOrigin::Input);
            $targetId = ArrayShape::string($validated, 'target_id', DataOrigin::Input);
            $relationshipType = ArrayShape::string($validated, 'relationship_type', DataOrigin::Input);
            // a JSON object (a list is no metadata: a 422 naming it)
            $metadata = ArrayShape::objectOrNull($validated, 'metadata', DataOrigin::Input) ?? [];

            // SECURITY: Get user from attributes only (set by middleware) to prevent POST body injection
            $authenticatedUser = $this->getAuthenticatedUser($request);

            // SECURITY: Validate entity belongs to user's accessible partitions
            // This prevents IDOR attacks where users access entities from other partitions by guessing IDs
            if (! $this->canAccessEntityPartition($entity, $authenticatedUser)) {
                return response()->json([
                    'value' => false,
                    'result' => 'Entity not found',
                    'code' => 404,
                ], 404);
            }

            // attaching changes the entity: update access, not just read
            if ($denied = $this->relationshipWriteDenied($entity, $authenticatedUser)) {
                return $denied;
            }

            if ($invalid = $this->validateRelationshipTargets($targetType, [$targetId], $entity, $authenticatedUser)) {
                return $invalid;
            }

            // create_inverse asks to write onto the target too: update access to it as well.
            // attachEntity() writes one bidirectional row and no inverse, but the rule for who may
            // ask stays as it was (removing the type registry, C-99..C-102, changed no access rule).
            if ($request->boolean('create_inverse')) {
                $targetClass = Relation::getMorphedModel($targetType);
                if ($targetClass === null) {
                    // validateRelationshipTargets() above refuses an unknown target_type the same way
                    return response()->json([
                        'value' => false,
                        'result' => 'Validation failed: unknown target_type',
                        'code' => 422,
                    ], 422);
                }
                $target = $targetClass::withoutGlobalScopes()->find($targetId);
                if (! $this->canUpdateRelationshipRecord($target, $authenticatedUser)) {
                    return response()->json([
                        'value' => false,
                        'result' => 'Permission denied: create_inverse needs edit access to the target',
                        'code' => 403,
                    ], 403);
                }
            }

            // Security: Check folder access when the source entity IS a folder
            // This prevents users from adding relationships via /folders/{id}/relationships
            // to folders they don't have write access to
            if ($entity instanceof Folder) {
                $canWriteToSourceFolder = $authenticatedUser->isSystemUser()
                    || $authenticatedUser->isPartitionAdmin($entity->partition_id)
                    || $entity->created_by === $authenticatedUser->getRecordId();

                if (! $canWriteToSourceFolder) {
                    return response()->json([
                        'value' => false,
                        'result' => 'Permission denied: cannot modify this folder',
                        'code' => 403,
                    ], 403);
                }
            }

            // Security: Check folder access when adding items TO a folder (any Folder alias)
            if ($this->isFolderTargetType($targetType)) {
                $folderQuery = Folder::where('record_id', $targetId);
                // System admins bypass partition filtering
                if (!$authenticatedUser->isSystemUser()) {
                    $folderQuery->where('partition_id', $entity->partition_id);
                }
                $folder = $folderQuery->first();

                if (! $folder) {
                    return response()->json([
                        'value' => false,
                        'result' => 'Target folder not found',
                        'code' => 404,
                    ], 404);
                }

                // Check if user can write to this folder (owned by user, or admin)
                $canWriteToFolder = $authenticatedUser->isSystemUser()
                    || $authenticatedUser->isPartitionAdmin($entity->partition_id)
                    || $folder->created_by === $authenticatedUser->getRecordId();

                if (! $canWriteToFolder) {
                    return response()->json([
                        'value' => false,
                        'result' => 'Permission denied: cannot add items to this folder',
                        'code' => 403,
                    ], 403);
                }
            }

            // (A per-model hook, canAttachEntity(), used to be consulted here; its only
            // implementation, the RelationshipPermissions trait, was used by no model and is
            // deleted. The access check is relationshipWriteDenied() above.)
            $createdBy = $authenticatedUser->getRecordId();

            // Create relationship. attachEntity() stores the target's morph class, whichever of
            // its aliases the request names (the SPA sends the plural, 'notes'; D-12)
            $relationship = $entity->attachEntity(
                $targetId,
                $relationshipType,
                $metadata,
                [
                    'target_type' => $targetType,
                    'relationship_subtype' => ArrayShape::stringOrNull($validated, 'relationship_subtype', DataOrigin::Input),
                    // 'nullable|integer': an int, or a digit string from a form body
                    'priority' => $request->filled('priority') ? $request->integer('priority') : 0,
                    'is_primary' => $request->boolean('is_primary', false),
                    'created_by' => $createdBy,
                ]
            );

            return response()->json([
                'value' => true,
                'result' => $relationship->load(['target']),
                'code' => 201,
            ], 201);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'value' => false,
                'result' => 'Entity not found',
                'code' => 404,
            ], 404);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $first = collect($e->errors())->flatten()->first(fn ($message) => is_string($message));

            return response()->json([
                'value' => false,
                'result' => 'Validation failed'.(is_string($first) ? ': '.$first : ''),
                'code' => 422,
            ], 422);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) { // \Error too: an unknown morph type is Class-not-found, not an \Exception
            \Log::error('Failed to create relationship', [
                'entity_id' => $id,
                'target_type' => $request->target_type ?? null,
                'target_id' => $request->target_id ?? null,
                'relationship_type' => $request->relationship_type ?? null,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'value' => false,
                'result' => 'Failed to create relationship',
                'code' => 500,
            ], 500);
        }
    }

    /**
     * Update an existing relationship.
     *
     * PUT/PATCH /api/v1/{entity-type}/{id}/relationships/{relationship_id}
     *
     * @param  string  $id  Entity ID
     * @param  string  $relationshipId  Relationship ID
     */
    public function updateRelationship(Request $request, string $id, string $relationshipId): JsonResponse
    {
        try {
            $entity = $this->findEntity($id);

            if (! $entity) {
                return response()->json([
                    'value' => false,
                    'result' => 'Entity not found',
                    'code' => 404,
                ], 404);
            }

            // SECURITY: Get user from attributes only (set by middleware) to prevent POST body injection
            $authenticatedUser = $this->getAuthenticatedUser($request);

            // Get relationship with partition isolation - only find relationships in the entity's partition
            $relationshipQuery = EntityRelationship::where('record_id', $relationshipId);
            // System admins bypass partition filtering
            if (!$authenticatedUser->isSystemUser()) {
                $relationshipQuery->where('partition_id', $entity->partition_id);
            }
            $relationship = $relationshipQuery->first();

            if (! $relationship) {
                return response()->json([
                    'value' => false,
                    'result' => 'Relationship not found',
                    'code' => 404,
                ], 404);
            }

            // Verify that the relationship belongs to this entity (either as source or target)
            // We check by entity ID since record_ids are UUIDs and unique across the system
            $entityId = $entity->getKey();
            $isOwner = $relationship->source_id === $entityId || $relationship->target_id === $entityId;

            if (! $isOwner) {
                return response()->json([
                    'value' => false,
                    'result' => 'Relationship does not belong to this entity',
                    'code' => 404,
                ], 404);
            }

            // SECURITY: Validate entity belongs to user's accessible partitions
            // This prevents IDOR attacks where users access entities from other partitions by guessing IDs
            if (! $this->canAccessEntityPartition($entity, $authenticatedUser)) {
                return response()->json([
                    'value' => false,
                    'result' => 'Entity not found',
                    'code' => 404,
                ], 404);
            }

            // Security: Check folder access when the source entity IS a folder
            if ($entity instanceof Folder) {
                $canWriteToSourceFolder = $authenticatedUser->isSystemUser()
                    || $authenticatedUser->isPartitionAdmin($entity->partition_id)
                    || $entity->created_by === $authenticatedUser->getRecordId();

                if (! $canWriteToSourceFolder) {
                    return response()->json([
                        'value' => false,
                        'result' => 'Permission denied: cannot modify this folder',
                        'code' => 403,
                    ], 403);
                }
            }

            // changing one of the entity's relationships changes the entity: update access
            if ($denied = $this->relationshipWriteDenied($entity, $authenticatedUser)) {
                return $denied;
            }

            // The other end must be readable too: the response returns the updated relationship
            // with its target loaded.
            $otherEnd = $relationship->source_id === $entityId ? $relationship->target : $relationship->source;
            if ($otherEnd !== null && ! $this->canReadRelationshipRecord($otherEnd, $authenticatedUser)) {
                return response()->json([
                    'value' => false,
                    'result' => 'Permission denied: cannot view the linked record',
                    'code' => 403,
                ], 403);
            }

            // Validate request
            $validator = Validator::make($request->all(), [
                'metadata' => 'nullable|array',
                'priority' => 'nullable|integer|min:0',
                'is_primary' => 'nullable|boolean',
                'relationship_subtype' => 'nullable|string|max:64',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'value' => false,
                    'result' => 'Validation failed: '.$validator->errors()->first(),
                    'code' => 422,
                ], 422);
            }

            // Update relationship, from what the rules validated
            $validated = $validator->validated();
            $updateData = [];

            if (array_key_exists('metadata', $validated)) {
                // a JSON object or null (a list is no metadata: a 422 naming it)
                $updateData['metadata'] = ArrayShape::objectOrNull($validated, 'metadata', DataOrigin::Input);
            }

            if (array_key_exists('priority', $validated)) {
                // 'nullable|integer': an int, a digit string from a form body, or null - the
                // column's default, 0, as attachEntity() stores it (priority is NOT NULL: a null
                // written here was an integrity-constraint error, a 500)
                $updateData['priority'] = $request->filled('priority') ? $request->integer('priority') : 0;
            }

            if ($request->has('is_primary')) {
                $updateData['is_primary'] = $request->boolean('is_primary');
            }

            if (array_key_exists('relationship_subtype', $validated)) {
                $updateData['relationship_subtype'] = ArrayShape::stringOrNull($validated, 'relationship_subtype', DataOrigin::Input);
            }

            $updateData['updated_by'] = $authenticatedUser->getRecordId();

            $relationship->update($updateData);

            return response()->json([
                'value' => true,
                'result' => $relationship->fresh(['target']),
                'code' => 200,
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'value' => false,
                'result' => 'Entity not found',
                'code' => 404,
            ], 404);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) { // \Error too: an unknown morph type is Class-not-found, not an \Exception
            \Log::error('Failed to update relationship', ['entity_id' => $id, 'relationship_id' => $relationshipId, 'error' => $e->getMessage()]);

            return response()->json([
                'value' => false,
                'result' => 'Failed to update relationship',
                'code' => 500,
            ], 500);
        }
    }

    /**
     * Delete a relationship.
     *
     * DELETE /api/v1/{entity-type}/{id}/relationships/{relationship_id}
     *
     * @param  string  $id  Entity ID
     * @param  string  $relationshipId  Relationship ID
     */
    public function deleteRelationship(Request $request, string $id, string $relationshipId): JsonResponse
    {
        try {
            $entity = $this->findEntity($id);

            if (! $entity) {
                return response()->json([
                    'value' => false,
                    'result' => 'Entity not found',
                    'code' => 404,
                ], 404);
            }

            // SECURITY: Get user from attributes only (set by middleware) to prevent POST body injection
            $authenticatedUser = $this->getAuthenticatedUser($request);

            // Get relationship with partition isolation - only find relationships in the entity's partition
            $relationshipQuery = EntityRelationship::where('record_id', $relationshipId);
            // System admins bypass partition filtering
            if (!$authenticatedUser->isSystemUser()) {
                $relationshipQuery->where('partition_id', $entity->partition_id);
            }
            $relationship = $relationshipQuery->first();

            if (! $relationship) {
                return response()->json([
                    'value' => false,
                    'result' => 'Relationship not found',
                    'code' => 404,
                ], 404);
            }

            // Verify that the relationship belongs to this entity (either as source or target)
            // We check by entity ID since record_ids are UUIDs and unique across the system
            $entityId = $entity->getKey();
            $isOwner = $relationship->source_id === $entityId || $relationship->target_id === $entityId;

            if (! $isOwner) {
                return response()->json([
                    'value' => false,
                    'result' => 'Relationship does not belong to this entity',
                    'code' => 404,
                ], 404);
            }

            // SECURITY: Validate entity belongs to user's accessible partitions
            // This prevents IDOR attacks where users access entities from other partitions by guessing IDs
            if (! $this->canAccessEntityPartition($entity, $authenticatedUser)) {
                return response()->json([
                    'value' => false,
                    'result' => 'Entity not found',
                    'code' => 404,
                ], 404);
            }

            // Security: Check folder access when the source entity IS a folder
            if ($entity instanceof Folder) {
                $canWriteToSourceFolder = $authenticatedUser->isSystemUser()
                    || $authenticatedUser->isPartitionAdmin($entity->partition_id)
                    || $entity->created_by === $authenticatedUser->getRecordId();

                if (! $canWriteToSourceFolder) {
                    return response()->json([
                        'value' => false,
                        'result' => 'Permission denied: cannot modify this folder',
                        'code' => 403,
                    ], 403);
                }
            }

            // removing a link changes the entity: update access (the other end need not be
            // readable — an editor can remove a link they cannot follow)
            if ($denied = $this->relationshipWriteDenied($entity, $authenticatedUser)) {
                return $denied;
            }

            // Archive and delete relationship
            $deletedBy = $authenticatedUser->getRecordId();
            if ($deletedBy === '') {
                return response()->json([
                    'value' => false,
                    'result' => 'Cannot delete: User ID required for audit trail',
                    'code' => 400,
                ], 400);
            }

            $relationship->delete();

            return response()->json([
                'value' => true,
                'result' => 'Relationship deleted successfully',
                'code' => 200,
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'value' => false,
                'result' => 'Entity not found',
                'code' => 404,
            ], 404);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) { // \Error too: an unknown morph type is Class-not-found, not an \Exception
            \Log::error('Failed to delete relationship', ['entity_id' => $id, 'relationship_id' => $relationshipId, 'error' => $e->getMessage()]);

            return response()->json([
                'value' => false,
                'result' => 'Failed to delete relationship',
                'code' => 500,
            ], 500);
        }
    }

    /**
     * Sync relationships for a specific type.
     *
     * POST /api/v1/{entity-type}/{id}/relationships/sync
     *
     * @param  string  $id  Entity ID
     */
    public function syncRelationships(Request $request, string $id): JsonResponse
    {
        try {
            $entity = $this->findEntity($id);

            if (! $entity) {
                return response()->json([
                    'value' => false,
                    'result' => 'Entity not found',
                    'code' => 404,
                ], 404);
            }

            // Validate request with max limit to prevent DoS
            $validator = Validator::make($request->all(), [
                'target_type' => 'required|string|max:64',
                'relationship_type' => EntityRelationship::TYPE_RULE,
                'entities' => 'required|array|max:200',
                'entities.*' => 'string|max:36',
                'metadata' => 'nullable|array',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'value' => false,
                    'result' => 'Validation failed: '.$validator->errors()->first(),
                    'code' => 422,
                ], 422);
            }

            // read from what the rules validated: two strings, a list of strings, an array or null
            $validated = $validator->validated();
            $targetType = ArrayShape::string($validated, 'target_type', DataOrigin::Input);
            $relationshipType = ArrayShape::string($validated, 'relationship_type', DataOrigin::Input);
            // 'entities' => 'array' also passes {"a": "id"}: only a list is a list of ids (a 422)
            $entityIds = ArrayShape::stringList($validated, 'entities', DataOrigin::Input);
            $metadata = ArrayShape::objectOrNull($validated, 'metadata', DataOrigin::Input) ?? [];

            // Get the authenticated user using the proper method chain
            // SECURITY: Get user from attributes only (set by middleware) to prevent POST body injection
            $authenticatedUser = $this->getAuthenticatedUser($request);

            // SECURITY: Validate entity belongs to user's accessible partitions
            // This prevents IDOR attacks where users access entities from other partitions by guessing IDs
            if (! $this->canAccessEntityPartition($entity, $authenticatedUser)) {
                return response()->json([
                    'value' => false,
                    'result' => 'Entity not found',
                    'code' => 404,
                ], 404);
            }

            // sync attaches and detaches: update access to the entity
            if ($denied = $this->relationshipWriteDenied($entity, $authenticatedUser)) {
                return $denied;
            }

            if ($invalid = $this->validateRelationshipTargets($targetType, $entityIds, $entity, $authenticatedUser)) {
                return $invalid;
            }

            // Security: Check folder access when the source entity IS a folder
            if ($entity instanceof Folder) {
                $canWriteToSourceFolder = $authenticatedUser->isSystemUser()
                    || $authenticatedUser->isPartitionAdmin($entity->partition_id)
                    || $entity->created_by === $authenticatedUser->getRecordId();

                if (! $canWriteToSourceFolder) {
                    return response()->json([
                        'value' => false,
                        'result' => 'Permission denied: cannot modify this folder',
                        'code' => 403,
                    ], 403);
                }
            }

            // Security: Check folder access when syncing items TO folders (any Folder alias)
            if ($this->isFolderTargetType($targetType)) {
                foreach ($entityIds as $folderId) {
                    $folderQuery = Folder::where('record_id', $folderId);
                    // System admins bypass partition filtering
                    if (!$authenticatedUser->isSystemUser()) {
                        $folderQuery->where('partition_id', $entity->partition_id);
                    }
                    $folder = $folderQuery->first();

                    if (! $folder) {
                        return response()->json([
                            'value' => false,
                            'result' => 'Target folder not found: '.$folderId,
                            'code' => 404,
                        ], 404);
                    }

                    // Check if user can write to this folder (owned by user, or admin)
                    $canWriteToFolder = $authenticatedUser->isSystemUser()
                        || $authenticatedUser->isPartitionAdmin($entity->partition_id)
                        || $folder->created_by === $authenticatedUser->getRecordId();

                    if (! $canWriteToFolder) {
                        return response()->json([
                            'value' => false,
                            'result' => 'Permission denied: cannot add items to folder '.$folder->name,
                            'code' => 403,
                        ], 403);
                    }
                }
            }

            $createdBy = $authenticatedUser->getRecordId();

            // Sync relationships
            $results = $entity->syncEntities(
                $targetType,
                $entityIds,
                $relationshipType,
                [
                    'metadata' => $metadata,
                    'created_by' => $createdBy,
                ]
            );

            return response()->json([
                'value' => true,
                'result' => [
                    'attached' => $results['attached'],
                    'detached' => $results['detached'],
                    'updated' => $results['updated'],
                    'attached_count' => count($results['attached']),
                    'detached_count' => count($results['detached']),
                    'updated_count' => count($results['updated']),
                ],
                'code' => 200,
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'value' => false,
                'result' => 'Entity not found',
                'code' => 404,
            ], 404);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) { // \Error too: an unknown morph type is Class-not-found, not an \Exception
            \Log::error('Failed to sync relationships', ['entity_id' => $id, 'error' => $e->getMessage()]);

            return response()->json([
                'value' => false,
                'result' => 'Failed to sync relationships',
                'code' => 500,
            ], 500);
        }
    }

    /**
     * Check if user can access the entity's partition.
     *
     * SECURITY: This prevents IDOR attacks where users access entities from other partitions by guessing IDs.
     * System admins can access all partitions.
     * Partition admins can access their administered partitions.
     * Regular users can only access entities in their assigned partitions.
     *
     * (BaseController had a variant taking the Request, which this overrode and nothing called:
     * removed, so both parameters are typed.)
     *
     * @return bool True if user can access the entity's partition
     */
    protected function canAccessEntityPartition(?\Illuminate\Database\Eloquent\Model $entity, ?IdentityUserContract $user): bool
    {
        if ($user === null || $entity === null) {
            return false;
        }

        // System admins can access all partitions
        if ($user->isSystemUser()) {
            return true;
        }

        // An entity without a partition (no partition_id, or null) has no partition restriction
        $partitionId = $entity->getAttribute('partition_id');
        if ($partitionId === null) {
            return true;
        }
        // partition_id columns are strings: anything else is no partition anyone is in
        if (! is_string($partitionId)) {
            return false;
        }

        // Partition admins can access their administered partition
        if ($user->isPartitionAdmin($partitionId)) {
            return true;
        }

        // Regular users can only access entities in their home partition
        return $user->getPartitionId() === $partitionId;
    }

    /**
     * Filter cross-partition source/target entities from relationship responses.
     *
     * API-MED-010: Polymorphic morphTo relations can load entities from other partitions.
     * This sanitizes responses to null out any source/target entities that:
     * 1. Have a different partition_id than the requested entity
     * 2. The user doesn't have access to
     *
     * @param  \Illuminate\Support\Collection<int, EntityRelationship>  $relationships  Collection of relationships
     * @param  \Illuminate\Database\Eloquent\Model  $entity  The requested entity
     * @param  IdentityUserContract  $user  The authenticated user
     * @return \Illuminate\Support\Collection<int, EntityRelationship> Sanitized relationships
     */
    protected function filterCrossPartitionRelationships($relationships, $entity, $user): \Illuminate\Support\Collection
    {
        $entityPartitionId = $entity->partition_id ?? null;

        return $relationships->map(function ($rel) use ($entityPartitionId, $user) {
            // Check source entity partition
            if ($rel->relationLoaded('source') && $rel->source) {
                $sourcePartition = $rel->source->partition_id ?? null;
                if ($sourcePartition !== null && $sourcePartition !== $entityPartitionId) {
                    if (! $this->canAccessEntityPartition($rel->source, $user)) {
                        $rel->setRelation('source', null);
                        \Log::warning('API-MED-010: Cross-partition source filtered', [
                            'relationship_id' => $rel->record_id ?? $rel->original_record_id ?? 'unknown',
                            'source_partition' => $sourcePartition,
                            'entity_partition' => $entityPartitionId,
                        ]);
                    }
                }
            }

            // Check target entity partition
            if ($rel->relationLoaded('target') && $rel->target) {
                $targetPartition = $rel->target->partition_id ?? null;
                if ($targetPartition !== null && $targetPartition !== $entityPartitionId) {
                    if (! $this->canAccessEntityPartition($rel->target, $user)) {
                        $rel->setRelation('target', null);
                        \Log::warning('API-MED-010: Cross-partition target filtered', [
                            'relationship_id' => $rel->record_id ?? $rel->original_record_id ?? 'unknown',
                            'target_partition' => $targetPartition,
                            'entity_partition' => $entityPartitionId,
                        ]);
                    }
                }
            }

            return $rel;
        });
    }

    /**
     * The controller's record by id (null: none), a model that uses HasUnifiedRelationships
     * (relationshipsAsSource(), attachEntity(), syncEntities(), ...). Every using controller
     * declares its own model (NotesController: ?Note).
     */
    abstract protected function findEntity(string $id): ?\Illuminate\Database\Eloquent\Model;
}
