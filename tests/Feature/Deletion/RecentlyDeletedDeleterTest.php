<?php

namespace NewSolari\Core\Tests\Feature\Deletion;

require_once __DIR__.'/../../Property/Support/TenantWorld.php';
require_once __DIR__.'/../../Property/Support/RouteSweep.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Deletion\RecentlyDeleted;
use NewSolari\Core\Tests\Property\Support\RouteSweep;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Recently deleted" shows a deletion to whoever made it, for the seven types whose tables did not
 * record a deleter until 2026-12-08 (TRASH-7; WAVE-6-COORD 458-465): budgets, entities, invoices,
 * news, people, places, support tickets. Their deleted records were seen by their owner, the
 * partition's admins and system users only - the rule's "or I deleted it"
 * (RecentlyDeleted::query()) had no column to read, and budgets', invoices' and support's own
 * delete() did not record the deleter anyway.
 *
 * Each case deletes a record through its module's own DELETE route (the real HTTP kernel, an RS256
 * JWT: RouteSweep), as a user who may delete it and who, when they look, neither owns nor
 * administers it: an admin of the partition who deleted a member's record and has since left the
 * admins group (any of the seven), or - support's tickets.delete is a permission, not an ownership
 * rule - a member who deleted an admin's ticket. Then that user lists it (with themselves as its
 * deleter) and restores it: live again, deleted by no one. Another member of the partition (not
 * owner, admin nor deleter; every permission held) neither lists nor restores it - the answer of a
 * record that never existed - so a listing that shows every deleted record cannot pass.
 */
class RecentlyDeletedDeleterTest extends TestCase
{
    use RefreshDatabase;
    use RouteSweep;

    private const LIST = 'api/recently-deleted';

    /** type (RecentlyDeleted::TYPES) => the module's own DELETE route of one record */
    private const DELETE_ROUTES = [
        'budgets' => 'api/budgets/{id}',
        'entities' => 'api/entities/{id}',
        'invoices' => 'api/invoices/{id}',
        'news' => 'api/news/{id}',
        'people' => 'api/people/{id}',
        'places' => 'api/places/{id}',
        'support' => 'api/support/tickets/{id}',
    ];

    /** a member of partition A (A's members group, every permission but partitions.admin), an admin of B only */
    private const BYSTANDER = 'a_cross_admin';

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: bool}> type, deleter, owner, deleter demoted after the delete
     */
    public static function deletions(): array
    {
        $cases = [];
        foreach (array_keys(self::DELETE_ROUTES) as $type) {
            $cases["{$type}: deleted by an admin since demoted"] = [$type, 'a_admin', 'a_member', true];
        }
        $cases['support: a ticket deleted by a member holding tickets.delete'] = ['support', 'a_member', 'a_admin', false];

        return $cases;
    }

    #[Test]
    #[DataProvider('deletions')]
    public function test_whoever_deleted_a_record_sees_it_and_restores_it_without_owning_or_administering_it(string $typeKey, string $deleter, string $owner, bool $demote): void
    {
        $type = RecentlyDeleted::types()[$typeKey] ?? null;
        $this->assertNotNull($type, "{$typeKey} is a listed type core serves");
        $table = $type->table;
        $id = TenantWorld::rowId(TenantWorld::A, $table);
        $this->assertTrue(DB::table($table)->where('record_id', $id)->exists(), "A's seeded {$table} row");
        DB::table($table)->where('record_id', $id)->update(['created_by' => TenantWorld::userId($owner), 'deleted' => false]);

        // the delete, through the module's own route
        [$status, $body] = $this->send($deleter, 'DELETE', str_replace('{id}', $id, self::DELETE_ROUTES[$typeKey]));
        $this->assertSame(200, $status, "{$deleter} deletes {$table} {$id}: ".json_encode($body));
        $this->assertTrue((bool) DB::table($table)->where('record_id', $id)->value('deleted'), 'deleted');

        if ($demote) {
            $moved = DB::table('identity_user_groups')
                ->where('user_id', TenantWorld::userId($deleter))
                ->where('group_id', $this->world->groups[TenantWorld::A]['admins'])
                ->update(['group_id' => $this->world->groups[TenantWorld::A]['members']]);
            $this->assertSame(1, $moved, "{$deleter} leaves A's admins group for its members group");
        }

        // the deleter, now neither owner nor admin: listed, with themselves as its deleter
        $item = $this->listed($deleter, $typeKey, $id);
        $this->assertNotNull($item, "{$typeKey}/{$id} is listed for {$deleter}, who deleted it");
        $this->assertSame(TenantWorld::userId($deleter), $item['deleted_by']['id'] ?? null, 'its deleter');

        // anyone else of the partition who neither owns nor administers it: not listed, not restorable
        $this->assertNull($this->listed(self::BYSTANDER, $typeKey, $id), 'not listed for another member');
        $this->assertSame(
            $this->send(self::BYSTANDER, 'POST', "api/recently-deleted/{$typeKey}/".TenantWorld::uuid('never|'.$typeKey).'/restore'),
            $this->send(self::BYSTANDER, 'POST', "api/recently-deleted/{$typeKey}/{$id}/restore"),
            'another member\'s restore answers as one of a record that never existed'
        );
        $this->assertTrue((bool) DB::table($table)->where('record_id', $id)->value('deleted'), 'still deleted');

        // the deleter restores it
        [$status, $body] = $this->send($deleter, 'POST', "api/recently-deleted/{$typeKey}/{$id}/restore");
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame([$typeKey, $id], [$body['result']['type'] ?? null, $body['result']['id'] ?? null]);
        $row = DB::table($table)->where('record_id', $id)->first();
        $this->assertFalse((bool) $row->deleted, 'live again');
        $this->assertTrue(Schema::hasColumn($table, 'deleted_by'), "{$table} records who deleted a row");
        $this->assertNull($row->deleted_by, 'deleted by no one once restored');
    }

    /** @return array<string, mixed>|null the list's item for $type/$id as $user sees it */
    private function listed(string $user, string $type, string $id): ?array
    {
        [$status, $body] = $this->send($user, 'GET', self::LIST);
        $this->assertSame(200, $status, "{$user} lists: ".json_encode($body));
        foreach ($body['result']['items'] ?? [] as $item) {
            if (($item['type'] ?? null) === $type && ($item['id'] ?? null) === $id) {
                return $item;
            }
        }

        return null;
    }

    /** @return array{0: int, 1: mixed} status, decoded body */
    private function send(string $user, string $method, string $uri): array
    {
        self::flushCaches();
        self::forgetUser();
        $server = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token($user),
            'REMOTE_ADDR' => '10.9.0.'.(++$this->sent % 250 + 1),
        ];
        $response = $this->call($method, '/'.$uri, [], [], [], $server);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }
}
