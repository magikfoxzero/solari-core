<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Support/BuildsRows.php';

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Tests\Support\BuildsRows;
use NewSolari\Files\Jobs\DeletePurgedFileBytes;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Rows that hold the erased user's own words without naming the user, on the suite's real tables with
 * config/archive.php as it ships (batch E, 2026-12-22): the notifications about the user's support tickets, the
 * staff's too, quote the ticket's subject; the quarantine record of a file holds its path, which ends in the file's
 * name. They stayed, and a ticket's answers went by the database's cascade, missing from the count.
 */
class GdprPurgeTakesWhatQuotesTheUserTest extends TestCase
{
    use BuildsRows;
    use RefreshDatabase;

    /** @return list<string> */
    private static function ids(string $table): array
    {
        return DB::table($table)->orderBy('record_id')->pluck('record_id')->all();
    }

    #[Test]
    public function test_a_users_tickets_go_with_their_answers_counted_and_every_notification_about_them(): void
    {
        foreach (['qt-mine' => 'qt-u1', 'qt-theirs' => 'qt-u2'] as $ticket => $by) {
            $this->buildRow('support_tickets', ['record_id' => $ticket, 'subject' => "Subject of {$ticket}", 'created_by' => $by]);
            $this->buildRow('support_ticket_responses', ['record_id' => "a-{$ticket}", 'ticket_id' => $ticket, 'created_by' => 'qt-staff']);
            $this->buildRow('notifications', ['record_id' => "n-{$ticket}", 'partition_id' => "p-{$ticket}", 'user_id' => 'qt-staff', 'source_app' => 'support',
                'source_id' => $ticket, 'message' => "Customer replied to ticket \"Subject of {$ticket}\""]);
            // the staff member's unread count of that partition, fresh
            $this->buildRow('notification_counts', ['record_id' => "c-{$ticket}", 'partition_id' => "p-{$ticket}", 'user_id' => 'qt-staff', 'stale_at' => null]);
        }
        $this->buildRow('notification_counts', ['record_id' => 'c-other', 'partition_id' => 'p-qt-mine', 'user_id' => 'qt-u2', 'stale_at' => null]);

        $result = app(ArchiveService::class)->gdprPurgeByUser('qt-u1');

        // the ticket, its answer, the notification
        $this->assertSame([true, 0, 0, 3], [$result->success, $result->mainDeleted, $result->archiveDeleted, $result->cascadeDeleted], $result->message);
        $this->assertSame([['qt-theirs'], ['a-qt-theirs'], ['n-qt-theirs']],
            array_map(self::ids(...), ['support_tickets', 'support_ticket_responses', 'notifications']));
        // that count is recounted for its next reader (NotificationCount::isFresh()), the others are as they were
        $this->assertSame(['c-other' => null, 'c-qt-mine' => '2000-01-01 00:00:00', 'c-qt-theirs' => null],
            DB::table('notification_counts')->orderBy('record_id')->pluck('stale_at', 'record_id')->all());
    }

    /**
     * notifications.source_id has no index: a DELETE by it locks every notification, and every gap for a new one, until the
     * erasure commits (MySQL; batch E, REVIEW M2). So they are read without a lock and deleted by their keys; and each
     * reader's count is taken first, as NotificationCenterService::recounting() takes it, which then reads the notifications
     * with a lock: the other way round, each waits for the other.
     */
    #[Test]
    public function test_a_tickets_notifications_are_deleted_by_their_keys_after_their_counts_are_taken(): void
    {
        $this->buildRow('support_tickets', ['record_id' => 'qk-t', 'created_by' => 'qk-u1']);
        $this->buildRow('notifications', ['record_id' => 'n-000', 'partition_id' => 'p-1', 'user_id' => 'qk-staff', 'source_id' => 'qk-t']);
        $row = (array) DB::table('notifications')->where('record_id', 'n-000')->first();
        DB::table('notifications')->insert([...array_map(fn (int $i): array => ['record_id' => sprintf('n-%03d', $i)] + $row, range(1, 499)),
            ['record_id' => 'n-500', 'user_id' => 'qk-other'] + $row, ['record_id' => 'n-501', 'source_id' => 'another'] + $row]);
        $this->buildRow('entity_type_registry', ['type_key' => 'qk-notification', 'table_name' => 'notifications']);
        foreach (['n-001', 'n-002', 'n-501'] as $i => $named) { // links that name a notification go with it
            $this->buildRow('entity_relationships', ['record_id' => "l-{$i}", 'source_type' => 'qk-notification', 'source_id' => $named, 'target_type' => 'note', 'target_id' => 'x']);
        }
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (preg_match('/["`]notification(s|_counts)["`]/', $query->sql) === 1) {
                $queries[] = [str_replace('`', '"', (string) preg_replace('/\\((\\?, )*\\?\\)/', '(...)', $query->sql)), count($query->bindings)];
            }
        });

        $result = app(ArchiveService::class)->gdprPurge('support_tickets', 'qk-t');

        $asked = $queries;
        $this->assertSame([true, 503], [$result->success, $result->cascadeDeleted], $result->message);
        $this->assertSame([['n-501'], ['l-2']], [self::ids('notifications'), self::ids('entity_relationships')]);
        $count = ['update "notification_counts" set "stale_at" = ? where ("partition_id" = ? and "user_id" = ?)', 3];
        $this->assertSame([
            ['select "record_id", "partition_id", "user_id" from "notifications" where ("source_id" = ?)', 1], // (no lock)
            $count, $count,
            ['delete from "notifications" where "record_id" in (...)', 500],
            ['delete from "notifications" where "record_id" in (...)', 1],
        ], $asked);
    }

    #[Test]
    public function test_a_users_files_go_with_the_quarantine_records_of_their_paths(): void
    {
        Queue::fake(); // core holds no stored bytes: the files service deletes them (DeletePurgedFileBytes)
        foreach (['qf-mine' => 'qf-u1', 'qf-theirs' => 'qf-u2'] as $file => $by) {
            $this->buildRow('files', ['record_id' => $file, 'created_by' => $by, 'uploaded_by' => $by]);
            $this->buildRow('file_versions', ['record_id' => "v-{$file}", 'file_id' => $file, 'created_by' => $by, 'uploaded_by' => $by]);
            $this->quarantined("q-{$file}", 'files', $file, $file);
            $this->quarantined("qv-{$file}", 'file_versions', "v-{$file}", $file);
        }
        // the user's version of the other's file goes alone, with its own record
        $this->buildRow('file_versions', ['record_id' => 'v-qf-shared', 'file_id' => 'qf-theirs', 'version_number' => 2, 'created_by' => 'qf-u1', 'uploaded_by' => 'qf-u1']);
        $this->quarantined('qv-qf-shared', 'file_versions', 'v-qf-shared', 'qf-theirs');

        $result = app(ArchiveService::class)->gdprPurgeByUser('qf-u1');

        $this->assertTrue($result->success, $result->message);
        $this->assertSame([['qf-theirs'], ['v-qf-theirs'], ['q-qf-theirs', 'qv-qf-theirs']],
            array_map(self::ids(...), ['files', 'file_versions', 'file_storage_quarantine']));
        Queue::assertPushed(DeletePurgedFileBytes::class);
        // two versions, a file; their three records
        $this->assertSame(6, $result->getTotalDeleted());
    }

    private function quarantined(string $id, string $table, string $source, string $file): void
    {
        $this->buildRow('file_storage_quarantine', ['record_id' => $id, 'source_table' => $table, 'source_id' => $source, 'file_id' => $file,
            'storage_path' => 'files/./elsewhere/Jane Roe passport.pdf', 'reason' => 'path_not_canonical']);
    }
}
