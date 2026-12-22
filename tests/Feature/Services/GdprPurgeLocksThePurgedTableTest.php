<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Services\ArchiveService;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * gdprPurge()'s write lock names the table it purges (ArchiveService.php:266,
 * WriteLock::transactionOn(DB::connection(), $tableName, 'record_id', ...)), not an unrelated model's
 * table. On a SQLite database that has the purged table but not core's entity_relationships (core's
 * migrations did not run on it) the purge is done. With the lock on EntityRelationship::class it
 * failed before its first statement: "GDPR purge failed: ... no such table: entity_relationships"
 * (REVIEW-SCORE L1). The lock names record_id, the column the purge's own delete names (:288-290),
 * so it assumes nothing the purge did not. WriteLock's docblock, CORE-IN R2.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class GdprPurgeLocksThePurgedTableTest extends TestCase
{
    #[Test]
    public function test_a_records_purge_locks_the_table_it_purges_on_a_database_without_core_tables(): void
    {
        $this->openSqliteWindow('gl', migrate: false);
        Schema::connection('gl_a')->create('notes', function (Blueprint $table): void {
            $table->string('record_id')->primary();
            $table->string('created_by')->nullable();
        });
        DB::connection('gl_a')->table('notes')->insert([
            ['record_id' => 'n1', 'created_by' => 'u1'],
            ['record_id' => 'n2', 'created_by' => 'u1'],
        ]);
        $inTransaction = [];
        DB::listen(function (QueryExecuted $query) use (&$inTransaction): void {
            if ($query->connectionName === 'gl_a' && $query->connection->transactionLevel() >= 1) {
                $inTransaction[] = $query->sql;
            }
        });

        $result = app(ArchiveService::class)->gdprPurge('notes', 'n1');

        // [done, rows deleted, what is left, the transaction's first statement: the lock, on notes]
        $this->assertSame(
            [true, 1, ['n2'], 'update "notes" set "record_id" = "record_id" where 0 = 1'],
            [$result->success, $result->mainDeleted, DB::connection('gl_a')->table('notes')->orderBy('record_id')->pluck('record_id')->all(), $inTransaction[0] ?? null],
            $result->message,
        );
    }

    /**
     * gdprPurgeByUser()'s lock names a table it purges, one it found on the database with a created_by
     * column before its transaction, as it skips the others (BACKLOG "LOW (S-CORE-R2 open item 1)"): with
     * the lock on EntityRelationship::class it failed on a database without core's tables, "GDPR purge by
     * user failed: ... no such table: entity_relationships". The lock names created_by, the column the
     * purge's own delete names. (The code names the first such table in its order; this database has one,
     * so the test does not tell that from any other it purges. On SQLite the lock is the whole database's,
     * whichever table it names: REVIEW-CORE2 NIT-2.)
     */
    #[Test]
    public function test_a_users_purge_locks_a_table_it_purges_on_a_database_without_core_tables(): void
    {
        $this->openSqliteWindow('gl', migrate: false);
        config(['archive.tables' => [
            'notes' => ['priority' => 2, 'enabled' => true, 'cascade' => []],
            'gl_missing' => ['priority' => 3, 'enabled' => true, 'cascade' => []],   // not on this database
            'gl_ownerless' => ['priority' => 4, 'enabled' => true, 'cascade' => []], // no created_by: skipped
        ]]);
        Schema::connection('gl_a')->create('notes', function (Blueprint $table): void {
            $table->string('record_id')->primary();
            $table->string('created_by')->nullable();
        });
        Schema::connection('gl_a')->create('gl_ownerless', function (Blueprint $table): void {
            $table->string('record_id')->primary();
        });
        DB::connection('gl_a')->table('notes')->insert([
            ['record_id' => 'n1', 'created_by' => 'u1'],
            ['record_id' => 'n2', 'created_by' => 'u2'],
            ['record_id' => 'n3', 'created_by' => 'u1'],
        ]);
        DB::connection('gl_a')->table('gl_ownerless')->insert(['record_id' => 'o1']);
        $inTransaction = $this->statementsInTransaction();

        $result = app(ArchiveService::class)->gdprPurgeByUser('u1');

        // [done, rows deleted, what is left, the transaction's first statement: the lock, on notes]
        $this->assertSame(
            [true, 2, ['n2'], ['o1'], 'update "notes" set "created_by" = "created_by" where 0 = 1'],
            [$result->success, $result->mainDeleted, DB::connection('gl_a')->table('notes')->pluck('record_id')->all(),
                DB::connection('gl_a')->table('gl_ownerless')->pluck('record_id')->all(), $inTransaction()[0] ?? null],
            $result->message,
        );
    }

    /** None of the configured tables on the database: nothing to purge, done, and no transaction. */
    #[Test]
    public function test_a_users_purge_on_a_database_without_any_configured_table_is_done_without_a_transaction(): void
    {
        $this->openSqliteWindow('gl', migrate: false);
        config(['archive.tables' => ['gl_missing' => ['priority' => 2, 'enabled' => true, 'cascade' => []]]]);
        $inTransaction = $this->statementsInTransaction();

        $result = app(ArchiveService::class)->gdprPurgeByUser('u1');

        $this->assertSame(
            [true, 0, 0, 0, 'GDPR purge by user completed successfully', []],
            [$result->success, $result->mainDeleted, $result->archiveDeleted, $result->cascadeDeleted, $result->message, $inTransaction()],
        );
    }

    /** @return \Closure(): list<string> the statements run on gl_a inside a transaction, so far */
    private function statementsInTransaction(): \Closure
    {
        $sql = [];
        DB::listen(function (QueryExecuted $query) use (&$sql): void {
            if ($query->connectionName === 'gl_a' && $query->connection->transactionLevel() >= 1) {
                $sql[] = $query->sql;
            }
        });

        return static function () use (&$sql): array {
            return $sql;
        };
    }
}
