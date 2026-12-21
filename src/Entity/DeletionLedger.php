<?php

namespace NewSolari\Core\Entity;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use NewSolari\Core\Contracts\HasDeletionEnds;
use NewSolari\Core\Entity\Traits\SoftDeletes;

/**
 * What each soft delete took, so that a restore brings back exactly that (the owner's answer W4-10,
 * 2026-12-05: "a restored record gets back the links the delete removed along with it";
 * CORE-RESTORE, 2026-12-06; coverage/core.md CORE-20, CORE-21, CORE-47; the design is
 * verification/tla/relations/Relations.tla, MCRelationsRestore / MCRelationsArchive).
 *
 * A soft delete through the model (SoftDeletes::softDelete()) is a deletion: one transaction, and a
 * frame on a stack while its 'deleting' and 'deleted' listeners run, so every soft delete inside it
 * - SoftDeleteCascade's children, and theirs - belongs to it. Each row it soft-deletes gets an entry
 * in the deletion_ledger table: the record itself (taken by no one: its own deletion), each child
 * (taken by the record whose cascade deleted it), each relationship row and share (taken by the
 * record whose deletion soft-deleted them: HasUnifiedRelationships, Shareable). One entry per row:
 * the deletion holding it now.
 *
 * A restore (SoftDeletes::restore()) restores the record, forgets its entry, then brings back
 * exactly the rows its deletion took, each through its model's restore() (so what a child took
 * comes back with it): a relationship row only once both its ends are live - a row whose other end
 * was deleted (on its own, after this deletion) is handed over to that end and comes back with it; a
 * row whose other end is gone (archived) stays deleted; a record that joins others the same way
 * (HasDeletionEnds: an investigation's connection, 2026-12-06) follows the same rule, and
 * handOver() is that hand-over for a module's own use. Nothing removed before the deletion (an
 * unlink, a child deleted on its own: never taken) or separately after it (an entry that no longer
 * names this deletion) comes back.
 *
 * Before 2026-12-06 nothing was recorded: a restore brought back no relationship row, tag link or
 * share, and SoftDeleteCascade restored every deleted child ($cascadeOnRestore) or none (CORE-REL's
 * F3, reported 2026-12-02; tla/relations MCDefectRestoreBefore).
 *
 * The archive (ArchiveService) keeps to it: a row taken by a deletion that can still be restored
 * stays in its table, and a record is archived together with everything its deletion took.
 *
 * Without the table (its migration not run yet) deletions and restores work as before: nothing is
 * recorded, a restore brings back the record alone; a warning is logged once per process.
 */
final class DeletionLedger
{
    public const TABLE = 'deletion_ledger';

    /** The table of relationship rows: restored only once both ends are live. */
    public const RELATIONSHIPS = 'entity_relationships';

    /** The table of record shares. */
    public const SHARES = 'record_shares';

    /** An end of a relationship row that is not in its table any more (archived, purged). */
    private const GONE = 'gone';

    /** An end that is in its table and not deleted (or that this service cannot look up). */
    private const LIVE = 'live';

    /** @var list<array{batch: string, table: string, id: string}> the deletions in progress, innermost last */
    private static array $frames = [];

    /** @var array<string, true> table:id of the restores in progress */
    private static array $restoring = [];

    /** @var \WeakMap<Connection, true>|null the connections whose database has the table */
    private static ?\WeakMap $present = null;

    private static bool $warned = false;

    /**
     * Run $delete (SoftDeletes::softDelete()'s work) as a recorded deletion of $model: in one
     * transaction; every soft delete it makes (its cascade) belongs to it; when it deleted, the
     * model's entry is written, taken by the deletion around it (null for a top-level delete).
     *
     * @param  \Closure(): bool  $delete
     */
    public static function deleting(Model $model, \Closure $delete): bool
    {
        $connection = $model->getConnection();
        if (! self::available($connection)) {
            return $delete();
        }

        $outer = self::$frames === [] ? null : self::$frames[array_key_last(self::$frames)];
        $frame = [
            'batch' => $outer['batch'] ?? (string) Str::uuid(),
            'table' => $model->getTable(),
            'id' => self::keyOf($model),
        ];

        return \NewSolari\Core\Database\WriteLock::transaction($model, function () use ($connection, $model, $delete, $frame, $outer): bool {
            self::$frames[] = $frame;
            try {
                $done = $delete();
            } finally {
                array_pop(self::$frames);
            }
            if ($done) {
                self::put($connection, $frame['batch'], $frame['table'], [$frame['id']], $model::class, $outer);
            }

            return $done;
        });
    }

    /**
     * Record rows of $table that the deletion of $taker, in progress, soft-deleted with it
     * (HasUnifiedRelationships' relationship rows, Shareable's shares). Outside $taker's own soft
     * delete (a force delete, a model without SoftDeletes) nothing is recorded: those rows never
     * come back with it.
     *
     * @param  list<string>  $ids
     * @param  class-string<Model>  $class  the model of $table's rows
     */
    public static function taken(Model $taker, string $table, array $ids, string $class): void
    {
        $frame = self::frameOf($taker);
        if ($frame === null || $ids === [] || ! self::available($taker->getConnection())) {
            return;
        }
        self::put($taker->getConnection(), $frame['batch'], $table, $ids, $class, $frame);
    }

    /**
     * Run $restore (SoftDeletes::restore()'s work) for $model, then bring back exactly what its
     * deletion took, in one transaction.
     *
     * @param  \Closure(): bool  $restore
     */
    public static function restoring(Model $model, \Closure $restore): bool
    {
        $connection = $model->getConnection();
        if (! self::available($connection)) {
            return $restore();
        }
        $table = $model->getTable();
        $id = self::keyOf($model);
        $key = $table.':'.$id;
        if (isset(self::$restoring[$key])) {
            // restored again from inside its own restore (a listener): the record only
            return $restore();
        }

        return \NewSolari\Core\Database\WriteLock::transaction($model, function () use ($connection, $restore, $table, $id, $key): bool {
            self::$restoring[$key] = true;
            try {
                if (! $restore()) {
                    return false;
                }
                self::forget($connection, $table, [$id]);
                self::bringBack($connection, $table, $id);

                return true;
            } finally {
                unset(self::$restoring[$key]);
            }
        });
    }

    /**
     * Remove the entries of these rows (restored, revived, archived: no deletion holds them now).
     *
     * @param  list<string>  $ids
     */
    public static function forget(Connection $connection, string $table, array $ids): void
    {
        if ($ids === [] || ! self::available($connection)) {
            return;
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            $connection->table(self::TABLE)->where('member_table', $table)->whereIn('member_id', $chunk)->delete();
        }
    }

    /**
     * The record whose deletion holds this row, as [table, id], or null (deleted on its own, or no
     * entry).
     *
     * @return array{string, string}|null
     */
    public static function takerOf(Connection $connection, string $table, string $id): ?array
    {
        if (! self::available($connection)) {
            return null;
        }
        $entry = $connection->table(self::TABLE)->where('member_table', $table)->where('member_id', $id)->first();
        if (! $entry instanceof \stdClass) {
            return null;
        }
        $takerTable = $entry->taken_by_table ?? null;
        $takerId = $entry->taken_by_id ?? null;

        return is_string($takerTable) && is_string($takerId) ? [$takerTable, $takerId] : null;
    }

    /**
     * The rows the deletion of this record took, as [table, id], in the order they were taken.
     *
     * @return list<array{string, string}>
     */
    public static function takenBy(Connection $connection, string $table, string $id): array
    {
        if (! self::available($connection)) {
            return [];
        }
        $rows = [];
        foreach (self::entriesTakenBy($connection, $table, $id) as $entry) {
            $rows[] = [$entry['member_table'], $entry['member_id']];
        }

        return $rows;
    }

    /**
     * Remove every entry of this row and every entry taken by it (the row was archived or purged:
     * nothing can restore it, nor through it).
     */
    public static function forgetAll(Connection $connection, string $table, string $id): void
    {
        if (! self::available($connection)) {
            return;
        }
        $connection->table(self::TABLE)->where(function ($q) use ($table, $id) {
            $q->where(fn ($m) => $m->where('member_table', $table)->where('member_id', $id))
                ->orWhere(fn ($t) => $t->where('taken_by_table', $table)->where('taken_by_id', $id));
        })->delete();
    }

    /**
     * Whether the ledger's table is in this connection's database (cached once it is: a
     * connection object per database; a missing table is looked for again on the next call).
     */
    public static function available(Connection $connection): bool
    {
        self::$present ??= new \WeakMap();
        if (isset(self::$present[$connection])) {
            return true;
        }
        if ($connection->getSchemaBuilder()->hasTable(self::TABLE)) {
            self::$present[$connection] = true;

            return true;
        }
        if (! self::$warned) {
            self::$warned = true;
            Log::warning('DeletionLedger: the deletion_ledger table is missing (run the migrations): deletions are not '
                .'recorded and a restore brings back the record alone');
        }

        return false;
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * Bring back what the deletion of $table:$id took: the records first (each through its model's
     * restore(), which brings back what IT took), then the shares and relationship rows.
     */
    private static function bringBack(Connection $connection, string $table, string $id): void
    {
        $entries = self::entriesTakenBy($connection, $table, $id);
        $links = [];
        foreach ($entries as $entry) {
            if (in_array($entry['member_table'], [self::RELATIONSHIPS, self::SHARES], true)) {
                $links[] = $entry;

                continue;
            }
            $row = self::deletedMember($entry);
            if ($row === null) {
                self::forget($connection, $entry['member_table'], [$entry['member_id']]);

                continue;
            }
            // a record that joins others (an edge: HasDeletionEnds) only next to live ends, as a
            // relationship row below (CORE-51, 2026-12-06: an investigation's connection came back
            // pointing at a node deleted on its own after its deletion)
            if ($row instanceof HasDeletionEnds) {
                $end = self::deletedRecordEndOf($connection, $row);
                if ($end === self::GONE) {
                    self::forget($connection, $entry['member_table'], [$entry['member_id']]);

                    continue;
                }
                if (is_array($end)) {
                    self::handOverEntry($connection, $entry, $end);

                    continue;
                }
            }
            self::restoreRow($row);
        }

        foreach ($links as $entry) {
            $row = self::deletedMember($entry);
            if ($row === null) {
                self::forget($connection, $entry['member_table'], [$entry['member_id']]);

                continue;
            }
            if ($entry['member_table'] === self::RELATIONSHIPS) {
                $end = self::deletedEndOf($connection, $row);
                if ($end === self::GONE) {
                    // an end that can never come back: the row stays deleted, no deletion holds it
                    self::forget($connection, $entry['member_table'], [$entry['member_id']]);

                    continue;
                }
                if (is_array($end)) {
                    self::handOverEntry($connection, $entry, $end);

                    continue;
                }
            }
            self::restoreRow($row);
        }
    }

    /**
     * The first end of a record that joins others (HasDeletionEnds) that is not live: [table, id]
     * when it is deleted, GONE when it is not in its table; LIVE when every end is live.
     *
     * @return array{string, string}|string
     */
    private static function deletedRecordEndOf(Connection $connection, HasDeletionEnds $row): array|string
    {
        foreach ($row->deletionEnds() as [$table, $id]) {
            if ($id === null || $id === '') {
                continue;
            }
            $end = $connection->table($table)->where('record_id', $id)->first();
            if (! $end instanceof \stdClass) {
                return self::GONE;
            }
            if (self::isDeletedRow($end)) {
                return [$table, $id];
            }
        }

        return self::LIVE;
    }

    /**
     * Hand a deleted row over to another record: its entry now names that record as the deletion
     * holding it, so it comes back with that record's restore and with no other (CORE-51). The
     * ledger does this itself for a row whose end was deleted on its own after the deletion that
     * took it; a module calls it where it knows better (an entry is written for a row that has none).
     */
    public static function handOver(Model $row, string $table, string $id): void
    {
        $connection = $row->getConnection();
        if (! self::available($connection)) {
            return;
        }
        $rowTable = $row->getTable();
        $rowId = self::keyOf($row);
        $updated = $connection->table(self::TABLE)->where('member_table', $rowTable)->where('member_id', $rowId)
            ->update(['taken_by_table' => $table, 'taken_by_id' => $id]);
        if ($updated === 0) {
            self::put($connection, (string) Str::uuid(), $rowTable, [$rowId], $row::class, ['batch' => '', 'table' => $table, 'id' => $id]);
        }
    }

    /** A member's restore through its model (SoftDeletes::restore(): what it took comes back too). */
    private static function restoreRow(Model $row): void
    {
        if (! method_exists($row, 'restore')) {
            throw new \LogicException('DeletionLedger: '.$row::class.' has no restore()');
        }
        $row->restore();
    }

    /**
     * The row's other end was deleted on its own after the deletion that took the row: the row now
     * waits for that end, and comes back with its restore.
     *
     * @param  array{id: int, member_table: string, member_id: string, member_class: string}  $entry
     * @param  array{string, string}  $end
     */
    private static function handOverEntry(Connection $connection, array $entry, array $end): void
    {
        $connection->table(self::TABLE)->where('id', $entry['id'])
            ->update(['taken_by_table' => $end[0], 'taken_by_id' => $end[1]]);
    }

    /**
     * The first end of a relationship row that is not live: [table, id] when it is deleted, GONE when
     * it is not in its table; LIVE when both are live.
     *
     * @return array{string, string}|string
     */
    private static function deletedEndOf(Connection $connection, Model $row): array|string
    {
        $live = self::LIVE;
        foreach ([['source_type', 'source_id'], ['target_type', 'target_id']] as [$typeColumn, $idColumn]) {
            $type = $row->getAttribute($typeColumn);
            $id = $row->getAttribute($idColumn);
            if (! is_string($type) || ! is_string($id)) {
                continue;
            }
            $state = self::endState($connection, $type, $id);
            if ($state === self::GONE || is_array($state)) {
                return $state;
            }
        }

        return $live;
    }

    /**
     * An end's state: looked up in its table when this service knows its type (the morph map), else
     * through the ledger (an end deleted through its model has an entry); an end of an unknown
     * type without an entry is taken as live.
     *
     * @return array{string, string}|string
     */
    private static function endState(Connection $connection, string $type, string $id): array|string
    {
        $class = Relation::getMorphedModel($type) ?? $type;
        if (class_exists($class) && is_subclass_of($class, Model::class)) {
            $probe = new $class;
            $table = $probe->getTable();
            $row = $connection->table($table)->where($probe->getKeyName(), $id)->first();
            if (! $row instanceof \stdClass) {
                return self::GONE;
            }

            return self::isDeletedRow($row) ? [$table, $id] : self::LIVE;
        }

        $entry = $connection->table(self::TABLE)->where('member_id', $id)
            ->whereNotIn('member_table', [self::RELATIONSHIPS, self::SHARES])->first();
        $table = $entry instanceof \stdClass ? ($entry->member_table ?? null) : null;
        if (! is_string($table)) {
            return self::LIVE;
        }
        $row = $connection->table($table)->where('record_id', $id)->first();
        if (! $row instanceof \stdClass) {
            return self::GONE;
        }
        if (self::isDeletedRow($row)) {
            return [$table, $id];
        }
        // restored by something that did not go through restore(): the entry is stale
        self::forget($connection, $table, [$id]);

        return self::LIVE;
    }

    /**
     * The member's row through its model, if it is still there and deleted (else null: restored or
     * revived meanwhile, or gone).
     *
     * @param  array{id: int, member_table: string, member_id: string, member_class: string}  $entry
     */
    private static function deletedMember(array $entry): ?Model
    {
        $class = $entry['member_class'];
        if (! class_exists($class) || ! is_subclass_of($class, Model::class)
            || ! in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            // a deletion is restored where it was made: its models are loaded there
            throw new \LogicException("DeletionLedger: {$entry['member_table']} {$entry['member_id']} was deleted by {$class}, "
                .'which is not a soft-deleting model here: it cannot be restored');
        }
        $row = $class::query()->withoutGlobalScopes()->whereKey($entry['member_id'])->first();
        if ($row === null || ! self::isDeletedRow($row)) {
            return null;
        }

        return $row;
    }

    /**
     * @return list<array{id: int, member_table: string, member_id: string, member_class: string}>
     */
    private static function entriesTakenBy(Connection $connection, string $table, string $id): array
    {
        $entries = [];
        foreach ($connection->table(self::TABLE)
            ->where('taken_by_table', $table)->where('taken_by_id', $id)
            ->orderBy('id')->get() as $entry) {
            $entryId = $entry->id ?? null;
            $memberTable = $entry->member_table ?? null;
            $memberId = $entry->member_id ?? null;
            $memberClass = $entry->member_class ?? null;
            if (! is_numeric($entryId) || ! is_string($memberTable) || ! is_string($memberId) || ! is_string($memberClass)) {
                throw new \UnexpectedValueException('DeletionLedger: a malformed entry taken by '.$table.' '.$id);
            }
            $entries[] = ['id' => (int) $entryId, 'member_table' => $memberTable, 'member_id' => $memberId, 'member_class' => $memberClass];
        }

        return $entries;
    }

    /**
     * Write the entries of these rows (each row's previous entry replaced: the deletion holding it
     * now is this one).
     *
     * @param  list<string>  $ids
     * @param  array{batch: string, table: string, id: string}|null  $taker
     */
    private static function put(Connection $connection, string $batch, string $table, array $ids, string $class, ?array $taker): void
    {
        $now = now();
        foreach (array_chunk($ids, 500) as $chunk) {
            $connection->table(self::TABLE)->where('member_table', $table)->whereIn('member_id', $chunk)->delete();
            $connection->table(self::TABLE)->insert(array_map(fn (string $memberId): array => [
                'batch_id' => $batch,
                'member_table' => $table,
                'member_id' => $memberId,
                'member_class' => $class,
                'taken_by_table' => $taker['table'] ?? null,
                'taken_by_id' => $taker['id'] ?? null,
                'created_at' => $now,
            ], $chunk));
        }
    }

    /**
     * The innermost deletion in progress, if it is $model's.
     *
     * @return array{batch: string, table: string, id: string}|null
     */
    private static function frameOf(Model $model): ?array
    {
        $top = self::$frames === [] ? null : self::$frames[array_key_last(self::$frames)];
        if ($top === null || $top['table'] !== $model->getTable()) {
            return null;
        }

        return $top['id'] === self::keyOf($model) ? $top : null;
    }

    /** A saved record's key, as text (every soft-deleting table's key is its string record_id). */
    private static function keyOf(Model $model): string
    {
        $key = $model->getKey();
        if (! is_string($key) && ! is_int($key)) {
            throw new \LogicException($model::class.': a soft delete or restore needs a saved record');
        }

        return (string) $key;
    }

    /** Whether a row's boolean 'deleted' column is set (true, 1 or '1', as the driver returns it). */
    private static function isDeletedRow(Model|\stdClass $row): bool
    {
        $deleted = $row instanceof Model ? $row->getAttribute('deleted') : ($row->deleted ?? null);

        return $deleted === true || $deleted === 1 || $deleted === '1';
    }
}
