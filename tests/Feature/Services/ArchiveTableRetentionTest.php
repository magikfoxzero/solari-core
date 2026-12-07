<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Property/Support/PropertyRunsOutsideTestTransaction.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Tests\Property\Support\PropertyRunsOutsideTestTransaction;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A table's own retention period (archive.tables.<table>.retention_days) is read: its deleted rows
 * are archived at their table's age, a table without one at the global archive.retention_days
 * (YT-2's finding, the owner's answer of 2026-12-06: finished YouTube imports are archived after 90
 * days; CORE-RESTORE; coverage/core.md CORE-54). Until then ArchiveService read the global value
 * only, so youtube_imports' 90 days were 30.
 *
 * Probe tables of their own (and their archives), in a migrated database without a transaction around
 * the test (the DDL).
 */
class ArchiveTableRetentionTest extends TestCase
{
    use PropertyRunsOutsideTestTransaction;

    private const OWN = 'atr_probe_own';       // retention_days 90

    private const GLOBAL = 'atr_probe_global';  // none: the global 30

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropTables();
        foreach ([self::OWN, self::GLOBAL] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->string('record_id', 36)->primary();
                $t->string('partition_id', 36)->nullable();
                $t->boolean('deleted')->default(false);
                $t->timestamps();
            });
            Schema::create($table.'_archive', function (Blueprint $t) {
                $t->bigIncrements('archive_id');
                $t->string('original_record_id', 36);
                $t->string('partition_id', 36)->nullable();
                $t->boolean('deleted')->default(false);
                $t->timestamps();
                $t->timestamp('archived_at')->nullable();
                $t->string('archived_by')->nullable();
            });
        }
        config([
            'archive.retention_days' => 30,
            'archive.chunk_delay_ms' => 0,
            'archive.logging.enabled' => false,
            'archive.tables' => [
                self::OWN => ['priority' => 3, 'enabled' => true, 'cascade' => [], 'retention_days' => 90],
                self::GLOBAL => ['priority' => 3, 'enabled' => true, 'cascade' => []],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    private function dropTables(): void
    {
        foreach ([self::OWN, self::GLOBAL] as $table) {
            Schema::dropIfExists($table.'_archive');
            Schema::dropIfExists($table);
        }
    }

    /** @return list<string> */
    private static function archived(string $table): array
    {
        return DB::table($table.'_archive')->orderBy('original_record_id')->pluck('original_record_id')->map(fn ($id) => (string) $id)->all();
    }

    #[Test]
    public function test_each_table_is_archived_at_its_own_retention_and_one_without_at_the_global(): void
    {
        foreach ([self::OWN, self::GLOBAL] as $table) {
            foreach (['d10' => 10, 'd45' => 45, 'd100' => 100] as $id => $days) {
                $at = now()->subDays($days);
                DB::table($table)->insert(['record_id' => $id, 'deleted' => true, 'created_at' => $at, 'updated_at' => $at]);
            }
            DB::table($table)->insert(['record_id' => 'live', 'deleted' => false, 'created_at' => now()->subDays(200), 'updated_at' => now()->subDays(200)]);
        }
        $archive = app(ArchiveService::class);

        $this->assertSame(1, $archive->getEligibleCount(self::OWN), 'its own 90 days: the 100-day-old row only');
        $this->assertSame(2, $archive->getEligibleCount(self::GLOBAL), 'the global 30 days: 45 and 100');

        $this->assertSame(1, $archive->archiveTable(self::OWN)->archived);
        $this->assertSame(2, $archive->archiveTable(self::GLOBAL)->archived);
        $this->assertSame(['d100'], self::archived(self::OWN));
        $this->assertSame(['d100', 'd45'], self::archived(self::GLOBAL));

        // --ignore-retention archives every deleted row either way
        $this->assertSame(2, $archive->archiveTable(self::OWN, null, true)->archived);
        $this->assertSame(['d10', 'd100', 'd45'], self::archived(self::OWN));
        $this->assertSame(['live'], DB::table(self::OWN)->pluck('record_id')->all());
    }

    /** webos' own archive configuration: youtube_imports' 90 days are read; private_messages keeps the global period. */
    #[Test]
    public function test_the_configured_tables_get_their_periods(): void
    {
        $file = require base_path('config/archive.php');
        $this->assertIsArray($file);
        config(['archive.tables' => $file['tables'], 'archive.retention_days' => 30]);
        $retention = new \ReflectionMethod(ArchiveService::class, 'retentionDays');
        $service = app(ArchiveService::class);

        $this->assertSame(90, $retention->invoke($service, 'youtube_imports'), 'finished imports: the owner\'s 90 days');
        $this->assertArrayNotHasKey('retention_days', $file['tables']['private_messages'], 'PM-2\'s entry names no period of its own');
        $this->assertSame(30, $retention->invoke($service, 'private_messages'), 'so it keeps the global one, as before');
        $this->assertSame(30, $retention->invoke($service, 'notes'));
        config(['archive.retention_days' => 7]);
        $this->assertSame(7, $retention->invoke($service, 'private_messages'));
        $this->assertSame(90, $retention->invoke($service, 'youtube_imports'));
    }
}
