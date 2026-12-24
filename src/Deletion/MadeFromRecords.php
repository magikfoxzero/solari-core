<?php

namespace NewSolari\Core\Deletion;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Plugin\PluginBase;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\Core\Validation\ReadableRecord;

/**
 * The records made from a meta-app's record: a note, a person, a task ... whose source_plugin and
 * source_record_id (HasSourcePlugin) name it - an investigation's, made on its canvas or by its AI.
 *
 * What happens to them when that record is deleted (the owner's decision of 2026-12-23,
 * verification/PLAN.md; coverage/investigations.md INVS-39 to INVS-42): they are KEPT. Only when the
 * deleter asks for it are they deleted too, and then only those the deleter could delete on their own:
 * the type's module, its app and its DELETE route's permission (RecentlyDeleted::opensTo()), and its
 * plugin's checkDataAccess(.., 'delete') on the row, read again under its lock. Until then
 * MetaAppBase deleted every one of them unasked, another user's private note included, each in a
 * transaction of its own, and in a module service only the types whose package it installs.
 *
 * A kept record is left as it is. Its source fields still name the deleted record: nothing follows
 * them (they are list filters), the deleted record's own routes answer 404, and once it is restored
 * they name it again. A deleted one belongs to that record's deletion (DeletionLedger): it comes back
 * with its restore, or before it on its own, from its owner's "Recently deleted"
 * (RecentlyDeleted::TAKES_WHOLE_RECORDS).
 *
 * Which types can be deleted along is the meta-app's to say (MetaAppBase::deletableMadeFromTypes()):
 * those every deployment form of it has the code of, so that the webos app and the module's own
 * service do the same. All the others are kept, and counted from their tables, which every app shares.
 */
final class MadeFromRecords
{
    /**
     * Every table with the source columns, and the morph aliases of its model, the morph class first
     * (RecordAccess::canReadRow()'s: this app may not load the model). A test checks both.
     *
     * @var array<string, list<string>>
     */
    public const TABLES = [
        'blocknotes' => ['blocknote', 'blocknotes'],
        'budgets' => ['budget', 'budgets'],
        'entities' => ['entity', 'entities'],
        'events' => ['event', 'events'],
        'files' => ['file', 'files'],
        'folders' => ['folder', 'folders'],
        'hypotheses' => ['hypothesis', 'hypotheses'],
        'inventory_objects' => ['inventory_object', 'inventory_objects'],
        'motives' => ['motive', 'motives'],
        'notes' => ['note', 'notes'],
        'people' => ['person', 'people'],
        'places' => ['place', 'places'],
        'prompts' => ['NewSolari\\Prompts\\Models\\Prompt'], // in no morph map: its class name
        'receipts' => ['receipt', 'receipts'],
        'reference_materials' => ['reference_material', 'reference_materials'],
        'tags' => ['tag', 'tags'],
        'tasks' => ['task', 'tasks'],
    ];

    /**
     * The meta-app records a source may name, and the table and morph aliases they are read by
     * (sourceRule()): source_plugin => [table, aliases].
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    private const SOURCES = [
        'investigations-meta-app' => ['investigations', ['investigation', 'investigations']],
    ];

    /**
     * Settle the records made from $container while it is deleted, inside the deletion's transaction:
     * those of the types in $delete that $user may delete on their own are deleted, everything else is
     * kept. Any failure throws, so that nothing is deleted.
     *
     * Kept counts only what the user may read (the type's module, app and read permission, and the
     * row): a record they may not see is not told of, not even as a number.
     *
     * @param  PluginBase  $app  the container's plugin: its id is the records' source_plugin
     * @param  list<string>  $delete  the types to delete (RecentlyDeleted::TYPES keys, each its table's name)
     * @return array{deleted: int, kept: int}
     */
    public static function settle(BaseEntity $container, PluginBase $app, IdentityUserContract $user, array $delete): array
    {
        $partition = $container->partitionIdOrNull();
        if ($partition === null) {
            return ['deleted' => 0, 'kept' => 0]; // in no one's partition: nothing was made from it there
        }

        $types = self::deletable($delete); // before a row is read: a mistake in the list deletes nothing
        $deleted = 0;
        $kept = 0;
        foreach (self::TABLES as $table => $aliases) {
            $rows = self::rowsMadeFrom($table, $app->getId(), $container->record_id, $partition);
            if ($rows === []) {
                continue;
            }
            $deletes = $types[$table] ?? null;
            if ($deletes !== null && ! RecentlyDeleted::opensTo($deletes[0], $user, $partition)) {
                $deletes = null;
            }
            $module = str_replace('_', '-', $table);
            $reads = RecentlyDeleted::appOpensTo($module, "{$module}-mini-app", $user, $partition)
                && $app->checkUserPermission($user, "{$table}.read");
            foreach ($rows as [$id, $row]) {
                if ($deletes !== null) {
                    [$type, $plugin] = $deletes;
                    $record = $type->model::query()->withoutGlobalScopes()->whereKey($id)->where('deleted', false)->lockForUpdate()->first();
                    if ($record === null) {
                        continue; // deleted or purged since the rows were read: neither deleted here nor kept
                    }
                    if ($plugin->checkDataAccess($record, $user, 'delete')) {
                        $plugin->deleteDataItem($record, $user);
                        if ($record->getAttribute('deleted') !== true) {
                            throw new \RuntimeException("The {$type->label} {$id} refused its delete"); // a 'deleting' listener's no
                        }
                        $deleted++;

                        continue;
                    }
                    $row = $record->getAttributes(); // as it is now
                }
                if ($reads && RecordAccess::canReadRow($row, $aliases, $user, ['created_by', 'uploaded_by'])) {
                    $kept++;
                }
            }
        }

        return ['deleted' => $deleted, 'kept' => $kept];
    }

    /**
     * The rule for the source_record_id of $data, a record made or changed in $partitionId: when
     * source_plugin says it was made from a meta-app's record, one the user may read there, else the
     * same refusal as an id of nothing (ReadableRecord). Null when there is nothing to check: no such
     * claim, or - on an update - the one the record already holds ($stored: the source it was made
     * from may since have been deleted, or closed to this user; the record stays editable).
     *
     * @param  array<string, mixed>  $data
     */
    public static function sourceRule(array $data, IdentityUserContract $user, ?string $partitionId, ?BaseEntity $stored = null): ?ReadableRecord
    {
        $plugin = $data['source_plugin'] ?? null;
        $source = is_string($plugin) ? (self::SOURCES[$plugin] ?? null) : null;
        if ($source === null) {
            return null;
        }
        if ($stored !== null && $stored->getAttribute('source_plugin') === $plugin
            && $stored->getAttribute('source_record_id') === ($data['source_record_id'] ?? null)) {
            return null;
        }

        return ReadableRecord::table($source[0], $user, $partitionId, $source[1]);
    }

    /**
     * The types to delete and their plugins, by table. One this app does not load, or that is no
     * mini-app's, is our own mistake: it throws, so nothing is deleted, rather than keeping in one
     * deployment form what the other deletes.
     *
     * @param  list<string>  $keys
     * @return array<string, array{DeletedType, MiniAppBase<BaseEntity>}>
     */
    private static function deletable(array $keys): array
    {
        $types = [];
        $loaded = $keys === [] ? [] : RecentlyDeleted::types();
        foreach ($keys as $key) {
            $type = $loaded[$key] ?? null;
            $plugin = $type?->plugin;
            if (! $plugin instanceof MiniAppBase) {
                throw new \LogicException("MadeFromRecords: {$key} is not a type whose records this app can delete");
            }
            /** @var MiniAppBase<BaseEntity> $plugin */
            $types[$key] = [$type, $plugin];
        }

        return $types;
    }

    /**
     * The live rows of $table made from the record, in its partition, by id; the columns
     * RecordAccess::canReadRow() reads. None where this database has no such table (a module service's
     * own test database). A blocknote is its current version (every version keeps the source).
     *
     * @return list<array{string, \stdClass}> each row with its id
     */
    private static function rowsMadeFrom(string $table, string $sourcePlugin, string $sourceId, string $partition): array
    {
        $columns = Schema::getColumnListing($table);
        if (! in_array('source_record_id', $columns, true)) {
            return [];
        }
        $query = DB::table($table)
            ->where('source_plugin', $sourcePlugin)
            ->where('source_record_id', $sourceId)
            ->where('partition_id', $partition)
            ->where('deleted', false)
            ->orderBy('record_id');
        if ($table === 'blocknotes') {
            $query->where('kind', 'note')->where('is_current', true);
        }

        $rows = [];
        $read = ['record_id', 'source_plugin', 'source_record_id', 'partition_id', 'deleted', 'created_by', 'uploaded_by', 'is_public'];
        // compared again here: MySQL's collation also matches another spelling of the ids ('Investigations-Meta-App')
        $exact = fn (\stdClass $row): bool => [$row->source_plugin, $row->source_record_id] === [$sourcePlugin, $sourceId];
        foreach ($query->get(array_intersect($read, $columns))->filter($exact) as $row) {
            if (is_string($row->record_id)) {
                $rows[] = [$row->record_id, $row];
            }
        }

        return $rows;
    }
}
