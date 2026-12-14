<?php

namespace NewSolari\Core\Tests\Feature\Deletion;

require_once __DIR__.'/../../Property/Support/TenantWorld.php';
require_once __DIR__.'/../../Property/Support/RouteSweep.php';
require_once __DIR__.'/../../Support/CapturesLogs.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Deletion\RecentlyDeleted;
use NewSolari\Core\Tests\Property\Support\RouteSweep;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use NewSolari\Core\Tests\Support\CapturesLogs;
use Tests\TestCase;

/**
 * What a restore from "Recently deleted" answers (MUT8-CORE, 2026-12-08: the restored record's
 * description, the audit line and the 409 had no test). A restore answers the record as the list
 * describes it - its type, what one is called, its id, its title - and logs who restored what in
 * which partition (info 'Deleted record restored'). A record whose own restore refuses without an
 * exception (a 'restoring' listener answering false) is a 409 "The record could not be restored":
 * it stays deleted, and nothing is logged as restored.
 *
 * Through the real HTTP kernel with an RS256 JWT (RouteSweep), on a note of partition A that its
 * owner, a member of A, deleted.
 */
class RecentlyDeletedRestoreAnswersTest extends TestCase
{
    use CapturesLogs;
    use RefreshDatabase;
    use RouteSweep;

    private const TYPE = 'notes';

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_a_restore_answers_the_restored_record_and_logs_who_restored_what_where(): void
    {
        [$table, $id] = $this->deletedNote();
        $title = DB::table($table)->where('record_id', $id)->value('title');
        $this->assertIsString($title);
        $this->assertNotSame('', $title);
        $this->captureLogs();

        [$status, $body] = $this->send('a_member', 'POST', 'api/recently-deleted/'.self::TYPE."/{$id}/restore");

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(
            ['type' => self::TYPE, 'type_label' => 'Note', 'id' => $id, 'title' => $title],
            $body['result'] ?? null
        );
        $this->assertFalse((bool) DB::table($table)->where('record_id', $id)->value('deleted'), 'live again');
        $this->assertLoggedOnce('info', 'Deleted record restored', [
            'type' => self::TYPE,
            'record_id' => $id,
            'partition_id' => TenantWorld::A,
            'user_id' => TenantWorld::userId('a_member'),
        ]);
    }

    public function test_a_record_whose_own_restore_refuses_is_a_409_and_stays_deleted(): void
    {
        [$table, $id] = $this->deletedNote();
        $type = RecentlyDeleted::types()[self::TYPE];
        $type->model::restoring(fn () => false);
        $this->captureLogs();

        [$status, $body] = $this->send('a_member', 'POST', 'api/recently-deleted/'.self::TYPE."/{$id}/restore");

        $this->assertSame(409, $status, json_encode($body));
        $this->assertSame(['value' => false, 'result' => 'The record could not be restored', 'code' => 409], $body);
        $this->assertTrue((bool) DB::table($table)->where('record_id', $id)->value('deleted'), 'still deleted');
        $this->assertNotLogged('Deleted record restored');
    }

    /** @return array{0: string, 1: string} table, id of A's note, deleted by its owner a_member */
    private function deletedNote(): array
    {
        $type = RecentlyDeleted::types()[self::TYPE] ?? null;
        $this->assertNotNull($type, 'notes is a listed type core serves');
        $table = $type->table;
        $id = TenantWorld::rowId(TenantWorld::A, $table);
        $member = TenantWorld::userId('a_member');
        $this->assertSame(1, DB::table($table)->where('record_id', $id)->update([
            'created_by' => $member, 'deleted' => true, 'deleted_by' => $member,
        ]), "A's seeded {$table} row, deleted by its owner");

        return [$table, $id];
    }

    /** @return array{0: int, 1: mixed} status, decoded body */
    private function send(string $user, string $method, string $uri): array
    {
        self::flushCaches();
        self::forgetUser();
        $server = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token($user),
            'REMOTE_ADDR' => '10.9.2.'.(++$this->sent % 250 + 1),
        ];
        $response = $this->call($method, '/'.$uri, [], [], [], $server);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }
}
