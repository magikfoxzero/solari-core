<?php

namespace NewSolari\Core\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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
 * @phpstan-type TableConfig array{priority: int, enabled: bool, cascade: list<string>, scrub: list<string>, retention_days: int|null}
 */
class ArchiveService
{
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
     * GDPR: Permanently delete a specific record from both main and archive tables.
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

        $archiveTable = $this->getArchiveTableName($tableName);
        $mainDeleted = 0;
        $archiveDeleted = 0;
        $cascadeDeleted = 0;

        try {
            return \NewSolari\Core\Database\WriteLock::transactionOn(DB::connection(), $tableName, 'record_id', function () use ($tableName, $archiveTable, $recordId, &$mainDeleted, &$archiveDeleted, &$cascadeDeleted) {
                // what the rows stand for outside the database goes too, at once (the files
                // module's stored bytes: RecordsPurging, 2026-12-06), read while the rows are here
                event(new RecordsPurging($tableName, 'record_id', $recordId));

                // Its dependants first: a child's foreign key refuses the record's delete
                // (file_versions.file_id: every file's purge failed with the keys enforced, until
                // 2026-12-06), and a key that cascades would drop them unaccounted
                $config = $this->getTableConfig($tableName);

                foreach ($config['cascade'] ?? [] as $childTable) {
                    $cascadeDeleted += $this->gdprPurgeCascade($childTable, $tableName, $recordId);
                }

                // Delete from archive table (if exists)
                if (Schema::hasTable($archiveTable)) {
                    $archiveDeleted = DB::table($archiveTable)
                        ->where('original_record_id', $recordId)
                        ->delete();
                }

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
     * GDPR: Purge all records created by a specific user.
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
            $purge = function () use ($userId, $tables, &$totalMainDeleted, &$totalArchiveDeleted, &$totalCascadeDeleted): GdprPurgeResult {
                foreach ($tables as $tableName => $config) {
                    // what the rows stand for outside the database goes too, at once (RecordsPurging)
                    event(new RecordsPurging($tableName, 'created_by', $userId));

                    // each purged record's dependants first, whoever made them (their keys refuse
                    // the record's delete)
                    foreach ($config['cascade'] as $childTable) {
                        foreach (DB::table($tableName)->where('created_by', $userId)->pluck('record_id') as $parentId) {
                            if (is_string($parentId)) {
                                $totalCascadeDeleted += $this->gdprPurgeCascade($childTable, $tableName, $parentId);
                            }
                        }
                    }

                    $archiveTable = $this->getArchiveTableName($tableName);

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

                // Log for audit
                if (config('archive.gdpr.audit_log', true)) {
                    $this->logGdprPurgeByUser($userId, $totalMainDeleted, $totalArchiveDeleted);
                }

                return new GdprPurgeResult(
                    success: true,
                    mainDeleted: $totalMainDeleted,
                    archiveDeleted: $totalArchiveDeleted,
                    cascadeDeleted: $totalCascadeDeleted,
                    message: 'GDPR purge by user completed successfully'
                );
            };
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

        try {
            while (true) {
                $query = DB::table($archiveTable);

                if (! $ignoreRetention) {
                    $query->where('archived_at', '<', $cutoffDate);
                }

                $recordIds = $query->limit($batchSize)->pluck('archive_id')->toArray();

                if (empty($recordIds)) {
                    break;
                }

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
                message: 'Purge completed successfully'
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
     * @param  list<string>  $columns  columnsNaming()'s, never empty: the clause is "any of them is $recordId"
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

    /**
     * GDPR cascade deletion for child tables: the rows of $childTable that name the record in a column
     * columnsNaming() finds (a foreign key to it, or <singular>_id; until 2026-12-21 the naming rule alone,
     * which missed people's person_id, chat rooms' room_id, prompt chains' chain_id and the like, whose keys
     * refused the purge: W8A CORE-GDPR), their archive copies, and the archived children of an archived record.
     */
    protected function gdprPurgeCascade(string $childTable, string $parentTable, string $parentRecordId): int
    {
        // none for a child table that is not on the database (no key is from it, it has no column)
        $columns = $this->columnsNaming($childTable, $parentTable);
        if ($columns === []) {
            return 0;
        }

        $deleted = 0;
        $childArchiveTable = $this->getArchiveTableName($childTable);

        if (Schema::hasTable($childArchiveTable)) {
            $childRecordIds = DB::table($childTable)->where(self::naming($columns, $parentRecordId))->pluck('record_id')->toArray();

            if (! empty($childRecordIds)) {
                $deleted += DB::table($childArchiveTable)
                    ->whereIn('original_record_id', $childRecordIds)
                    ->delete();
            }
            // and the archived children of an archived record, which the child table no longer
            // names (an archived file's versions were left in file_versions_archive, 2026-12-06)
            foreach ($columns as $column) {
                if (Schema::hasColumn($childArchiveTable, $column)) {
                    $deleted += DB::table($childArchiveTable)->where($column, $parentRecordId)->delete();
                }
            }
        }

        // Delete from child main table
        $deleted += DB::table($childTable)
            ->where(self::naming($columns, $parentRecordId))
            ->delete();

        return $deleted;
    }

    /**
     * Get the archive table name for a source table.
     */
    protected function getArchiveTableName(string $sourceTable): string
    {
        return $sourceTable.'_archive';
    }

    /**
     * Get the parent foreign key column name.
     */
    protected function getParentForeignKey(string $parentTable): string
    {
        // Convert plural table name to singular and add _id
        // e.g., tasks -> task_id, entities -> entity_id
        $singular = rtrim($parentTable, 's');
        if (str_ends_with($parentTable, 'ies')) {
            $singular = substr($parentTable, 0, -3).'y';
        }

        return $singular.'_id';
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
     * scrubbed). Our own config: an entry of the wrong shape is a MalformedDataException naming it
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
            ];
        }

        return $configured;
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

        Log::channel($this->logChannel())->info('Archive purge operation completed', [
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
