<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Support/CapturesLogs.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Services\ArchiveResult;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Services\PurgeResult;
use NewSolari\Core\Tests\Support\CapturesLogs;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * archive:records and archive:purge exit 0 only when every table is done, and a batch whose delete fails is left for the
 * next run (D-GDPR round 3, 2026-12-22; REVIEW-ERASE). The administrator's panel answers by the exit code.
 */
class ArchiveRunThatFailsSaysSoTest extends TestCase
{
    use CapturesLogs;
    use RefreshDatabase;

    /**
     * Red before: a table that threw outright (no failed record counted) was FAILED in the table printed, and the command
     * "completed successfully", exit 0.
     */
    #[Test]
    public function test_a_table_that_threw_fails_the_command_which_names_it(): void
    {
        config(['archive.archive_purge_days' => 30]);
        foreach ([
            'archive:records' => ['archiveTable', new ArchiveResult('notes', 0, 0, 0, 'Archive failed: values of a statement'), new ArchiveResult('tasks', 1, 0, 0, 'done'), 'Archiving'],
            'archive:purge' => ['purgeArchiveTable', new PurgeResult('notes', 0, 0, 'Purge failed: values of a statement'), new PurgeResult('tasks', 1, 0, 'done'), 'Purging'],
        ] as $command => [$method, $failed, $done, $what]) {
            $service = $this->partialMock(ArchiveService::class, function ($mock) use ($method, $failed, $done): void {
                $mock->shouldReceive('getAllEligibleCounts', 'getAllPurgeEligibleCounts')->andReturn(['notes' => 1, 'tasks' => 1]);
                $mock->shouldReceive($method)->andReturnUsing(fn (string $table) => $table === 'notes' ? $failed : $done);
            });
            $this->assertInstanceOf(ArchiveService::class, $service);

            $exit = Artisan::call($command, ['--force' => true]);
            $output = Artisan::output();

            $this->assertSame(1, $exit, $output);
            $this->assertStringEndsWith("Total failed: 0\n{$what} failed for notes: the reasons are in the log.\n", $output);
            $this->assertStringNotContainsString('values of a statement', $output);
        }
    }

    /**
     * Red before: the same batch was selected again for ever; here it ends as the fourth try succeeds. Now each batch is tried
     * once, the ones after it are purged, and its rows are counted as failed.
     */
    #[Test]
    public function test_a_batch_whose_delete_fails_is_tried_once_and_the_rest_is_purged(): void
    {
        config(['archive.batch_size' => 2, 'archive.chunk_delay_ms' => 0]);
        foreach (['a', 'b', 'c', 'd', 'e'] as $n) {
            DB::table('registry_settings_archive')->insert(['original_record_id' => "afs-{$n}", 'key' => $n, 'value' => 'v', 'scope' => 'system', 'archived_at' => now()->subDay()]);
        }
        $ids = DB::table('registry_settings_archive')->orderBy('archive_id')->pluck('archive_id')->all();
        $tries = 0;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$tries, $ids): void {
            if (str_starts_with($sql, 'delete') && in_array($ids[0], $bindings)) {
                if (++$tries > 3) {
                    return; // the endless loop of before ends here, for the test to end
                }
                throw new \RuntimeException('the database refuses');
            }
        });

        $result = app(ArchiveService::class)->purgeArchiveTable('registry_settings', true);

        $this->assertSame([3, 2, false, 1], [$result->purged, $result->failed, $result->isSuccessful(), $tries]);
    }

    /**
     * Red before: the failed count of several failing batches (7 rows, batch size 2: 2+2+2+1) is the sum, and a purge with
     * failures said "Purge completed successfully" and logged an info line; now it says how many rows failed, in a warning.
     */
    #[Test]
    public function test_the_failed_count_adds_up_over_batches_and_the_message_and_log_say_so(): void
    {
        config(['archive.batch_size' => 2, 'archive.chunk_delay_ms' => 0, 'archive.logging.enabled' => true]);
        foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g'] as $n) {
            DB::table('registry_settings_archive')->insert(['original_record_id' => "afs-{$n}", 'key' => $n, 'value' => 'v', 'scope' => 'system', 'archived_at' => now()->subDay()]);
        }
        DB::connection()->beforeExecuting(function (string $sql): void {
            if (str_starts_with($sql, 'delete')) {
                throw new \RuntimeException('the database refuses');
            }
        });
        $this->captureLogs();

        $result = app(ArchiveService::class)->purgeArchiveTable('registry_settings', true);

        $this->assertSame([0, 7, false, 'Purge completed, but 7 rows failed and stay for the next run'], [$result->purged, $result->failed, $result->isSuccessful(), $result->message]);
        $this->assertLoggedOnce('warning', 'Archive purge operation completed', ['failed' => 7, 'purged' => 0]);
    }
}
