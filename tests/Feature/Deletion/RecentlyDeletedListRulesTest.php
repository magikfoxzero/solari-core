<?php

namespace NewSolari\Core\Tests\Feature\Deletion;

require_once __DIR__.'/../../Property/Support/TenantWorld.php';
require_once __DIR__.'/../../Property/Support/RouteSweep.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Deletion\RecentlyDeleted;
use NewSolari\Core\Tests\Property\Support\RouteSweep;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use Tests\TestCase;

/**
 * What "Recently deleted" lists, and in which order (MUT8-CORE, 2026-12-08: RecentlyDeleted's
 * mutation survivors):
 *
 *  - a system record (is_system) is a system user's alone to list and restore even when its
 *    deletion left no entry in the deletion ledger (a row deleted before the ledger kept entries,
 *    or by a raw update): the record's own is_system answers, not only the ledger's batch;
 *  - at most LIMIT (200) records, the latest deletions: exactly 200 is the whole list (not
 *    truncated), one more and the oldest is left out and the list says it is truncated;
 *  - the latest deletions first; a deletion with no time (no updated_at) after every dated one,
 *    and records deleted at the same time (undated ones too) by type, then id.
 *
 * Through the real HTTP kernel with an RS256 JWT (RouteSweep), in partition A of the tenant world
 * (TenantWorld): its member a_member deleted the records, a_admin administers A, `system` is a
 * system user working in A (its home).
 */
class RecentlyDeletedListRulesTest extends TestCase
{
    use RefreshDatabase;
    use RouteSweep;

    private const LIST = 'api/recently-deleted';

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_a_system_record_deleted_without_a_ledger_entry_is_listed_for_system_users_only(): void
    {
        $table = $this->table('folders');
        $id = TenantWorld::rowId(TenantWorld::A, $table);
        $member = TenantWorld::userId('a_member');
        $this->assertSame(1, DB::table($table)->where('record_id', $id)->update([
            'is_system' => true, 'created_by' => $member, 'deleted' => true, 'deleted_by' => $member,
        ]), "A's seeded {$table} row: a system folder its owner's deletion took, with no ledger entry");
        $this->assertSame(0, DB::table('deletion_ledger')->where('member_id', $id)->count(), 'no ledger entry');

        $this->assertNotContains(['folders', $id], $this->listed('a_member'), 'its owner and deleter');
        $this->assertNotContains(['folders', $id], $this->listed('a_admin'), "the partition's admin");
        $this->assertContains(['folders', $id], $this->listed('system'), 'a system user');
        [$status] = $this->send('a_member', 'POST', "api/recently-deleted/folders/{$id}/restore");
        $this->assertSame(404, $status, 'not restorable by its owner either');
    }

    public function test_exactly_the_limit_is_the_whole_list_and_one_more_leaves_the_oldest_out(): void
    {
        $this->assertSame(200, RecentlyDeleted::LIMIT);
        $ids = [];
        for ($i = 1; $i <= RecentlyDeleted::LIMIT; $i++) {
            $ids[] = $this->deletedNote(TenantWorld::uuid('rd-limit|'.$i), now()->subMinutes($i)->format('Y-m-d H:i:s'));
        }

        $list = $this->listBody('a_member');
        $this->assertFalse($list['truncated'], 'exactly the limit: all of it');
        $this->assertSame($ids, array_column($list['items'], 'id'), 'the latest first');

        $oldest = $this->deletedNote(TenantWorld::uuid('rd-limit|oldest'), now()->subDays(2)->format('Y-m-d H:i:s'));
        $list = $this->listBody('a_member');
        $this->assertTrue($list['truncated'], 'one more: truncated');
        $this->assertSame($ids, array_column($list['items'], 'id'), 'the oldest left out');
        $this->assertNotContains($oldest, array_column($list['items'], 'id'));
        $this->assertSame(RecentlyDeleted::LIMIT, $list['limit']);
    }

    public function test_undated_deletions_come_after_dated_ones_then_by_type_and_id(): void
    {
        // more than 16 records: PHP's sort is then no insertion sort, and a comparator that did not
        // answer the same for (a, b) and (b, a) would shuffle them
        $undated = [];
        for ($i = 1; $i <= 20; $i++) {
            $undated[] = $this->deletedNote(sprintf('10000000-0000-4000-8000-0000000000%02d', $i), null);
        }
        $older = $this->deletedNote('20000000-0000-4000-8000-000000000001', now()->subMinutes(2)->format('Y-m-d H:i:s'));
        $newer = $this->deletedNote('20000000-0000-4000-8000-000000000002', now()->subMinute()->format('Y-m-d H:i:s'));
        // a folder deleted with no time either, its id after every note's: its type puts it first
        $folders = $this->table('folders');
        $folder = '90000000-0000-4000-8000-000000000001';
        $this->copyRow($folders, TenantWorld::rowId(TenantWorld::A, $folders), $folder, [
            'name' => 'Undated folder', 'is_system' => false, 'updated_at' => null,
        ]);

        $expected = [['notes', $newer], ['notes', $older], ['folders', $folder]];
        foreach ($undated as $id) {
            $expected[] = ['notes', $id];
        }
        $this->assertSame($expected, $this->listed('a_member'));
    }

    /** The table of a listed type. */
    private function table(string $typeKey): string
    {
        $type = RecentlyDeleted::types()[$typeKey] ?? null;
        $this->assertNotNull($type, "{$typeKey} is a listed type core serves");

        return $type->table;
    }

    /** A note of A that its owner a_member deleted at $at (null: no time), a copy of A's seeded note. */
    private function deletedNote(string $id, ?string $at): string
    {
        $table = $this->table('notes');
        $this->copyRow($table, TenantWorld::rowId(TenantWorld::A, $table), $id, ['title' => 'Deleted '.$id, 'updated_at' => $at]);

        return $id;
    }

    /** @param  array<string, mixed>  $changes */
    private function copyRow(string $table, string $from, string $id, array $changes): void
    {
        $row = DB::table($table)->where('record_id', $from)->first();
        $this->assertNotNull($row, "A's seeded {$table} row");
        $member = TenantWorld::userId('a_member');
        DB::table($table)->insert(array_merge((array) $row, [
            'record_id' => $id, 'created_by' => $member, 'deleted' => true, 'deleted_by' => $member,
        ], $changes));
    }

    /** @return list<array{0: mixed, 1: mixed}> [type, id] of every listed record, in the list's order */
    private function listed(string $user): array
    {
        return array_map(fn (array $item): array => [$item['type'] ?? null, $item['id'] ?? null], $this->listBody($user)['items']);
    }

    /** @return array{items: list<array<string, mixed>>, truncated: bool, limit: mixed} */
    private function listBody(string $user): array
    {
        [$status, $body] = $this->send($user, 'GET', self::LIST);
        $this->assertSame(200, $status, (string) json_encode($body));
        $result = $body['result'] ?? null;
        $this->assertIsArray($result);
        $this->assertIsList($result['items'] ?? null);
        $this->assertIsBool($result['truncated'] ?? null);

        return ['items' => $result['items'], 'truncated' => $result['truncated'], 'limit' => $result['limit'] ?? null];
    }

    /** @return array{0: int, 1: mixed} status, decoded body */
    private function send(string $user, string $method, string $uri): array
    {
        self::flushCaches();
        self::forgetUser();
        $server = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token($user),
            'REMOTE_ADDR' => '10.9.3.'.(++$this->sent % 250 + 1),
        ];
        $response = $this->call($method, '/'.$uri, [], [], [], $server);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }
}
