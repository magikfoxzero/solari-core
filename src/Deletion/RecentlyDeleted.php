<?php

namespace NewSolari\Core\Deletion;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Contracts\PartitionAppServiceContract;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Core\Entity\TableColumns;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Module\ModuleRegistry;
use NewSolari\Core\Plugin\MetaAppBase;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Support\IdentityModels;

/**
 * "Recently deleted": the deleted records a user may see and restore, for every MiniAppBase module
 * at once (the owner's answer 6, 2026-12-06; TRASH-6, BACKLOG D-04). One generic pair of core
 * routes serves it (RecentlyDeletedController: list, restore one), and one SPA page.
 *
 * Who sees and restores a deleted record (the owner's rule), and nobody else:
 *  - whoever deleted it (deleted_by: every listed table has the column since 2026-12-08, and every
 *    delete path of their modules writes it - TRASH-7; budgets, entities, invoices, news, people,
 *    places and support tickets had none, so a deleter who neither owned nor administered the
 *    record, e.g. an admin since demoted, did not see their deletion),
 *  - the record's owner (created_by, the owner MiniAppBase::checkDataAccess() reads),
 *  - the admins of its partition,
 *  - system users;
 * and only in the partition the caller works in: a system user's selected partition (the one
 * AuthenticationMiddleware validated, else its home), anyone else's home partition (the owner's
 * decision of 2026-12-07: a non-system user is locked to their home partition; membership rows do
 * not count). One exception: a system record (a tag or folder the platform provides, is_system), and
 * a record whose deletion took one (a folder holding a system folder), is listed for and restored by
 * system users only - not its owner, deleter or the partition's admins - as only a system user may
 * change or delete one (the owner's decision of 2026-12-07, TAGKIND-7; coverage/core.md CORE-67).
 * A record the caller may not restore answers exactly as one that does not exist: it is
 * not listed, and its restore is the same 404 as an unknown id (no existence oracle).
 *
 * Also needed, as for the module's own routes: the module enabled on the instance (module.enabled),
 * its app enabled for the partition (partition.app; an admin-only app for admins), and the
 * permission the module's DELETE route checks (restoring undoes that delete). Without it the type
 * is not listed and its restores are the same 404.
 *
 * Which records: those of the module's data model that are deleted (the boolean column) and still
 * in their table - until the archive moves them out (archive:records, after the table's retention:
 * keptUntil() reads the archive's own setting, ArchiveService::keptDays()) - and that were deleted
 * on their own: a row another record's deletion took (a cascaded child: core's deletion ledger names
 * its taker) comes back with that record, never alone (a task's subtask with its task). Except a
 * record deleted along with the investigation it was made from (TAKES_WHOLE_RECORDS): it is no part
 * of it, and may be someone else's; it comes back with the investigation, or before it on its own.
 *
 * A restore is the record's own restore() (SoftDeletes, DeletionLedger: exactly what the delete
 * took comes back with it, CORE-RESTORE), so a module's restore rules hold: a folder whose name was
 * taken since is refused with 409 (Folder::refuseTakenNameOnRestore()).
 *
 * The modules are listed here, each in (TYPES) or out (LEFT_OUT) with the reason; a test checks
 * that every MiniAppBase and MetaAppBase plugin is one or the other (RecentlyDeletedInventoryTest).
 */
final class RecentlyDeleted
{
    /** The most records one list answers: the latest deletions. */
    public const LIMIT = 200;

    /** The answer to a restore of anything the caller may not restore, or that does not exist. */
    public const NOT_FOUND = 'Record not found';

    /**
     * The tables of records whose deletion can take whole records of other modules with it
     * (MadeFromRecords): those are listed and restored on their own too.
     *
     * @var list<string>
     */
    public const TAKES_WHOLE_RECORDS = ['investigations'];

    /**
     * The modules whose deleted records the view lists. type (the plugin's getEntityType(); a
     * meta-app has none: its records' table) =>
     * [plugin class, what one record is called, title columns (the first non-empty; "a+b" joined),
     * the permission the module's DELETE route checks].
     *
     * @var array<string, array{0: string, 1: string, 2: list<string>, 3: string}>
     */
    public const TYPES = [
        'broadcast_messages' => ['NewSolari\\BroadcastMessages\\BroadcastMessagesPlugin', 'Broadcast message', ['title'], 'broadcast_messages.delete'],
        'budgets' => ['NewSolari\\Budgets\\BudgetsPlugin', 'Budget', ['name'], 'budgets.delete'],
        'entities' => ['NewSolari\\Entities\\EntitiesPlugin', 'Entity', ['name'], 'entities.delete'],
        'events' => ['NewSolari\\Events\\EventsPlugin', 'Event', ['title'], 'events.delete'],
        'files' => ['NewSolari\\Files\\FilesPlugin', 'File', ['original_filename'], 'files.delete'],
        'folders' => ['NewSolari\\Folders\\FoldersPlugin', 'Folder', ['name'], 'folders.delete'],
        'hypotheses' => ['NewSolari\\Hypotheses\\HypothesesPlugin', 'Hypothesis', ['name'], 'hypotheses.delete'],
        'inventory_objects' => ['NewSolari\\InventoryObjects\\InventoryObjectsPlugin', 'Inventory object', ['name'], 'inventory_objects.delete'],
        'investigations' => ['NewSolari\\Investigations\\InvestigationsPlugin', 'Investigation', ['title'], 'investigations.delete'],
        'invoices' => ['NewSolari\\Invoices\\InvoicesPlugin', 'Invoice', ['invoice_number', 'vendor_name'], 'invoices.delete'],
        'login_banners' => ['NewSolari\\LoginBanners\\LoginBannersPlugin', 'Login banner', ['title'], 'login_banners.delete'],
        'motives' => ['NewSolari\\Motives\\MotivesPlugin', 'Motive', ['name'], 'motives.delete'],
        'news' => ['NewSolari\\News\\NewsPlugin', 'News item', ['title'], 'news.delete'],
        'notes' => ['NewSolari\\Notes\\NotesPlugin', 'Note', ['title'], 'notes.delete'],
        'people' => ['NewSolari\\People\\PeoplePlugin', 'Person', ['first_name+last_name'], 'people.delete'],
        'places' => ['NewSolari\\Places\\PlacesPlugin', 'Place', ['name'], 'places.delete'],
        'prompts' => ['NewSolari\\Prompts\\PromptsPlugin', 'Prompt', ['name'], 'prompts.delete'],
        'receipts' => ['NewSolari\\Receipts\\ReceiptsPlugin', 'Receipt', ['title', 'vendor_name'], 'receipts.delete'],
        'reference_materials' => ['NewSolari\\ReferenceMaterials\\ReferenceMaterialsPlugin', 'Reference material', ['title'], 'reference_materials.delete'],
        'support' => ['NewSolari\\Support\\SupportPlugin', 'Support ticket', ['subject'], 'tickets.delete'],
        'tags' => ['NewSolari\\Tags\\TagsPlugin', 'Tag', ['name'], 'tags.delete'],
        'tasks' => ['NewSolari\\Tasks\\TasksPlugin', 'Task', ['title'], 'tasks.delete'],
    ];

    /**
     * The modules whose records the view does not list, and why: each has delete rules
     * of its own that a generic restore does not fit, or a restore nobody has worked out yet.
     *
     * @var array<string, string>
     */
    public const LEFT_OUT = [
        'NewSolari\\BlockNotes\\BlockNotePlugin' => 'blocknotes are never deleted (the owner\'s answer 6, 2026-12-01): a note is removed by an '
            .'appended removal block and its delete refuses (BlockNotePlugin::deleteDataItem(), 405), so there is no deleted '
            .'record to restore; a removal is undone in the note\'s own chain, not here',
        'NewSolari\\Bottles\\MessageInABottlePlugin' => 'a bottle travels between users, and its delete has rules of its own there '
            .'(BottleActionController, BottleAdminOpsController): no restore has been worked out for it',
        'NewSolari\\EventPlanning\\EventPlanningPlugin' => 'a plan\'s delete also deletes its future generated events, each in a deletion of its own '
            .'(EventInstanceGeneratorService): restoring the plan alone would leave it without them; no restore has been worked out for it',
        'NewSolari\\PrivateMessages\\PrivateMessagesPlugin' => 'a message is deleted per participant (PrivateMessagesController::destroy(): '
            .'archived, then the sender\'s view or a recipient\'s copy removed; deletion_policy): its row is soft-deleted only '
            .'when no copy is left, and restoring the row would put the message back in every view its holders removed it from',
        'NewSolari\\YouTubeTranscripts\\YouTubeTranscriptsPlugin' => 'a user\'s deleted channel copy comes back through its own path, '
            .'a re-import (YouTubeChannel::restoreForImport() with a fresh import; the Standalone Videos channel without its old '
            .'videos, the owner\'s answer 39), and its delete ends a running import without settling the channel\'s import_status '
            .'(YouTubeTranscriptsController::destroyChannel()): a generic restore would bring a channel back in a stale import state',
    ];

    /**
     * The listed types this app can serve: those of TYPES whose plugin it loads.
     *
     * @return array<string, DeletedType>
     */
    public static function types(): array
    {
        $types = [];
        foreach (self::typeSpecs() as $key => [$class, $label, $title, $permission]) {
            if (! class_exists($class)) {
                continue; // a module this app does not load
            }
            $plugin = app()->make($class);
            if ($plugin instanceof MiniAppBase) {
                $model = $plugin->getDataModel();
            } elseif ($plugin instanceof MetaAppBase) {
                $model = $plugin->getContainerModel();
            } else {
                continue;
            }
            $id = $plugin->getId();
            $types[$key] = new DeletedType(
                $key,
                $label,
                $plugin,
                $model,
                (new $model)->getTable(),
                $title,
                $permission,
                str_replace(['-mini-app', '-meta-app'], '', $id),
            );
        }

        return $types;
    }

    /**
     * TYPES as data: which of its plugins a given app loads is known only when it runs.
     *
     * @return array<string, array{0: string, 1: string, 2: list<string>, 3: string}>
     */
    private static function typeSpecs(): array
    {
        return self::TYPES;
    }

    /**
     * The partition the caller works in here: a system user's selected partition (validated by
     * AuthenticationMiddleware), else its home; anyone else's home partition, whatever a header
     * names (a non-system user is locked to their home partition, the owner's decision of
     * 2026-12-07). Null: no partition, nothing to see.
     */
    public static function workingPartition(IdentityUserContract $user, Request $request): ?string
    {
        $partition = $user->isSystemUser()
            ? (PartitionContext::validated($request) ?? $user->getPartitionId())
            : $user->getPartitionId();

        return is_string($partition) && $partition !== '' ? $partition : null;
    }

    /** Whether $user sees every deleted record of $partition: a system user, or an admin of it (their home). */
    public static function administers(IdentityUserContract $user, string $partition): bool
    {
        if ($user->isSystemUser()) {
            return true;
        }

        return $user->getPartitionId() === $partition && $user->isPartitionAdmin($partition);
    }

    /**
     * Whether $user may see deleted records of $type in $partition at all: the module enabled, its
     * app enabled for the partition (an admin-only app for admins), and the permission of the
     * module's DELETE route held.
     */
    public static function opensTo(DeletedType $type, IdentityUserContract $user, string $partition): bool
    {
        return self::appOpensTo($type->module, $type->plugin->getId(), $user, $partition)
            && $type->plugin->checkUserPermission($user, $type->permission);
    }

    /**
     * opensTo() without the permission: the module (module.enabled) and its app (partition.app) are
     * open to $user in $partition. By their ids: MadeFromRecords asks it of modules this app may not load.
     */
    public static function appOpensTo(string $module, string $pluginId, IdentityUserContract $user, string $partition): bool
    {
        if (app()->bound(ModuleRegistry::class) && ! app(ModuleRegistry::class)->isEnabled($module)) {
            return false;
        }
        $apps = app(PartitionAppServiceContract::class);

        return $apps->isEnabled($partition, $pluginId)
            && (! $apps->isAdminOnly($partition, $pluginId) || self::administers($user, $partition));
    }

    /**
     * The deleted records of $type that $user may see and restore in $partition: the one rule both
     * routes ask (see the class comment). opensTo() is the caller's to check first.
     *
     * @return Builder<BaseEntity>
     */
    public static function query(DeletedType $type, IdentityUserContract $user, string $partition): Builder
    {
        $table = $type->table;
        $model = $type->model;
        $query = $model::query()->withoutGlobalScopes()
            ->where("{$table}.deleted", true)
            ->where("{$table}.partition_id", $partition);

        // the owner or the deleter. Every listed table has deleted_by (RecentlyDeletedInventoryTest):
        // asked unconditionally, a table without it fails loudly here instead of hiding deletions
        if (! self::administers($user, $partition)) {
            $userId = $user->getRecordId();
            $query->where(function (Builder $mine) use ($table, $userId): void {
                $mine->where("{$table}.created_by", $userId)
                    ->orWhere("{$table}.deleted_by", $userId);
            });
        }

        $ledger = DeletionLedger::available($query->getModel()->getConnection()) ? DeletionLedger::TABLE : null;

        // a system record - a tag or folder the platform provides (is_system) - is a system user's
        // alone to see and restore, as only a system user may change or delete one
        // (TagsPlugin::systemTagRefusal(), FoldersPlugin::systemFolderRefusal()); not its owner's,
        // nor a partition admin's (the owner's decision of 2026-12-07, TAGKIND-7; CORE-67). So is a
        // record whose deletion took a system record of its table (a member's folder holding a system
        // folder, which only a system user may delete): its restore would bring that one back.
        if (! $user->isSystemUser() && TableColumns::has($query->getModel(), 'is_system')) {
            $query->where("{$table}.is_system", false);
            if ($ledger !== null) {
                $query->whereNotExists(function (QueryBuilder $tookSystem) use ($ledger, $table): void {
                    // the record's own entry, every row of its deletion (one batch), a system one among them
                    $tookSystem->selectRaw('1')->from("{$ledger} as own")
                        ->join("{$ledger} as took", 'took.batch_id', '=', 'own.batch_id')
                        ->join("{$table} as sys", 'sys.record_id', '=', 'took.member_id')
                        ->whereColumn('own.member_id', "{$table}.record_id")
                        ->where('own.member_table', $table)
                        ->where('took.member_table', $table)
                        ->where('sys.is_system', true);
                });
            }
        }

        // deleted on its own: no other record's deletion took it (it comes back with that one), but
        // for one that takes whole records
        if ($ledger !== null) {
            $query->whereNotExists(function (QueryBuilder $taken) use ($ledger, $table): void {
                $taken->selectRaw('1')->from($ledger)
                    ->whereColumn("{$ledger}.member_id", "{$table}.record_id")
                    ->where("{$ledger}.member_table", $table)
                    ->whereNotNull("{$ledger}.taken_by_table")
                    ->whereNotIn("{$ledger}.taken_by_table", self::TAKES_WHOLE_RECORDS);
            });
        }

        return $query;
    }

    /**
     * What $user may restore in $partition, the latest deletions first (at most LIMIT).
     *
     * @return array{items: list<array<string, mixed>>, truncated: bool}
     */
    public static function listFor(IdentityUserContract $user, string $partition): array
    {
        $found = [];
        $truncated = false;
        foreach (self::types() as $type) {
            if (! self::opensTo($type, $user, $partition)) {
                continue;
            }
            $rows = self::query($type, $user, $partition)
                ->orderByDesc("{$type->table}.updated_at")
                ->orderBy("{$type->table}.record_id")
                ->limit(self::LIMIT + 1)
                ->get();
            if ($rows->count() > self::LIMIT) {
                $truncated = true;
            }
            foreach ($rows->take(self::LIMIT) as $row) {
                $found[] = [$type, $row];
            }
        }

        usort($found, function (array $a, array $b): int {
            $at = self::deletedAt($a[1]);
            $bt = self::deletedAt($b[1]);

            return [$bt?->getTimestamp() ?? 0, $a[0]->key, self::idOf($a[1])]
                <=> [$at?->getTimestamp() ?? 0, $b[0]->key, self::idOf($b[1])];
        });
        if (count($found) > self::LIMIT) {
            $found = array_slice($found, 0, self::LIMIT);
            $truncated = true;
        }

        $names = self::userNames(array_map(fn (array $item) => self::deleterOf($item[1]), $found));

        return [
            'items' => array_map(fn (array $item) => self::describe($item[0], $item[1], $names), $found),
            'truncated' => $truncated,
        ];
    }

    /**
     * Restore record $id of type $typeKey for $user in $partition: its own restore() (exactly what
     * its delete took comes back with it), under its row's lock, inside the caller's transaction.
     * Null when it is not one $user may restore (or not there): the caller answers NOT_FOUND. False
     * when the record's restore refused without an exception (a 'restoring' listener).
     *
     * @return array<string, mixed>|false|null the restored record, described as the list does
     */
    public static function restore(string $typeKey, string $id, IdentityUserContract $user, string $partition): array|false|null
    {
        $type = self::types()[$typeKey] ?? null;
        if ($type === null || ! self::opensTo($type, $user, $partition)) {
            return null;
        }
        $record = self::query($type, $user, $partition)
            ->where("{$type->table}.record_id", $id)
            ->lockForUpdate()
            ->first();
        if ($record === null) {
            return null;
        }
        if (! $record->restore()) {
            return false;
        }

        Log::info('Deleted record restored', [
            'type' => $type->key,
            'record_id' => $id,
            'partition_id' => $partition,
            'user_id' => $user->getRecordId(),
        ]);

        return ['type' => $type->key, 'type_label' => $type->label, 'id' => $id, 'title' => $type->titleOf($record)];
    }

    /**
     * When a deleted record was deleted, as the archive counts it: its updated_at (the deletion
     * saved the row; archive:records moves it once that is older than the retention).
     */
    public static function deletedAt(BaseEntity $record): ?\Carbon\CarbonInterface
    {
        $at = $record->getAttribute('updated_at');

        return $at instanceof \Carbon\CarbonInterface ? $at : null;
    }

    /**
     * Until when a record deleted at $deletedAt stays restorable: when archive:records may move it
     * out of its table (ArchiveService::keptDays(), the archive's own setting); null when the
     * archive never does.
     */
    public static function keptUntil(DeletedType $type, ?\Carbon\CarbonInterface $deletedAt): ?\Carbon\CarbonInterface
    {
        $days = app(ArchiveService::class)->keptDays($type->table);
        if ($days === null || $deletedAt === null) {
            return null;
        }

        return $deletedAt->toImmutable()->addDays($days);
    }

    /** The record's id (record_id, a string; every listed model keys by it). */
    private static function idOf(BaseEntity $record): string
    {
        $id = $record->getKey();

        return is_string($id) ? $id : (is_int($id) ? (string) $id : '');
    }

    private static function deleterOf(BaseEntity $record): ?string
    {
        $by = $record->getAttribute('deleted_by');

        return is_string($by) && $by !== '' ? $by : null;
    }

    /**
     * @param  array<string, string|null>  $names  user id => display name
     * @return array<string, mixed>
     */
    private static function describe(DeletedType $type, BaseEntity $record, array $names): array
    {
        $deletedAt = self::deletedAt($record);
        $keptUntil = self::keptUntil($type, $deletedAt);
        $deleter = self::deleterOf($record);

        return [
            'type' => $type->key,
            'type_label' => $type->label,
            'id' => self::idOf($record),
            'title' => $type->titleOf($record),
            'deleted_at' => $deletedAt?->toIso8601String(),
            'deleted_by' => $deleter === null ? null : ['id' => $deleter, 'name' => $names[$deleter] ?? null],
            'kept_until' => $keptUntil?->toIso8601String(),
        ];
    }

    /**
     * Display names of these users (null: not found, or deleted).
     *
     * @param  list<string|null>  $ids
     * @return array<string, string|null>
     */
    private static function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn (?string $id) => $id !== null)));
        if ($ids === []) {
            return [];
        }
        $names = array_fill_keys($ids, null);
        $userModel = IdentityModels::user();
        foreach ($userModel::query()->withoutGlobalScopes()->whereIn('record_id', $ids)->where('deleted', false)->get() as $user) {
            if ($user instanceof IdentityUserContract) {
                $names[$user->getRecordId()] = $user->getDisplayName();
            }
        }

        return $names;
    }
}
