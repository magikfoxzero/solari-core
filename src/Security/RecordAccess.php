<?php

namespace NewSolari\Core\Security;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Contracts\ConstrainsRecordAccess;
use NewSolari\Core\Contracts\IdentityUserContract;

/**
 * Whether a user may read or change one record, for code that holds the record but not its
 * plugin.
 *
 * These are the rules of MiniAppBase::checkDataAccess($record, $user, $action) (MetaAppBase's
 * are the same): a system user may do anything; anyone else only with records of their own
 * partition, and there
 *  - read: as a partition admin, the owner (created_by), when the record is public (is_public),
 *    or through a live share (a record_shares row for them, under the record's morph class, that
 *    is neither deleted nor expired; read and write shares both grant read);
 *  - update: as a partition admin, the owner, or through a live write share (public grants
 *    nothing).
 *
 * A deleted record (deleted set) is no one's, system users included. Plugins never meet one
 * (their lookups go through the notDeleted scope; ReadableRecord and relationship targets filter
 * `deleted` by hand) and a delete soft-deletes its shares (Shareable), but a caller that loads
 * without the scope, or a row deleted without the model's deleting event (a raw update, which
 * keeps its shares), was granted it here through a live share; a deleted row passed canRead /
 * canUpdate to its owner, an admin, a system user or a share recipient alike (2026-11-29).
 *
 * A model whose rows have a narrower rule implements ConstrainsRecordAccess; that rule applies
 * here on top of the generic one (BlockNote: an old version is its owner's and admins' only —
 * the generic rules returned an old public version of a note made private in full through every
 * relationship listing that linked to it).
 *
 * Used where the plugin is not at hand: both ends of a relationship (RelationshipControllerTrait
 * — the relationship listing returned every linked record in full, private ones included; writes
 * needed only read access), foreign keys in requests (ReadableRecord — a bare `exists:` let a
 * caller attach someone else's private record and read it back in the response) and a
 * meta-app's linked entity without a registered plugin (MetaAppBase::canUserAccessLinkedEntity).
 * Plugins whose rules differ wholesale (bottles, private messages) keep their own
 * checkDataAccess and their models are not relationship ends; callers that know their plugin
 * use it.
 */
final class RecordAccess
{
    /**
     * @param  list<string>  $ownerColumns  columns that name the record's owner (files also have uploaded_by)
     */
    public static function canRead(?Model $record, mixed $user, array $ownerColumns = ['created_by']): bool
    {
        return self::can($record, $user, 'read', $ownerColumns);
    }

    /**
     * May the user change the record — edit it, or what hangs off it (its relationships)?
     *
     * @param  list<string>  $ownerColumns
     */
    public static function canUpdate(?Model $record, mixed $user, array $ownerColumns = ['created_by']): bool
    {
        return self::can($record, $user, 'update', $ownerColumns);
    }

    /**
     * The same read rules for a raw table row (a table whose model this app does not load, e.g.
     * the files table in the receipts service). No model, so no ConstrainsRecordAccess rule. A
     * share counts only under the rows' morph class, as for a model (shareType()).
     *
     * @param  array<string, mixed>|object  $row
     * @param  list<string>  $shareableTypes  the morph aliases of this table's model, its morph class first (['file', 'files'])
     * @param  list<string>  $ownerColumns
     */
    public static function canReadRow(array|object $row, array $shareableTypes, mixed $user, array $ownerColumns = ['created_by'], string $keyColumn = 'record_id'): bool
    {
        if (! $user instanceof IdentityUserContract) {
            return false;
        }
        // a raw row is a stdClass of column => value (DB::table()->first()) or such an array
        $attributes = [];
        foreach (is_array($row) ? $row : get_object_vars($row) as $column => $value) {
            $attributes[(string) $column] = $value;
        }
        $key = $attributes[$keyColumn] ?? null;
        $recordId = is_string($key) || is_int($key) ? (string) $key : null;

        return self::decide(
            $attributes,
            $user,
            $ownerColumns,
            true,
            fn () => $recordId !== null
                && self::hasLiveShare($recordId, self::shareType($shareableTypes), $user, false),
        );
    }

    /**
     * Every morph-map alias of the record's class (core maps both 'note' and 'notes' to Note):
     * the shareable_type values a share of it may be stored under (Shareable::shareWith revokes
     * the rows under the other aliases). Only the morph class grants access (shareType()).
     *
     * @return list<string>
     */
    public static function morphAliases(Model $record): array
    {
        $aliases = array_keys(array_filter(Relation::morphMap(), fn ($class) => $class === get_class($record)));
        $aliases[] = $record->getMorphClass();

        return array_values(array_unique(array_map('strval', $aliases)));
    }

    /**
     * @param  'read'|'update'  $action
     * @param  list<string>  $ownerColumns
     */
    private static function can(?Model $record, mixed $user, string $action, array $ownerColumns): bool
    {
        if (! $record || ! $user instanceof IdentityUserContract) {
            return false;
        }

        // the model's own, narrower rule (it can only take access away)
        if ($record instanceof ConstrainsRecordAccess && ! $record->allowsRecordAccess($user, $action)) {
            return false;
        }

        $write = $action !== 'read';
        // the key as record_shares.shareable_id holds it ('' for none: no share matches)
        $key = $record->getKey();
        $recordId = is_string($key) || is_int($key) ? (string) $key : '';

        return self::decide(
            $record->getAttributes(),
            $user,
            $ownerColumns,
            ! $write,
            fn () => method_exists($record, 'userHasShareAccess')
                ? $record->userHasShareAccess($user, $write ? 'update' : 'view')
                : self::hasLiveShare($recordId, [$record->getMorphClass()], $user, $write),
        );
    }

    /**
     * The one record_shares.shareable_type a share of rows of these types counts under: their
     * model's morph class (what getMorphClass() returns, the class's first morph-map alias:
     * 'file', not 'files'), or the first of $types when this app's morph map knows none of them.
     *
     * Only the morph class grants, as in checkDataAccess: Shareable::userHasShareAccess and the
     * plugins' list scopes compare getMorphClass() alone, and shareWith() stores only it. This
     * counted a share under any of the aliases given, so a file shared with someone under 'files'
     * passed ReadableRecord::table (receipts would send it to AI extraction and return what it
     * read) while the files app refused them that file (RecordAccessPropertyTest, 2026-11-29).
     *
     * @param  list<string>  $types
     * @return list<string>  one type, or none
     */
    private static function shareType(array $types): array
    {
        $map = Relation::morphMap();
        foreach ($types as $type) {
            $class = $map[$type] ?? (in_array($type, $map, true) ? $type : null);
            if ($class !== null) {
                return [(string) array_search($class, $map, true)];
            }
        }

        return array_slice($types, 0, 1);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $ownerColumns
     * @param  bool  $publicGrants  is_public grants the action (read only)
     */
    private static function decide(array $attributes, IdentityUserContract $user, array $ownerColumns, bool $publicGrants, \Closure $shared): bool
    {
        // a deleted record is no one's (see the class docblock); '0', 0, false, null are live
        if (! empty($attributes['deleted'])) {
            return false;
        }

        if ($user->isSystemUser()) {
            return true;
        }

        // Same partition (a table without partition_id has no partition restriction)
        if (array_key_exists('partition_id', $attributes)) {
            $partitionId = $attributes['partition_id'];
            if (! is_string($partitionId) || $user->getPartitionId() !== $partitionId) {
                return false;
            }
            if ($user->isPartitionAdmin($partitionId)) {
                return true;
            }
        }

        foreach ($ownerColumns as $column) {
            if (isset($attributes[$column]) && $attributes[$column] === $user->getRecordId()) {
                return true;
            }
        }

        if ($publicGrants && ! empty($attributes['is_public'])) {
            return true;
        }

        return (bool) $shared();
    }

    /**
     * @param  list<string>  $shareableTypes
     * @param  bool  $write  only a write share counts (RecordShare::hasWritePermission)
     */
    private static function hasLiveShare(string $recordId, array $shareableTypes, IdentityUserContract $user, bool $write): bool
    {
        if ($recordId === '' || $shareableTypes === []) {
            return false;
        }

        try {
            return DB::table('record_shares')
                ->where('shareable_id', $recordId)
                ->whereIn('shareable_type', $shareableTypes)
                ->where('shared_with_user_id', $user->getRecordId())
                ->where('deleted', false)
                ->when($write, fn ($q) => $q->where('permission', 'write'))
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->exists();
        } catch (\Illuminate\Database\QueryException) {
            return false; // no record_shares table in this app: nothing is shared
        }
    }
}
