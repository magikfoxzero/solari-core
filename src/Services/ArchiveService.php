<?php

namespace NewSolari\Core\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Core\Events\RecordsPurging;
use NewSolari\Core\Support\ArrayShape;

/**
 * Service for archiving soft-deleted records and GDPR purging.
 *
 * Archives records that have been soft-deleted for longer than the configured
 * retention period. Also provides GDPR-compliant hard-delete functionality.
 *
 * Settings come from config/archive.php, which casts its env values (retention_days, batch_size,
 * chunk_delay_ms are ints, archive_purge_days an int or null): they are read with the checking
 * getters, and a value of the wrong type is a misconfiguration (a logged 500).
 *
 * Archives keep no credentials (FIXUP-4, 2026-12-02; the coordinator's decision for the owner's
 * review): a table's `scrub` columns (archive.tables.<table>.scrub, e.g. identity_users'
 * password_hash) are null in every archive copy of its rows; every other column is copied as it is.
 * Until then an archived user's password hash and recovery token stayed in identity_users_archive
 * until archive:purge (never, while ARCHIVE_PURGE_DAYS is unset).
 *
 * A table's own retention period (archive.tables.<table>.retention_days) replaces the global one for
 * that table (since 2026-12-06: retentionDays()).
 *
 * A record's GDPR purge (gdprPurge(), gdprPurgeByUser()) takes what is its own at every depth: its `cascade`
 * tables' rows and its `purge_with` tables' (table => the columns that name it), each with its own in turn,
 * and the links that name it; the rows of others that name it in an `unlink` entry's columns lose the
 * reference. A table with `refuse_purge` (the reason) is never purged. A user's record that another user
 * takes part in through a `shared_through` table is kept, anonymized (C-GDPR, 2026-12-22), and so is one of a
 * table whose `kept` says so (system content others see: true, every record; or flag columns, a record with one
 * of them set; C-GDPR round 3).
 *
 * @phpstan-type TableConfig array{priority: int, enabled: bool, cascade: list<string>, scrub: list<string>, retention_days: int|null, purge_with: array<string, list<string>>, unlink: array<string, list<string>>, shared_through: list<string>, refuse_purge: string|null, kept: true|list<string>}
 */
class ArchiveService
{
    /**
     * What a kept record's NOT NULL creator column names once its creator is erased (gdprKeepShared();
     * a nullable one is null): the nil UUID, which names no user (record ids are random UUIDs).
     */
    public const ERASED_USER = '00000000-0000-0000-0000-000000000000';

    /**
     * Archive all eligible records from a specific table.
     *
     * @param  string  $tableName  The source table to archive from
     * @param  string|null  $partitionId  Optional partition to limit archival
     * @param  bool  $ignoreRetention  If true, archives all deleted records regardless of retention period
     * @return ArchiveResult Result containing counts and status
     */
    public function archiveTable(string $tableName, ?string $partitionId = null, bool $ignoreRetention = false): ArchiveResult
    {
        $config = $this->getTableConfig($tableName);

        if ($config === null || ! $config['enabled']) {
            return new ArchiveResult(
                table: $tableName,
                archived: 0,
                failed: 0,
                skipped: 0,
                message: 'Table not configured or disabled for archiving'
            );
        }

        if ($reason = $this->unarchivableReason($tableName, $ignoreRetention, $partitionId)) {
            return new ArchiveResult(
                table: $tableName,
                archived: 0,
                failed: 0,
                skipped: 0,
                message: $reason
            );
        }

        $retentionDays = $this->retentionDays($tableName);
        $batchSize = Config::integer('archive.batch_size', 500);
        $chunkDelayMs = Config::integer('archive.chunk_delay_ms', 100);
        $archiveTable = $this->getArchiveTableName($tableName);

        // Verify archive table exists
        if (! Schema::hasTable($archiveTable)) {
            return new ArchiveResult(
                table: $tableName,
                archived: 0,
                failed: 0,
                skipped: 0,
                message: "Archive table '{$archiveTable}' does not exist"
            );
        }

        $cutoffDate = $ignoreRetention ? now() : now()->subDays($retentionDays);
        $totalArchived = 0;
        $totalFailed = 0;
        $totalSkipped = 0;

        try {
            // Process in batches, in record_id order after the last batch's last id: a record that
            // fails or is skipped stays in the table (deleted, past retention) and was fetched
            // again by every next batch, so one such record made this loop endless (CORE-REL,
            // 2026-12-02: a deleted task with a checklist, whose foreign key refuses the task's
            // delete; the nightly archive:records then never finished)
            $after = null;
            while (true) {
                $query = DB::table($tableName)
                    ->where('deleted', true);

                // Only apply retention filter if not ignoring it
                if (! $ignoreRetention) {
                    $query->where('updated_at', '<', $cutoffDate);
                }

                if ($partitionId) {
                    $query->where('partition_id', $partitionId);
                }

                if ($after !== null) {
                    $query->where('record_id', '>', $after);
                }

                $records = $query->orderBy('record_id')->limit($batchSize)->get();

                if ($records->isEmpty()) {
                    break;
                }
                $after = self::recordIdOf($records->last());

                $batchResult = $this->archiveBatch($tableName, $archiveTable, $records);
                $totalArchived += $batchResult['archived'];
                $totalFailed += $batchResult['failed'];
                $totalSkipped += $batchResult['skipped'];

                // Delay between batches to reduce database load
                if ($chunkDelayMs > 0) {
                    usleep($chunkDelayMs * 1000);
                }
            }

            // Handle cascade children
            foreach ($config['cascade'] as $childTable) {
                $childResult = $this->archiveOrphanedChildren($childTable, $tableName, $partitionId);
                $totalArchived += $childResult['archived'];
                $totalFailed += $childResult['failed'];
                $totalSkipped += $childResult['skipped'];
            }

            $this->logArchiveOperation($tableName, $partitionId, $totalArchived, $totalFailed);

            return new ArchiveResult(
                table: $tableName,
                archived: $totalArchived,
                failed: $totalFailed,
                skipped: $totalSkipped,
                message: 'Archive completed successfully'
            );
        } catch (\Exception $e) {
            Log::error('Archive operation failed', [
                'table' => $tableName,
                'partition_id' => $partitionId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return new ArchiveResult(
                table: $tableName,
                archived: $totalArchived,
                failed: $totalFailed,
                skipped: $totalSkipped,
                message: 'Archive failed: '.$e->getMessage()
            );
        }
    }

    /**
     * Archive all configured tables.
     *
     * @param  string|null  $partitionId  Optional partition to limit archival
     * @param  bool  $ignoreRetention  If true, archives all deleted records regardless of retention period
     * @return array<ArchiveResult> Results for each table
     */
    public function archiveAll(?string $partitionId = null, bool $ignoreRetention = false): array
    {
        $results = [];
        $tables = $this->getEnabledTables();

        // Sort by priority
        uasort($tables, fn ($a, $b) => $a['priority'] <=> $b['priority']);

        foreach ($tables as $tableName => $config) {
            $results[$tableName] = $this->archiveTable($tableName, $partitionId, $ignoreRetention);
        }

        return $results;
    }

    /**
     * Get count of records eligible for archiving.
     *
     * @param  string  $tableName  The table to check
     * @param  string|null  $partitionId  Optional partition filter
     * @param  bool  $ignoreRetention  If true, counts all deleted records regardless of retention period
     * @return int Number of eligible records
     */
    public function getEligibleCount(string $tableName, ?string $partitionId = null, bool $ignoreRetention = false): int
    {
        if ($this->unarchivableReason($tableName, $ignoreRetention, $partitionId)) {
            return 0;
        }

        $query = DB::table($tableName)
            ->where('deleted', true);

        // Only apply retention filter if not ignoring it
        if (! $ignoreRetention) {
            $cutoffDate = now()->subDays($this->retentionDays($tableName));
            $query->where('updated_at', '<', $cutoffDate);
        }

        if ($partitionId) {
            $query->where('partition_id', $partitionId);
        }

        return $query->count();
    }

    /**
     * Get counts for all configured tables.
     *
     * @param  string|null  $partitionId  Optional partition filter
     * @param  bool  $ignoreRetention  If true, counts all deleted records regardless of retention period
     * @return array<string, int> Table name => eligible count
     */
    public function getAllEligibleCounts(?string $partitionId = null, bool $ignoreRetention = false): array
    {
        $counts = [];
        $tables = $this->getEnabledTables();

        foreach ($tables as $tableName => $config) {
            if (Schema::hasTable($tableName)) {
                $counts[$tableName] = $this->getEligibleCount($tableName, $partitionId, $ignoreRetention);
            }
        }

        return $counts;
    }

    /**
     * GDPR: Permanently delete a specific record from both main and archive tables, with everything that is its
     * own (gdprPurgeDependants(): its configured dependants at every depth, live and archived, and the links that
     * name them), after the rows of others that name it lose the reference (archive.tables.<table>.unlink).
     *
     * A table whose records are never purged (archive.tables.<table>.refuse_purge) answers why, deleting nothing.
     *
     * @param  string  $tableName  The table containing the record
     * @param  string  $recordId  The record_id to purge
     * @return GdprPurgeResult Result with deletion counts
     */
    public function gdprPurge(string $tableName, string $recordId): GdprPurgeResult
    {
        if (! config('archive.gdpr.enabled', true)) {
            return new GdprPurgeResult(
                success: false,
                mainDeleted: 0,
                archiveDeleted: 0,
                cascadeDeleted: 0,
                message: 'GDPR purge is disabled'
            );
        }
        $refused = $this->getTableConfig($tableName)['refuse_purge'] ?? null;
        if ($refused !== null) {
            return new GdprPurgeResult(
                success: false,
                mainDeleted: 0,
                archiveDeleted: 0,
                cascadeDeleted: 0,
                message: 'GDPR purge refused: '.$refused
            );
        }

        $archiveTable = $this->getArchiveTableName($tableName);
        // the schema's foreign keys (columnsNaming()) are read before the transaction: on SQLite its write
        // lock was held while every table's keys were read (BACKLOG "LOW, performance (W8A CORE-GDPR")
        $this->foreignKeysTo($tableName);
        if (! $this->oneRun) {
            $this->morphTypes = null;
        }

        try {
            return \NewSolari\Core\Database\WriteLock::transactionOn(DB::connection(), $tableName, 'record_id', function () use ($tableName, $archiveTable, $recordId): GdprPurgeResult {
                // what the rows stand for outside the database goes too, at once (the files
                // module's stored bytes: RecordsPurging, 2026-12-06), read while the rows are here
                event(new RecordsPurging($tableName, 'record_id', $recordId));

                // Its dependants first: a child's foreign key refuses the record's delete
                // (file_versions.file_id: every file's purge failed with the keys enforced, until
                // 2026-12-06), and a key that cascades would drop them unaccounted
                $cascadeDeleted = $this->gdprPurgeDependants($tableName, $recordId);

                // Delete from archive table (if exists)
                $archiveDeleted = Schema::hasTable($archiveTable)
                    ? DB::table($archiveTable)->where('original_record_id', $recordId)->delete()
                    : 0;

                // Delete from main table
                $mainDeleted = DB::table($tableName)
                    ->where('record_id', $recordId)
                    ->delete();
                // gone for good: no deletion holds it, and nothing waits for its restore (what its
                // deletion took is archived on its own from now on; DeletionLedger)
                DeletionLedger::forgetAll($this->ledgerConnection(), $tableName, $recordId);

                // Log for audit
                if (config('archive.gdpr.audit_log', true)) {
                    $this->logGdprPurge($tableName, $recordId, $mainDeleted, $archiveDeleted, $cascadeDeleted);
                }

                return new GdprPurgeResult(
                    success: true,
                    mainDeleted: $mainDeleted,
                    archiveDeleted: $archiveDeleted,
                    cascadeDeleted: $cascadeDeleted,
                    message: 'GDPR purge completed successfully'
                );
            });
        } catch (\Exception $e) {
            Log::error('GDPR purge failed', [
                'table' => $tableName,
                'record_id' => $recordId,
                'error' => $e->getMessage(),
            ]);

            return new GdprPurgeResult(
                success: false,
                mainDeleted: 0,
                archiveDeleted: 0,
                cascadeDeleted: 0,
                message: 'GDPR purge failed: '.$e->getMessage()
            );
        }
    }

    /**
     * GDPR: Purge all records created by a specific user, live and archived, each with what is its own
     * (gdprPurgeDependants(); from the user's archived records too since C-GDPR, 2026-12-22: until then only the
     * live ones' dependants went, so an archived person's archived addresses stayed, BACKLOG "MEDIUM (REVIEW-CORE2
     * MEDIUM-2").
     *
     * Except a record other users take part in (archive.tables.<table>.shared_through; the owner, 2026-12-21:
     * "Erasing a rooms creator should anonymize those rooms"): it stays, no longer naming the user
     * (gdprKeepShared()), and only the user's own rows of its dependants go. Until then erasing a chat room's
     * creator deleted every member's messages and memberships. Kept too: a record of a table with
     * archive.tables.<table>.kept (system content others see: an admin's broadcasts, banners, settings, system
     * and public tags; C-GDPR round 3).
     *
     * Then what names the user outside its records (C-GDPR round 2, 2026-12-22; config/archive.php's gdpr keys,
     * gdprUserDecisions()): the user's own rows of other tables go, live and archived, each with its dependants
     * (archive.gdpr.user_rows: a membership of another user's room, a received copy, a share given to the user;
     * user_rows_of_type, by an id beside its type, since C-GDPR round 3: a broadcast to the user alone, the user's
     * settings; counted in cascadeDeleted); others' rows lose their references to the user (archive.gdpr.user_refs, and every
     * table's updated_by and deleted_by: gdprAnonymize()); and while a table this purge does not reach
     * (archive.gdpr.elsewhere, another module's) holds a row naming the user, the purge answers incomplete: success
     * false, those tables in the message and in GdprPurgeResult::$remaining (gdprRemaining()). Until then those rows
     * stayed (memberships, reactions, received copies, assignees, every audit column) and the purge answered success.
     *
     * @param  string  $userId  The user's record_id
     * @return GdprPurgeResult Result with deletion counts
     */
    public function gdprPurgeByUser(string $userId): GdprPurgeResult
    {
        if (! config('archive.gdpr.enabled', true)) {
            return new GdprPurgeResult(
                success: false,
                mainDeleted: 0,
                archiveDeleted: 0,
                cascadeDeleted: 0,
                message: 'GDPR purge is disabled'
            );
        }

        $totalMainDeleted = 0;
        $totalArchiveDeleted = 0;
        $totalCascadeDeleted = 0;
        $tables = $this->getEnabledTables();
        // detail tables before the tables they belong to (the archive's priorities: 1 identity, 2
        // main records, 3-5 their details): a child's foreign key refuses its parent's delete
        uasort($tables, fn (array $a, array $b): int => $b['priority'] <=> $a['priority']);

        try {
            // the tables this database has, with the created_by column the purge deletes by, known before
            // its transaction: the write lock names the first of them (SQLite's lock is the whole
            // database's, any table takes it); none: nothing to purge, and no transaction. (The lock named
            // EntityRelationship's table, so on a database without core's tables the purge failed: "no such
            // table"; BACKLOG "LOW (S-CORE-R2 open item 1)".)
            $tables = array_filter($tables, fn (string $tableName): bool => Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'created_by'), ARRAY_FILTER_USE_KEY);
            // the schema's foreign keys, before the transaction (gdprPurge())
            $this->foreignKeysTo('');
            $this->morphTypes = null;
            // archive.gdpr's decisions, and the references to empty: every table's updated_by and deleted_by (an
            // archive table's too), user_refs' columns besides
            [$userRows, $userRefs, $elsewhere, $typedRows] = self::gdprUserDecisions();
            $references = [];
            foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $info) {
                $references[$info['name']] = self::AUDIT_REFERENCES;
            }
            foreach ($userRefs as $table => $columns) {
                foreach ([$table, $this->getArchiveTableName($table)] as $name) {
                    $references[$name] = $columns + self::AUDIT_REFERENCES;
                }
            }
            $purge = function () use ($userId, $tables, $userRows, $typedRows, $references, $elsewhere, &$totalMainDeleted, &$totalArchiveDeleted, &$totalCascadeDeleted): GdprPurgeResult {
                foreach ($tables as $tableName => $config) {
                    $archiveTable = $this->getArchiveTableName($tableName);
                    $recordIds = [];
                    foreach ([...DB::table($tableName)->where('created_by', $userId)->pluck('record_id')->all(),
                        ...(Schema::hasTable($archiveTable) ? DB::table($archiveTable)->where('created_by', $userId)->pluck('original_record_id')->all() : [])] as $recordId) {
                        if (is_string($recordId)) {
                            $recordIds[] = $recordId;
                        }
                    }
                    // kept (anonymized: no longer created_by the user) before the announcement, which names
                    // the rows this purge deletes
                    $kept = $this->gdprKeepShared($tableName, $recordIds, $userId);

                    // what the rows stand for outside the database goes too, at once (RecordsPurging)
                    event(new RecordsPurging($tableName, 'created_by', $userId));

                    // each purged record's dependants first, whoever made them (their keys refuse
                    // the record's delete); a kept record's, the user's own only
                    foreach ($recordIds as $recordId) {
                        $totalCascadeDeleted += $this->gdprPurgeDependants($tableName, $recordId,
                            onlyUser: in_array($recordId, $kept, true) ? $userId : null);
                    }

                    // Delete from archive table first
                    if (Schema::hasTable($archiveTable)) {
                        $totalArchiveDeleted += DB::table($archiveTable)
                            ->where('created_by', $userId)
                            ->delete();
                    }

                    // Delete from main table
                    $totalMainDeleted += DB::table($tableName)
                        ->where('created_by', $userId)
                        ->delete();
                }

                // the user's own rows of other tables, live and archived, each with its dependants: as the
                // dependants of the account, by the columns given (gdprPurgeCascade())
                foreach ($userRows as $table => $columns) {
                    $totalCascadeDeleted += $this->gdprPurgeCascade($table, 'identity_users', $userId, [], $columns);
                }
                // ... and those that name the user by an id beside a type (a broadcast to the user alone)
                foreach ($typedRows as $table => $byColumn) {
                    foreach ($byColumn as $column => $types) {
                        $totalCascadeDeleted += $this->gdprPurgeCascade($table, 'identity_users', $userId, [], [$column], where: $types);
                    }
                }
                // others' rows keep their data and lose the reference
                foreach ($references as $table => $columns) {
                    $this->gdprAnonymize($table, $columns, $userId);
                }
                $remaining = $this->gdprRemaining($elsewhere, $userId);

                // Log for audit
                if (config('archive.gdpr.audit_log', true)) {
                    $this->logGdprPurgeByUser($userId, $totalMainDeleted, $totalArchiveDeleted);
                }

                if ($remaining !== []) {
                    return new GdprPurgeResult(
                        success: false,
                        mainDeleted: $totalMainDeleted,
                        archiveDeleted: $totalArchiveDeleted,
                        cascadeDeleted: $totalCascadeDeleted,
                        message: 'GDPR purge by user incomplete: rows that name the user remain where this purge does not reach: '
                            .implode('; ', array_map(fn (string $table, array $left): string => "{$table}: {$left[0]} ({$left[1]})", array_keys($remaining), $remaining)),
                        remaining: array_map(fn (array $left): int => $left[0], $remaining),
                    );
                }

                return new GdprPurgeResult(
                    success: true,
                    mainDeleted: $totalMainDeleted,
                    archiveDeleted: $totalArchiveDeleted,
                    cascadeDeleted: $totalCascadeDeleted,
                    message: 'GDPR purge by user completed successfully'
                );
            };
            // No such table, no transaction (REVIEW-GDPR NIT, kept): only a database without core's tables has
            // none (core's own entity_relationships and record_shares are archive.tables entries with created_by),
            // and no lock can be named there; every step of $purge() is a delete or an update by the user's id, so
            // one that fails leaves the others' work to a re-run, which the failed answer asks for.
            $first = array_key_first($tables);

            return $first === null ? $purge() : \NewSolari\Core\Database\WriteLock::transactionOn(DB::connection(), $first, 'created_by', $purge);
        } catch (\Exception $e) {
            Log::error('GDPR purge by user failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return new GdprPurgeResult(
                success: false,
                mainDeleted: 0,
                archiveDeleted: 0,
                cascadeDeleted: 0,
                message: 'GDPR purge failed: '.$e->getMessage()
            );
        }
    }

    /**
     * Permanently delete old archived records that have exceeded the purge retention period.
     *
     * @param  string  $tableName  The source table name (archive table will be derived)
     * @param  bool  $ignoreRetention  If true, deletes all archived records regardless of age
     * @return PurgeResult Result containing counts and status
     */
    public function purgeArchiveTable(string $tableName, bool $ignoreRetention = false): PurgeResult
    {
        $purgeDays = $this->purgeDays();

        // If purge days is not set and not ignoring retention, purging is disabled
        if (! $ignoreRetention && ($purgeDays === null || $purgeDays <= 0)) {
            return new PurgeResult(
                table: $tableName,
                purged: 0,
                failed: 0,
                message: 'Archive purging is disabled (archive_purge_days not set)'
            );
        }

        $archiveTable = $this->getArchiveTableName($tableName);

        if (! Schema::hasTable($archiveTable)) {
            return new PurgeResult(
                table: $tableName,
                purged: 0,
                failed: 0,
                message: "Archive table '{$archiveTable}' does not exist"
            );
        }

        $batchSize = Config::integer('archive.batch_size', 500);
        $chunkDelayMs = Config::integer('archive.chunk_delay_ms', 100);
        $cutoffDate = $ignoreRetention ? now() : now()->subDays($purgeDays);
        $totalPurged = 0;
        $totalFailed = 0;

        // each batch after the last one, whose rows stay when its delete failed: selected again they made one failure an
        // endless loop (D-GDPR round 3, 2026-12-22, REVIEW-ERASE)
        $after = null;

        try {
            while (true) {
                $query = DB::table($archiveTable)->orderBy('archive_id');

                if ($after !== null) {
                    $query->where('archive_id', '>', $after);
                }
                if (! $ignoreRetention) {
                    $query->where('archived_at', '<', $cutoffDate);
                }

                $recordIds = $query->limit($batchSize)->pluck('archive_id')->toArray();

                if (empty($recordIds)) {
                    break;
                }
                $after = end($recordIds);

                try {
                    $deleted = DB::table($archiveTable)
                        ->whereIn('archive_id', $recordIds)
                        ->delete();
                    $totalPurged += $deleted;
                } catch (\Exception $e) {
                    $totalFailed += count($recordIds);
                    Log::warning('Failed to purge archive batch', [
                        'table' => $archiveTable,
                        'error' => $e->getMessage(),
                    ]);
                }

                if ($chunkDelayMs > 0) {
                    usleep($chunkDelayMs * 1000);
                }
            }

            $this->logPurgeOperation($tableName, $totalPurged, $totalFailed);

            return new PurgeResult(
                table: $tableName,
                purged: $totalPurged,
                failed: $totalFailed,
                message: $totalFailed > 0 ? "Purge completed, but {$totalFailed} rows failed and stay for the next run" : 'Purge completed successfully'
            );
        } catch (\Exception $e) {
            Log::error('Archive purge operation failed', [
                'table' => $tableName,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return new PurgeResult(
                table: $tableName,
                purged: $totalPurged,
                failed: $totalFailed,
                message: 'Purge failed: '.$e->getMessage()
            );
        }
    }

    /**
     * Purge old records from all archive tables.
     *
     * @param  bool  $ignoreRetention  If true, deletes all archived records regardless of age
     * @return array<PurgeResult> Results for each table
     */
    public function purgeAllArchives(bool $ignoreRetention = false): array
    {
        $results = [];
        $tables = $this->getEnabledTables();

        // Sort by priority (reverse order - purge lower priority first)
        uasort($tables, fn ($a, $b) => $b['priority'] <=> $a['priority']);

        foreach ($tables as $tableName => $config) {
            $results[$tableName] = $this->purgeArchiveTable($tableName, $ignoreRetention);
        }

        return $results;
    }

    /**
     * Get count of archived records eligible for purging.
     *
     * @param  string  $tableName  The source table name
     * @param  bool  $ignoreRetention  If true, counts all archived records regardless of age
     * @return int Number of eligible records
     */
    public function getPurgeEligibleCount(string $tableName, bool $ignoreRetention = false): int
    {
        $archiveTable = $this->getArchiveTableName($tableName);

        if (! Schema::hasTable($archiveTable)) {
            return 0;
        }

        $purgeDays = $this->purgeDays();

        // If purge days is not set and not ignoring retention, return 0
        if (! $ignoreRetention && ($purgeDays === null || $purgeDays <= 0)) {
            return 0;
        }

        $query = DB::table($archiveTable);

        if (! $ignoreRetention) {
            $cutoffDate = now()->subDays($purgeDays);
            $query->where('archived_at', '<', $cutoffDate);
        }

        return $query->count();
    }

    /**
     * Get purge-eligible counts for all configured tables.
     *
     * @param  bool  $ignoreRetention  If true, counts all archived records regardless of age
     * @return array<string, int> Table name => eligible count
     */
    public function getAllPurgeEligibleCounts(bool $ignoreRetention = false): array
    {
        $counts = [];
        $tables = $this->getEnabledTables();

        foreach ($tables as $tableName => $config) {
            $counts[$tableName] = $this->getPurgeEligibleCount($tableName, $ignoreRetention);
        }

        return $counts;
    }

    /**
     * Archive a batch of records, each with its dependants - the rows of its table's `cascade`
     * tables that name it, and theirs in turn - in one transaction per record: the dependants
     * first, deepest first, then the record.
     *
     * Until 2026-12-02 (CORE-REL) a record was deleted from its table before its dependants were
     * looked at (archiveOrphanedChildren() ran after every batch): a dependant whose foreign key
     * refuses the delete (task_checklists.task_id) made its record fail on every run, and one
     * whose key cascades (investigation and event-plan nodes, youtube videos) was hard-deleted by
     * the database and never reached its archive table. A record is now skipped - left where it
     * is, counted as skipped - while a dependant of it is not deleted, a dependant table has no
     * archive table, or a row of another table names it through a foreign key: archiving it
     * would delete, orphan or change that row.
     *
     * @param  Collection<int, \stdClass>  $records
     * @return array{archived: int, failed: int, skipped: int}
     */
    protected function archiveBatch(string $sourceTable, string $archiveTable, Collection $records): array
    {
        $archived = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($records as $record) {
            try {
                $recordId = self::recordIdOf($record);
                // taken by a deletion that can still be restored: it goes with that record
                // (DeletionLedger, 2026-12-06), or comes back with its restore
                if ($held = $this->heldByRestorableDeletion($sourceTable, $recordId)) {
                    $skipped++;
                    Log::info('Archive skipped a record', [
                        'table' => $sourceTable,
                        'record_id' => $recordId,
                        'reason' => $held,
                    ]);

                    continue;
                }
                $plan = $this->dependantPlan($sourceTable, $recordId, [$sourceTable.':'.$recordId => true]);
                if (is_string($plan)) {
                    $skipped++;
                    Log::info('Archive skipped a record', [
                        'table' => $sourceTable,
                        'record_id' => $recordId,
                        'reason' => $plan,
                    ]);

                    continue;
                }

                $archived += \NewSolari\Core\Database\WriteLock::transactionOn(DB::connection(), $sourceTable, 'record_id', function () use ($sourceTable, $archiveTable, $record, $plan): int {
                    foreach ($plan as [$table, $row]) {
                        $this->moveToArchive($table, $this->getArchiveTableName($table), $row);
                    }
                    $this->moveToArchive($sourceTable, $archiveTable, $record);

                    return count($plan) + 1;
                });
            } catch (\Exception $e) {
                // the move rolled back: skipped if a row of it is no longer as the batch read it, else failed
                if ($this->skippedAfterItsMoveThrew($e, $sourceTable, $record)) {
                    $skipped++;
                } else {
                    $failed++;
                }
            }
        }

        return ['archived' => $archived, 'failed' => $failed, 'skipped' => $skipped];
    }

    /**
     * Why a row cannot be archived on its own now: the deletion that took it (DeletionLedger) is a
     * record that is still in its table, so it can still be restored and bring the row back - the
     * row is archived with that record (dependantPlan()), or comes back with it. Null when no
     * deletion holds it, or its taker is gone. Since 2026-12-06 (CORE-RESTORE): until then a
     * cascaded child or a relationship row was archived on its own after the retention period, and
     * a later restore of the record could not bring it back.
     */
    protected function heldByRestorableDeletion(string $table, string $recordId): ?string
    {
        $connection = $this->ledgerConnection();
        $taker = DeletionLedger::takerOf($connection, $table, $recordId);
        if ($taker === null || ! Schema::hasTable($taker[0])) {
            return null;
        }

        return DB::table($taker[0])->where('record_id', $taker[1])->exists()
            ? "the deletion of {$taker[0]}:{$taker[1]} took it, and that record can still be restored"
            : null;
    }

    /**
     * The rows the deletion of this record took (DeletionLedger), as [table, record_id].
     *
     * @return list<array{string, string}>
     */
    protected function ledgerMembers(string $table, string $recordId): array
    {
        return DeletionLedger::takenBy($this->ledgerConnection(), $table, $recordId);
    }

    /** The connection the archive works on (the default one), for the deletion ledger. */
    private function ledgerConnection(): Connection
    {
        return DB::connection();
    }

    /**
     * Copy one row to its archive table as it is now (stillSelected(): read again under the move's
     * lock, still as the batch selected it; record_id as original_record_id, with the archive's
     * metadata; its table's `scrub` columns null: archives keep no credentials) and delete it from its
     * table while it is still a deleted row there; a row that is not throws, so the move rolls back and
     * its record is skipped (skippedAfterItsMoveThrew()). Its deletion-ledger entries go with it.
     */
    private function moveToArchive(string $table, string $archiveTable, \stdClass $row): void
    {
        $data = (array) $this->stillSelected($table, $row);
        $originalRecordId = self::recordIdOf($row);

        unset($data['record_id']);
        foreach ($this->getTableConfig($table)['scrub'] ?? [] as $column) {
            if (array_key_exists($column, $data)) {
                $data[$column] = null;
            }
        }
        $data['original_record_id'] = $originalRecordId;
        $data['archived_at'] = now();
        $data['archived_by'] = 'system-archive-daemon';

        DB::table($archiveTable)->insert($data);

        $deleted = DB::table($table)->where('record_id', $originalRecordId)->where('deleted', true)->delete();
        if ($deleted !== 1) {
            throw new \Illuminate\Database\RecordsNotFoundException("{$table} {$originalRecordId} is no longer a deleted row of its table");
        }
        DeletionLedger::forgetAll($this->ledgerConnection(), $table, $originalRecordId);
    }

    /**
     * The dependants to archive with a record, deepest first, or why it cannot be archived now.
     *
     * @param  array<string, true>  $path  table:record_id of the record and its ancestors (a cycle of cascade config is refused)
     * @return list<array{string, \stdClass}>|string
     */
    protected function dependantPlan(string $table, string $recordId, array $path): array|string
    {
        $plan = [];
        $planned = [];
        $declared = [];

        foreach ($this->getTableConfig($table)['cascade'] ?? [] as $childTable) {
            if (! Schema::hasTable($childTable)) {
                continue;
            }
            $columns = $this->columnsNaming($childTable, $table);
            if ($columns === []) {
                // no column of it names this table: no dependant this service can find (as before)
                continue;
            }
            $declared[$childTable] = $columns;

            $rows = DB::table($childTable)->where(self::naming($columns, $recordId))->orderBy('record_id')->get();
            if ($rows->isEmpty()) {
                continue;
            }
            if (! Schema::hasTable($this->getArchiveTableName($childTable))) {
                return "it has dependants in {$childTable}, which has no archive table";
            }

            foreach ($rows as $row) {
                $childId = self::recordIdOf($row);
                $key = $childTable.':'.$childId;
                if (isset($planned[$key])) {
                    continue;
                }
                if (! self::isDeletedRow($row)) {
                    return "its dependant {$key} is not deleted";
                }
                if (isset($path[$key])) {
                    return "its dependants lead back to {$key}";
                }
                $sub = $this->dependantPlan($childTable, $childId, $path + [$key => true]);
                if (is_string($sub)) {
                    return $sub;
                }
                foreach ($sub as $entry) {
                    $subKey = $entry[0].':'.self::recordIdOf($entry[1]);
                    if (! isset($planned[$subKey])) {
                        $planned[$subKey] = true;
                        $plan[] = $entry;
                    }
                }
                $planned[$key] = true;
                $plan[] = [$childTable, $row];
            }
        }

        // What the record's deletion took (DeletionLedger, 2026-12-06): its cascaded children,
        // relationship rows and shares go to the archive with it, in its transaction - while it is
        // in its table they wait for its restore (heldByRestorableDeletion()). An entry whose row
        // is live or gone holds nothing (it was restored or archived another way).
        foreach ($this->ledgerMembers($table, $recordId) as [$memberTable, $memberId]) {
            $key = $memberTable.':'.$memberId;
            if (isset($planned[$key]) || ! Schema::hasTable($memberTable)) {
                continue;
            }
            $row = DB::table($memberTable)->where('record_id', $memberId)->first();
            if (! $row instanceof \stdClass || ! self::isDeletedRow($row)) {
                continue;
            }
            if (! Schema::hasTable($this->getArchiveTableName($memberTable))) {
                return "its deletion took rows of {$memberTable}, which has no archive table";
            }
            if (isset($path[$key])) {
                return "its dependants lead back to {$key}";
            }
            $sub = $this->dependantPlan($memberTable, $memberId, $path + [$key => true]);
            if (is_string($sub)) {
                return $sub;
            }
            foreach ($sub as $entry) {
                $subKey = $entry[0].':'.self::recordIdOf($entry[1]);
                if (! isset($planned[$subKey])) {
                    $planned[$subKey] = true;
                    $plan[] = $entry;
                }
            }
            $planned[$key] = true;
            $plan[] = [$memberTable, $row];
        }

        // A row of any other table whose foreign key names the record: its delete would be
        // refused, cascade to that row, or null its key (a row archived with it, before it, is
        // none of these)
        $plannedIds = [];
        foreach ($plan as [$plannedTable, $plannedRow]) {
            $plannedIds[$plannedTable][] = self::recordIdOf($plannedRow);
        }
        foreach ($this->foreignKeysTo($table) as [$otherTable, $column]) {
            if (in_array($column, $declared[$otherTable] ?? [], true)) {
                continue;
            }
            $query = DB::table($otherTable)->where($column, $recordId);
            if ($otherTable === $table) {
                $query->where('record_id', '!=', $recordId);
            }
            if (isset($plannedIds[$otherTable])) {
                $query->whereNotIn('record_id', $plannedIds[$otherTable]);
            }
            if ($query->exists()) {
                return "{$otherTable}.{$column} names it";
            }
        }

        return $plan;
    }

    /**
     * The columns of $childTable that name a $parentTable record: its single-column foreign keys to
     * $parentTable.record_id, and the {singular_parent}_id column of the naming convention.
     *
     * @return list<string>
     */
    private function columnsNaming(string $childTable, string $parentTable): array
    {
        $columns = [];
        foreach ($this->foreignKeysTo($parentTable) as [$table, $column]) {
            if ($table === $childTable) {
                $columns[] = $column;
            }
        }
        $conventional = $this->getParentForeignKey($parentTable);
        if (! in_array($conventional, $columns, true) && Schema::hasColumn($childTable, $conventional)) {
            $columns[] = $conventional;
        }

        return $columns;
    }

    /**
     * @param  array<int, string>  $columns  columnsNaming()'s (or those of them a table has), never empty: the clause is
     *                                       "any of them is $recordId"
     * @return \Closure(\Illuminate\Database\Query\Builder): void
     */
    private static function naming(array $columns, string $recordId): \Closure
    {
        return function (\Illuminate\Database\Query\Builder $q) use ($columns, $recordId): void {
            foreach ($columns as $column) {
                $q->orWhere($column, $recordId);
            }
        };
    }

    /** @var array<string, list<array{string, string}>>|null table => [referencing table, column] */
    private ?array $foreignKeys = null;

    /**
     * Every single-column foreign key to $table.record_id, as [referencing table, column] (read
     * from the schema once per service instance).
     *
     * @return list<array{string, string}>
     */
    private function foreignKeysTo(string $table): array
    {
        if ($this->foreignKeys === null) {
            $this->foreignKeys = [];
            // this connection's schema only (MySQL lists every database's tables without one)
            foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $info) {
                $name = $info['name'];
                // each key: name, columns (a list), foreign_schema, foreign_table, foreign_columns
                // (a list), on_update, on_delete - the schema builder types it as a plain array
                foreach (Schema::getForeignKeys($info['schema_qualified_name']) as $key) {
                    $columns = is_array($key) ? ($key['columns'] ?? null) : null;
                    $foreignTable = is_array($key) ? ($key['foreign_table'] ?? null) : null;
                    $foreignColumns = is_array($key) ? ($key['foreign_columns'] ?? null) : null;
                    if (is_array($columns) && count($columns) === 1 && is_string($columns[0] ?? null)
                        && is_string($foreignTable) && $foreignColumns === ['record_id']) {
                        $this->foreignKeys[$foreignTable][] = [$name, $columns[0]];
                    }
                }
            }
        }

        return $this->foreignKeys[$table] ?? [];
    }

    /** A row's record_id (every archived table's key is a string record_id). */
    private static function recordIdOf(mixed $row): string
    {
        $id = $row instanceof \stdClass ? ($row->record_id ?? null) : null;
        if (! is_string($id)) {
            throw new \UnexpectedValueException('A row to archive has no string record_id');
        }

        return $id;
    }

    /** Whether a raw row's boolean 'deleted' column is set (true, 1 or '1', as the driver returns it). */
    private static function isDeletedRow(\stdClass $row): bool
    {
        $deleted = $row->deleted ?? null;

        return $deleted === true || $deleted === 1 || $deleted === '1';
    }

    /**
     * Archive orphaned child records (children whose parents have been archived).
     *
     * @return array{archived: int, failed: int, skipped: int}
     */
    protected function archiveOrphanedChildren(string $childTable, string $parentTable, ?string $partitionId): array
    {
        $archived = 0;
        $failed = 0;
        $skipped = 0;

        // Skip if child table doesn't exist or isn't configured
        if (! Schema::hasTable($childTable)) {
            return ['archived' => $archived, 'failed' => $failed, 'skipped' => $skipped];
        }

        $childArchiveTable = $this->getArchiveTableName($childTable);
        if (! Schema::hasTable($childArchiveTable)) {
            return ['archived' => $archived, 'failed' => $failed, 'skipped' => $skipped];
        }

        // Get the foreign key column name (convention: {singular_parent}_id)
        $parentFk = $this->getParentForeignKey($parentTable);

        // Check if child table has this foreign key, and the partition_id a partition-limited
        // run filters on (see unarchivableReason())
        if (! Schema::hasColumn($childTable, $parentFk)
            || ($partitionId && ! Schema::hasColumn($childTable, 'partition_id'))) {
            return ['archived' => $archived, 'failed' => $failed, 'skipped' => $skipped];
        }

        $batchSize = Config::integer('archive.batch_size', 500);
        $chunkDelayMs = Config::integer('archive.chunk_delay_ms', 100);

        // Find child records where parent no longer exists in main table, in record_id order
        // after the last batch (a failed or skipped orphan stays: see archiveTable())
        $after = null;
        while (true) {
            $query = DB::table($childTable)
                ->whereNotExists(function ($q) use ($parentTable, $childTable, $parentFk) {
                    $q->select(DB::raw(1))
                        ->from($parentTable)
                        ->whereColumn("{$parentTable}.record_id", '=', "{$childTable}.{$parentFk}");
                })
                ->where("{$childTable}.deleted", true);

            if ($partitionId) {
                $query->where("{$childTable}.partition_id", $partitionId);
            }

            if ($after !== null) {
                $query->where("{$childTable}.record_id", '>', $after);
            }

            $orphans = $query->orderBy("{$childTable}.record_id")->limit($batchSize)->get();

            if ($orphans->isEmpty()) {
                break;
            }
            $after = self::recordIdOf($orphans->last());

            $batchResult = $this->archiveOrphanBatch($childTable, $parentTable, $parentFk, $childArchiveTable, $orphans);
            $archived += $batchResult['archived'];
            $failed += $batchResult['failed'];
            $skipped += $batchResult['skipped'];

            if ($chunkDelayMs > 0) {
                usleep($chunkDelayMs * 1000);
            }
        }

        return ['archived' => $archived, 'failed' => $failed, 'skipped' => $skipped];
    }

    /** The columns that name a row's user: its creator, or the user it is about (a membership's). */
    private const USER_COLUMNS = ['created_by', 'user_id'];

    /** The columns that name who made, changed or deleted a row (gdprKeepShared()). */
    private const AUDIT_COLUMNS = ['created_by', 'updated_by', 'deleted_by'];

    /**
     * Every table's references to who changed, deleted or archived a row (an archive table's archived_by), emptied
     * by a user's purge (column => companions).
     */
    private const AUDIT_REFERENCES = ['updated_by' => [], 'deleted_by' => [], 'archived_by' => []];

    /**
     * What a record's GDPR purge deletes before the record itself, counted (C-GDPR, 2026-12-22; BACKLOG "MEDIUM
     * (REVIEW-CORE2 MEDIUM-1"): its dependant tables' rows (archive.tables.<table>.cascade, found by
     * columnsNaming(), and .purge_with, by the columns given: rows that are the record's own but no archive's,
     * such as an account's memberships and tokens), each with its own dependants in turn (gdprPurgeCascade());
     * then the rows of others that name it lose the reference (.unlink: gdprUnlink()), and the links that name it
     * go (gdprPurgeLinks()). Until C-GDPR the purge went one level down, so a seat plan's tables and guests stayed
     * in their archives (or went by ON DELETE CASCADE, uncounted) while it answered success.
     *
     * With $onlyUser, a kept record's (gdprKeepShared()): only that user's rows of its dependant tables go, each
     * with all of its own dependants; the record stays, so the rows naming it and its links stay.
     *
     * @param  array<string, array<array-key, string>>  $path  the rows above it, by table (record_id => record_id); the
     *                                                     record is added here, gdprPurgeCascade() looks a row up
     */
    private function gdprPurgeDependants(string $table, string $recordId, array $path = [], ?string $onlyUser = null): int
    {
        $path[$table][$recordId] = $recordId;
        $config = $this->getTableConfig($table);
        $children = [];
        foreach ($config['cascade'] ?? [] as $childTable) {
            $children[] = [$childTable, null];
        }
        foreach ($config['purge_with'] ?? [] as $childTable => $columns) {
            $children[] = [$childTable, $columns];
        }
        $deleted = 0;
        foreach ($children as [$childTable, $columns]) {
            $deleted += $this->gdprPurgeCascade($childTable, $table, $recordId, $path, $columns, $onlyUser);
        }
        if ($onlyUser !== null) {
            return $deleted;
        }
        foreach ($config['unlink'] ?? [] as $otherTable => $columns) {
            $this->gdprUnlink($otherTable, $columns, $recordId);
        }

        return $deleted + $this->gdprPurgeLinks($table, $recordId);
    }

    /**
     * GDPR cascade deletion for one dependant table of a record: the rows of $childTable that name it in $columns
     * (a purge_with entry's) or in a column columnsNaming() finds (a foreign key to it, or <singular>_id; until
     * 2026-12-21 the naming rule alone, which missed people's person_id, chat rooms' room_id, prompt chains'
     * chain_id and the like, whose keys refused the purge: W8A CORE-GDPR), live and archived: the archived
     * children of a live or archived record (a child archive that has the column) and the archive copies of the
     * live ones. Each such row's own dependants go first (gdprPurgeDependants()), a row already on $path excepted:
     * a cycle of cascade config ends at the row it met on the way down. With $onlyUser, only that user's rows
     * (gdprOwnRows()); with $where, only the rows, live and archived, whose columns hold those values (a user's
     * rows of archive.gdpr.user_rows_of_type: target_type 'user').
     *
     * @param  array<string, array<array-key, string>>  $path  the record and the rows above it (gdprPurgeDependants())
     * @param  list<string>|null  $columns  the columns that name the record (null: columnsNaming()'s)
     * @param  array<string, string>  $where  column => value
     */
    private function gdprPurgeCascade(string $childTable, string $parentTable, string $parentRecordId, array $path, ?array $columns = null, ?string $onlyUser = null, array $where = []): int
    {
        // none for a child table that is not on the database (no key is from it, it has no column)
        $columns ??= $this->columnsNaming($childTable, $parentTable);
        if ($columns === [] || ! Schema::hasTable($childTable)) {
            return 0;
        }
        $childArchiveTable = $this->getArchiveTableName($childTable);
        $archiveColumns = self::columnsOf($childArchiveTable, $columns);
        $keyed = Schema::hasColumn($childTable, 'record_id');
        $live = fn (): Builder => self::gdprOwnRows(DB::table($childTable)->where(self::naming($columns, $parentRecordId))->where($where), $childTable, $onlyUser);
        $archived = fn (): Builder => self::gdprOwnRows(DB::table($childArchiveTable)->where(self::naming($archiveColumns, $parentRecordId))->where($where), $childArchiveTable, $onlyUser);

        if ($childTable === 'notifications') {
            return $this->gdprPurgeNotifications($live(), $path);
        }

        $childIds = [];
        foreach ([...($keyed ? $live()->pluck('record_id')->all() : []), ...($archiveColumns !== [] ? $archived()->pluck('original_record_id')->all() : [])] as $childId) {
            if (is_string($childId)) {
                $childIds[] = $childId;
            }
        }
        $deleted = 0;
        foreach ($childIds as $childId) {
            if (! isset($path[$childTable][$childId])) {
                $deleted += $this->gdprPurgeDependants($childTable, $childId, $path);
            }
        }

        if ($keyed && Schema::hasTable($childArchiveTable)) {
            $deleted += DB::table($childArchiveTable)->whereIn('original_record_id', $live()->select('record_id'))->delete();
        }
        if ($archiveColumns !== []) {
            $deleted += $archived()->delete();
        }

        return $deleted + $live()->delete();
    }

    /**
     * gdprPurgeCascade() for notifications, which no archive holds. They are read without a lock and deleted by their
     * keys: a ticket's are found by source_id, which has no index, and a DELETE by it locked every notification and
     * every gap until the whole erasure committed (batch E, REVIEW M2). One that changes in between (read, dismissed) is
     * deleted as it is then; one written in between stays (docs/DEPLOYMENT.md, what an erasure does not reach).
     *
     * The unread counts kept of them become stale: whoever asks next gets a recount (NotificationCount::isFresh(), its
     * STALE; NC-03: no count is served after a change it does not reflect). Each count's row is taken before any of its
     * user's notifications, and held to the commit, as NotificationCenterService::recounting() takes it: that one then
     * reads the user's notifications with a lock, so deleting first would have each wait for the other. It holds one
     * count, and this purge no notification of a user whose count it has not taken.
     *
     * @param  array<string, array<array-key, string>>  $path  the rows above them (gdprPurgeDependants())
     */
    private function gdprPurgeNotifications(Builder $notifications, array $path): int
    {
        $ids = [];
        $readers = [];
        foreach ($notifications->get(['record_id', 'partition_id', 'user_id']) as $row) {
            $ids[] = self::recordIdOf($row);
            unset($row->record_id);
            $readers[json_encode($row, JSON_THROW_ON_ERROR)] = get_object_vars($row);
        }
        foreach ($readers as $reader) {
            DB::table('notification_counts')->where($reader)->update(['stale_at' => '2000-01-01 00:00:00']);
        }
        $deleted = 0;
        foreach ($ids as $id) {
            $deleted += $this->gdprPurgeDependants('notifications', $id, $path);
        }
        foreach (array_chunk($ids, 500) as $some) {
            $deleted += DB::table('notifications')->whereIn('record_id', $some)->delete();
        }

        return $deleted;
    }

    /**
     * $query limited to $onlyUser's rows of $table: those whose creator or user (USER_COLUMNS, the ones $table
     * has) names the user, none when it has neither; $query itself without a user.
     */
    private static function gdprOwnRows(Builder $query, string $table, ?string $onlyUser): Builder
    {
        if ($onlyUser === null) {
            return $query;
        }
        $users = self::columnsOf($table, self::USER_COLUMNS);
        if ($users === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $q) use ($users, $onlyUser): void {
            foreach ($users as $column) {
                $q->orWhere($column, $onlyUser);
            }
        });
    }

    /**
     * Those of $columns that $table has (none of a table not on the database). A query must not name another: on
     * SQLite a double-quoted name that is no column is a string, so a condition on it is silently false.
     *
     * @param  array<int, string>  $columns
     * @return array<int, string>
     */
    private static function columnsOf(string $table, array $columns): array
    {
        return array_filter($columns, fn (string $column): bool => Schema::hasColumn($table, $column));
    }

    /**
     * The rows of $table, and of its archive, that name the purged record in $columns lose the reference
     * (archive.tables.<table>.unlink: rows of others that keep their data, such as another user's fork of a
     * purged prompt: prompts.forked_from, a restrict key, refused every purge of a forked prompt until C-GDPR).
     *
     * @param  list<string>  $columns
     */
    private function gdprUnlink(string $table, array $columns, string $recordId): void
    {
        foreach ([$table, $this->getArchiveTableName($table)] as $name) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($name, $column)) {
                    DB::table($name)->where($column, $recordId)->update([$column => null]);
                }
            }
        }
    }

    /**
     * The links that name a purged row, deleted and counted (W8A CORE-GDPR b, C-GDPR 2026-12-22): the
     * entity_relationships rows (either end) and record_shares rows, live and archived, whose type names the row's
     * table (morphTypesOf()) and whose id is its record_id. Those tables are polymorphic, with no foreign key, so
     * no cascade could reach them: a purged person's or task's relationships and shares stayed.
     */
    private function gdprPurgeLinks(string $table, string $recordId): int
    {
        $types = $this->morphTypesOf($table);
        if ($types === []) {
            return 0;
        }
        $deleted = 0;
        foreach ($this->morphTypes['links'] ?? [] as $links => $ends) {
            $deleted += DB::table($links)->where(function (Builder $q) use ($ends, $types, $recordId): void {
                foreach ($ends as [$typeColumn, $idColumn]) {
                    $q->orWhere(fn (Builder $end): Builder => $end->whereIn($typeColumn, $types)->where($idColumn, $recordId));
                }
            })->delete();
        }

        return $deleted;
    }

    /**
     * The link tables: each end's type and id columns.
     *
     * @var array<string, list<array{string, string}>>
     */
    private const LINKS = [
        'entity_relationships' => [['source_type', 'source_id'], ['target_type', 'target_id']],
        'record_shares' => [['shareable_type', 'shareable_id']],
    ];

    /**
     * Read once per purge (gdprPurge(), gdprPurgeByUser() reset it), or per run of purges (purgingMany()): the link
     * tables on the database (LINKS, and their archives) with their ends, and the types they store, by the table
     * each names.
     *
     * @var array{links: array<string, list<array{string, string}>>, types: array<string, list<string>>}|null
     */
    private ?array $morphTypes = null;

    /** Whether purgingMany() runs: its purges share $morphTypes. */
    private bool $oneRun = false;

    /**
     * Run $purges, many gdprPurge() of one account's records, with the link tables' types read once, before the first
     * (batch E, 2026-12-22): each purge read them again, two scans of entity_relationships and one of each other link
     * column, under the record's lock (600 receipts beside 60,000 links: 115 s). They are forgotten when the run ends,
     * by a throw too, so a queue worker's next purge reads its own. A type stored for the first time while the run goes
     * on is not known to it: only a link of a kind no row had before, to a record of the account being erased.
     *
     * @template T
     *
     * @param  \Closure(): T  $purges
     * @return T
     */
    public function purgingMany(\Closure $purges): mixed
    {
        $this->morphTypes = null;
        $this->morphTypesOf('');
        $this->oneRun = true;
        try {
            return $purges();
        } finally {
            $this->oneRun = false;
            $this->morphTypes = null;
        }
    }

    /**
     * The types under which the link tables store a row of $table: each type stored there that names $table - a
     * registered entity type (entity_type_registry, which HasUnifiedRelationships::getEntityType() prefers), a
     * morph-map alias ('person' and 'people' for Person), or a model class's name (a model in no morph map).
     *
     * @return list<string>
     */
    private function morphTypesOf(string $table): array
    {
        if ($this->morphTypes === null) {
            $registry = Schema::hasTable('entity_type_registry') ? DB::table('entity_type_registry')->pluck('table_name', 'type_key')->all() : [];
            $links = [];
            $types = [];
            foreach (self::LINKS as $linkTable => $ends) {
                foreach ([$linkTable, $this->getArchiveTableName($linkTable)] as $name) {
                    if (Schema::hasTable($name)) {
                        $links[$name] = $ends;
                        foreach ($ends as [$typeColumn]) {
                            $types = self::withStoredTypes($types, DB::table($name)->distinct()->pluck($typeColumn)->all(), $registry);
                        }
                    }
                }
            }
            $this->morphTypes = ['links' => $links, 'types' => $types];
        }

        return $this->morphTypes['types'][$table] ?? [];
    }

    /**
     * $types with each of $stored (the distinct values of a link table's type column) that names a table added
     * under that table: a registered type's table, else its model's (tableOfType()); a type of no table is left
     * out. (A type stored in two columns is listed twice: the purge's whereIn() is the same.)
     *
     * @param  array<string, list<string>>  $types
     * @param  array<mixed>  $stored
     * @param  array<mixed>  $registry  entity_type_registry's table_name by type_key
     * @return array<string, list<string>>
     */
    private static function withStoredTypes(array $types, array $stored, array $registry): array
    {
        foreach ($stored as $type) {
            if (is_string($type)) {
                $named = $registry[$type] ?? self::tableOfType($type);
                if (is_string($named)) {
                    $types[$named][] = $type;
                }
            }
        }

        return $types;
    }

    /**
     * The table of the model a stored morph type names (the morph map's class, or the type itself as a class
     * name), or null: no model. A type that is no class name is never autoloaded (the routes store a type the
     * morph map does not know as it was sent: HasUnifiedRelationships::storedEntityType()); PHP 8.3 itself keeps
     * a name with a '.' or a '/' from the autoloaders, not one with a leading digit, a trailing backslash or a
     * non-ASCII byte.
     */
    private static function tableOfType(string $type): ?string
    {
        $class = Relation::getMorphedModel($type) ?? $type;
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $class) !== 1 || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        return (new $class)->getTable();
    }

    /**
     * The user's records of $table that another user takes part in, kept by the user's purge (the owner,
     * 2026-12-21: "Erasing a rooms creator should anonymize those rooms"; BACKLOG "DECIDED (owner"): a row of a
     * table archive.tables.<table>.shared_through names (chat_rooms: chat_room_members), live or archived, names
     * the record with another user as its creator or user (USER_COLUMNS). Each is anonymized: its created_by,
     * updated_by and deleted_by (AUDIT_COLUMNS), live and archived, that name the user are null, or ERASED_USER
     * where the column is NOT NULL. A record only the user takes part in is not kept: it goes with everything in it.
     * Kept the same way: every record of a table whose archive.tables.<table>.kept is true (broadcasts, login
     * banners, settings: system content others see) and one with a flag column of `kept` set (a system or public
     * tag), live or archived (C-GDPR round 3, the coordinator's ruling after the owner's rule for rooms; until then
     * an admin's erasure deleted them).
     *
     * @param  list<string>  $recordIds  the user's records of $table, live and archived
     * @return list<string> the kept ones
     */
    private function gdprKeepShared(string $table, array $recordIds, string $userId): array
    {
        $config = $this->getTableConfig($table);
        $through = $config['shared_through'] ?? [];
        $keep = $config['kept'] ?? [];
        $kept = [];
        foreach ($recordIds as $recordId) {
            if ($keep === true || $this->flagged($table, $keep, $recordId) || $this->takenPartInByAnother($table, $through, $recordId, $userId)) {
                foreach ([$table => 'record_id', $this->getArchiveTableName($table) => 'original_record_id'] as $name => $key) {
                    foreach (Schema::getColumns($name) as $column) {
                        if (in_array($column['name'], self::AUDIT_COLUMNS, true)) {
                            DB::table($name)->where($key, $recordId)->where($column['name'], $userId)
                                ->update([$column['name'] => $column['nullable'] ? null : self::ERASED_USER]);
                        }
                    }
                }
                $kept[] = $recordId;
            }
        }

        return $kept;
    }

    /**
     * Whether $table's record $recordId, live or archived, has one of the $flags columns set (those the table has).
     *
     * @param  list<string>  $flags
     */
    private function flagged(string $table, array $flags, string $recordId): bool
    {
        foreach ([$table => 'record_id', $this->getArchiveTableName($table) => 'original_record_id'] as $name => $key) {
            $set = self::columnsOf($name, $flags);
            if ($set !== [] && DB::table($name)->where($key, $recordId)->where(function (Builder $q) use ($set): void {
                foreach ($set as $flag) {
                    $q->orWhere($flag, true);
                }
            })->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a row of one of the $through tables (or of its archive) names $table's record $recordId with a creator
     * or user other than $userId.
     *
     * @param  list<string>  $through
     */
    private function takenPartInByAnother(string $table, array $through, string $recordId, string $userId): bool
    {
        foreach ($through as $members) {
            $columns = $this->columnsNaming($members, $table);
            foreach ([$members, $this->getArchiveTableName($members)] as $name) {
                $naming = self::columnsOf($name, $columns);
                $users = self::columnsOf($name, self::USER_COLUMNS);
                if ($naming !== [] && $users !== [] && DB::table($name)->where(self::naming($naming, $recordId))
                    ->where(function (Builder $q) use ($users, $userId): void {
                        foreach ($users as $column) {
                            $q->orWhere($column, '!=', $userId);
                        }
                    })->exists()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * archive.gdpr's decisions for a user's purge beyond the user's records (C-GDPR round 2; config/archive.php):
     * user_rows (table => columns), user_refs (table => column => companions), elsewhere (groups of a reason and
     * table => columns) and user_rows_of_type (table => column => type column => type; C-GDPR round 3), each none
     * when not given. Our own config: an entry of the wrong shape is a MalformedDataException naming it.
     *
     * @return array{array<string, list<string>>, array<string, array<string, list<string>>>, list<array{string, array<string, list<string>>}>, array<string, array<string, array<string, string>>>}
     */
    private static function gdprUserDecisions(): array
    {
        $gdpr = ArrayShape::asObject(Config::array('archive.gdpr', []), path: 'archive.gdpr');
        $refs = [];
        $map = array_key_exists('user_refs', $gdpr) ? ArrayShape::object($gdpr, 'user_refs') : [];
        foreach (array_keys($map) as $table) {
            $refs[$table] = self::columnMap($map, $table);
        }
        $elsewhere = [];
        foreach (array_key_exists('elsewhere', $gdpr) ? ArrayShape::objectList($gdpr, 'elsewhere') : [] as $group) {
            $elsewhere[] = [ArrayShape::string($group, 'reason'), self::columnMap($group, 'tables')];
        }
        $typed = [];
        $map = array_key_exists('user_rows_of_type', $gdpr) ? ArrayShape::object($gdpr, 'user_rows_of_type') : [];
        foreach (array_keys($map) as $table) {
            $byColumn = ArrayShape::object($map, $table);
            foreach (array_keys($byColumn) as $column) {
                $types = ArrayShape::object($byColumn, $column);
                foreach (array_keys($types) as $typeColumn) {
                    $typed[$table][$column][$typeColumn] = ArrayShape::string($types, $typeColumn);
                }
            }
        }

        return [self::columnMap($gdpr, 'user_rows'), $refs, $elsewhere, $typed];
    }

    /**
     * The rows of $table whose $columns name the user keep their data and lose the reference: the column NULL, or
     * ERASED_USER where it is NOT NULL, and its companions (the name copied beside it) NULL.
     *
     * @param  array<string, list<string>>  $columns  column => companions
     */
    private function gdprAnonymize(string $table, array $columns, string $userId): void
    {
        foreach (Schema::getColumns($table) as $column) {
            $companions = $columns[$column['name']] ?? null;
            if ($companions !== null) {
                DB::table($table)->where($column['name'], $userId)
                    ->update([$column['name'] => $column['nullable'] ? null : self::ERASED_USER] + array_fill_keys($companions, null));
            }
        }
    }

    /**
     * The tables this purge does not reach (archive.gdpr.elsewhere) that still hold rows naming the user, live or
     * archived, by any of the columns given: each with those rows and the reason.
     *
     * @param  list<array{string, array<string, list<string>>}>  $elsewhere
     * @return array<string, array{int, string}>
     */
    private function gdprRemaining(array $elsewhere, string $userId): array
    {
        $remaining = [];
        foreach ($elsewhere as [$reason, $tables]) {
            foreach ($tables as $table => $columns) {
                $rows = 0;
                foreach ([$table, $this->getArchiveTableName($table)] as $name) {
                    $naming = self::columnsOf($name, $columns);
                    if ($naming !== []) {
                        $rows += DB::table($name)->where(self::naming($naming, $userId))->count();
                    }
                }
                if ($rows > 0) {
                    $remaining[$table] = [$rows, $reason];
                }
            }
        }

        return $remaining;
    }

    /**
     * Get the archive table name for a source table.
     */
    protected function getArchiveTableName(string $sourceTable): string
    {
        return $sourceTable.'_archive';
    }

    /**
     * The naming convention's column for a parent: its table's English singular and _id (tasks: task_id,
     * entities: entity_id, addresses: address_id, people: person_id; Str::singular since C-GDPR, 2026-12-22:
     * until then every trailing s was trimmed, addresses: addresse_id; BACKLOG "LOW, latent (W8A CORE-GDPR").
     */
    protected function getParentForeignKey(string $parentTable): string
    {
        return Str::singular($parentTable).'_id';
    }

    /**
     * Why a configured table cannot be archived, or null if it can.
     *
     * config/archive.php is static while schemas move on: it still listed tables a migration
     * dropped (note_tags, blocknote_tags, investigation_tags) and chat_room_members, which has
     * no updated_at. Querying those threw, aborting archive:records for every other table.
     * Without updated_at the retention period cannot be applied, so the table is skipped
     * rather than having all its deleted rows archived regardless of age.
     */
    protected function unarchivableReason(string $tableName, bool $ignoreRetention, ?string $partitionId = null): ?string
    {
        if (! Schema::hasTable($tableName)) {
            return "Table '{$tableName}' does not exist";
        }
        if (! Schema::hasColumn($tableName, 'deleted')) {
            return "Table '{$tableName}' has no 'deleted' column";
        }
        if (! $ignoreRetention && ! Schema::hasColumn($tableName, 'updated_at')) {
            return "Table '{$tableName}' has no 'updated_at' column to apply the retention period to";
        }
        // A run limited to one partition (--partition) can't tell which of these rows are that
        // partition's: identity_partitions has no partition_id. Filtering on it anyway was MySQL
        // ERROR 1054, which aborted `archive:records --partition` for every table (SQLite
        // compared the string 'partition_id' and matched nothing).
        if ($partitionId !== null && $partitionId !== '' && ! Schema::hasColumn($tableName, 'partition_id')) {
            return "Table '{$tableName}' has no 'partition_id' column: skipped in a run limited to one partition";
        }

        return null;
    }

    /**
     * Get configuration for a specific table.
     *
     * @return TableConfig|null
     */
    protected function getTableConfig(string $tableName): ?array
    {
        return $this->configuredTables()[$tableName] ?? null;
    }

    /**
     * Get all enabled tables.
     *
     * @return array<string, TableConfig>
     */
    protected function getEnabledTables(): array
    {
        return array_filter($this->configuredTables(), fn (array $config) => $config['enabled']);
    }

    /**
     * archive.tables, every entry read with its defaults (priority 99, enabled, no cascade, nothing
     * scrubbed, nothing purged with it or unlinked, shared through nothing, purged, none kept). Our own config: an entry of the wrong shape is a MalformedDataException naming it
     * (a logged 500).
     *
     * @return array<string, TableConfig>
     */
    private function configuredTables(): array
    {
        $tables = Config::array('archive.tables', []);
        $configured = [];
        foreach (array_keys($tables) as $table) {
            $entry = ArrayShape::object($tables, $table);
            $configured[(string) $table] = [
                'priority' => ArrayShape::intOrNull($entry, 'priority') ?? 99,
                'enabled' => ArrayShape::boolOrNull($entry, 'enabled') ?? true,
                'cascade' => array_key_exists('cascade', $entry) ? ArrayShape::stringList($entry, 'cascade') : [],
                'scrub' => array_key_exists('scrub', $entry) ? ArrayShape::stringList($entry, 'scrub') : [],
                'retention_days' => ArrayShape::intOrNull($entry, 'retention_days'),
                'purge_with' => self::columnMap($entry, 'purge_with'),
                'unlink' => self::columnMap($entry, 'unlink'),
                'shared_through' => array_key_exists('shared_through', $entry) ? ArrayShape::stringList($entry, 'shared_through') : [],
                'refuse_purge' => ArrayShape::stringOrNull($entry, 'refuse_purge'),
                'kept' => ($entry['kept'] ?? null) === true ?: (array_key_exists('kept', $entry) ? ArrayShape::stringList($entry, 'kept') : []),
            ];
        }

        return $configured;
    }

    /**
     * An entry's table => columns map (purge_with, unlink); none when it has no such key.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, list<string>>
     */
    private static function columnMap(array $entry, string $key): array
    {
        $map = array_key_exists($key, $entry) ? ArrayShape::object($entry, $key) : [];
        $columns = [];
        foreach (array_keys($map) as $table) {
            $columns[$table] = ArrayShape::stringList($map, $table);
        }

        return $columns;
    }

    /**
     * Whole days a deleted row of this table stays before archive:records moves it: the table's own
     * `retention_days` (archive.tables.<table>.retention_days) when set, else the global
     * archive.retention_days. Since 2026-12-06 (YT-2's finding, the owner's answer for finished
     * YouTube imports: 90 days; CORE-RESTORE, coverage/core.md CORE-54): until then only the global
     * value was read, so a table's own period was ignored.
     */
    private function retentionDays(string $tableName): int
    {
        return $this->getTableConfig($tableName)['retention_days'] ?? Config::integer('archive.retention_days', 30);
    }

    /**
     * The whole days a deleted row of $tableName stays in its table before archive:records may move
     * it out (retentionDays(), the same setting), or null when archive:records never moves it: the
     * archive is off (archive.enabled, which ArchiveDeletedRecordsCommand reads) or the table is not
     * configured for it, or disabled. "Recently deleted" (core's Deletion\RecentlyDeleted, TRASH-6;
     * the owner's answer 6, 2026-12-06) shows a deleted record until the archive moves it: this is
     * when that may happen, read from the archive's own setting, not a copy.
     */
    public function keptDays(string $tableName): ?int
    {
        if (! Config::boolean('archive.enabled', true)) {
            return null;
        }
        $config = $this->getTableConfig($tableName);
        if ($config === null || ! $config['enabled']) {
            return null;
        }

        return $this->retentionDays($tableName);
    }

    /**
     * archive.archive_purge_days: whole days, or null (purging disabled).
     */
    private function purgeDays(): ?int
    {
        $days = config('archive.archive_purge_days');
        if ($days !== null && ! is_int($days)) {
            throw new \InvalidArgumentException('Configuration value for key [archive.archive_purge_days] must be an integer or null.');
        }

        return $days;
    }

    /**
     * The log channel of the archive operations (archive.logging.channel).
     */
    private function logChannel(): string
    {
        return Config::string('archive.logging.channel', 'single');
    }

    /**
     * Log archive operation.
     */
    protected function logArchiveOperation(string $table, ?string $partitionId, int $archived, int $failed): void
    {
        if (! config('archive.logging.enabled', true)) {
            return;
        }

        Log::channel($this->logChannel())->info('Archive operation completed', [
            'table' => $table,
            'partition_id' => $partitionId,
            'archived' => $archived,
            'failed' => $failed,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Log GDPR purge operation.
     */
    protected function logGdprPurge(string $table, string $recordId, int $mainDeleted, int $archiveDeleted, int $cascadeDeleted): void
    {
        Log::channel($this->logChannel())->info('GDPR purge completed', [
            'operation' => 'gdpr_purge',
            'table' => $table,
            'record_id' => $recordId,
            'main_deleted' => $mainDeleted,
            'archive_deleted' => $archiveDeleted,
            'cascade_deleted' => $cascadeDeleted,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Log GDPR purge by user operation.
     */
    protected function logGdprPurgeByUser(string $userId, int $mainDeleted, int $archiveDeleted): void
    {
        Log::channel($this->logChannel())->info('GDPR purge by user completed', [
            'operation' => 'gdpr_purge_by_user',
            'user_id' => $userId,
            'main_deleted' => $mainDeleted,
            'archive_deleted' => $archiveDeleted,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Log archive purge operation.
     */
    protected function logPurgeOperation(string $table, int $purged, int $failed): void
    {
        if (! config('archive.logging.enabled', true)) {
            return;
        }

        Log::channel($this->logChannel())->log($failed > 0 ? 'warning' : 'info', 'Archive purge operation completed', [
            'operation' => 'archive_purge',
            'table' => $table,
            'purged' => $purged,
            'failed' => $failed,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * After a record's move to the archive threw (its transaction rolled back: nothing of it was
     * copied or deleted), whether the record counts as skipped rather than failed: a row of the move
     * was no longer as the batch read it (a RecordsNotFoundException of stillSelected() or of
     * moveToArchive()'s delete): restored, deleted again, moved, or archived since. It stays where it
     * is, as any skipped record, and the batch goes on; anything else is a failure, as before. Logged.
     *
     * Since 2026-12-20 (REVIEW-SCORE2 L3, the coordinator's ruling): archiveTable() reads its batch
     * outside any transaction and moveToArchive()'s delete named record_id only, so a record restored
     * between the batch read and its move was archived anyway (its live row deleted, the batch's copy
     * archived), and a row another run had archived counted as a failure. coverage/core.md CORE-97.
     */
    private function skippedAfterItsMoveThrew(\Exception $e, string $sourceTable, \stdClass $record): bool
    {
        if ($e instanceof \Illuminate\Database\RecordsNotFoundException) {
            Log::info('Archive skipped a record', [
                'table' => $sourceTable,
                'record_id' => $record->record_id ?? 'unknown',
                'reason' => $e->getMessage(),
            ]);

            return true;
        }
        Log::warning('Failed to archive record', [
            'table' => $sourceTable,
            'record_id' => $record->record_id ?? 'unknown',
            'error' => $e->getMessage(),
        ]);

        return false;
    }

    /**
     * The row as it is now, read again inside its move's transaction (after the write lock, the
     * transaction's first statement): by record_id, still deleted, in the partition it was read in,
     * still past its table's retention (updated_at, as the batch's select) if it was when read, and -
     * moved as an orphan (archiveOrphanBatch()) - with its parent still gone; locked for update (MySQL;
     * SQLite's grammar emits no lock clause, and the write lock is held). The archive copies this row,
     * not the batch's copy. None such: a RecordsNotFoundException, so the record is skipped.
     *
     * The run's own flags (ignoreRetention, the partition it is limited to) are archiveTable()'s and
     * are not passed to archiveBatch(), so the conditions come from the row as the batch read it:
     * for a run that keeps retention and names a partition they are the batch's own; for any other
     * run they are stricter (a row read past retention and deleted again since waits for its new
     * retention even under --ignore-retention; a row moved to another partition since waits too).
     *
     * Since 2026-12-20 (REVIEW-SCORE2 round 5, the coordinator's ruling (c); coverage/core.md
     * CORE-97): until then only moveToArchive()'s delete checked the row again (`deleted`): a record
     * restored, edited and deleted again after the batch read was archived with the batch's stale
     * copy, an edit made after the read was lost, and retention and partition were not checked again.
     */
    private function stillSelected(string $table, \stdClass $read): \stdClass
    {
        $recordId = self::recordIdOf($read);
        $query = DB::table($table)->where('record_id', $recordId)->where('deleted', true);
        if (property_exists($read, 'partition_id')) {
            if ($read->partition_id === null) {
                $query->whereNull('partition_id');
            } else {
                $query->where('partition_id', $read->partition_id);
            }
        }
        $cutoff = now()->subDays($this->retentionDays($table));
        $updatedAt = $read->updated_at ?? null;
        if (is_string($updatedAt) && \Illuminate\Support\Carbon::parse($updatedAt)->lt($cutoff)) {
            $query->where('updated_at', '<', $cutoff);
        }
        $orphan = $this->orphanRun;
        if ($orphan !== null && $orphan['table'] === $table && isset($orphan['ids'][$recordId])) {
            $query->whereNotExists(function (\Illuminate\Database\Query\Builder $q) use ($orphan, $table): void {
                $q->select(DB::raw(1))
                    ->from($orphan['parent'])
                    ->whereColumn("{$orphan['parent']}.record_id", '=', "{$table}.{$orphan['fk']}");
            });
        }
        $row = $query->lockForUpdate()->first();
        if (! $row instanceof \stdClass) {
            throw new \Illuminate\Database\RecordsNotFoundException("{$table} {$recordId} is no longer as the archive read it (restored, deleted again, moved, or gone)");
        }

        return $row;
    }

    /**
     * The orphan batch archiveOrphanBatch() is moving: its child table, its parent table, the child's
     * column that names the parent, and the orphans' record_ids (stillSelected() checks, for each,
     * that its parent is still gone, as the orphan select read it).
     *
     * @var array{table: string, parent: string, fk: string, ids: array<string, true>}|null
     */
    private ?array $orphanRun = null;

    /**
     * archiveBatch() for a batch of orphaned children (archiveOrphanedChildren()): each is moved only
     * while its parent is still gone (stillSelected()), as the orphan select (whereNotExists) read it.
     *
     * @param  Collection<int, \stdClass>  $orphans
     * @return array{archived: int, failed: int, skipped: int}
     */
    private function archiveOrphanBatch(string $childTable, string $parentTable, string $parentFk, string $childArchiveTable, Collection $orphans): array
    {
        $ids = [];
        foreach ($orphans as $orphan) {
            if (is_string($orphan->record_id ?? null)) {
                $ids[$orphan->record_id] = true;
            }
        }
        $this->orphanRun = ['table' => $childTable, 'parent' => $parentTable, 'fk' => $parentFk, 'ids' => $ids];
        try {
            return $this->archiveBatch($childTable, $childArchiveTable, $orphans);
        } finally {
            $this->orphanRun = null;
        }
    }
}
