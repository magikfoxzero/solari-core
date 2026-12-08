<?php

namespace NewSolari\Core\Tests\Feature\Deletion;

require_once __DIR__.'/../../Property/Support/TenantWorld.php';
require_once __DIR__.'/../../Property/Support/RouteSweep.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Deletion\RecentlyDeleted;
use NewSolari\Core\Tests\Property\Support\RouteSweep;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A deleted system tag or system folder is listed in "Recently deleted", and restored from it, for
 * system users only (the owner's decision of 2026-12-07, TAGKIND-7; coverage/core.md CORE-67): only
 * a system user may change or delete one (TagsPlugin::systemTagRefusal(),
 * FoldersPlugin::systemFolderRefusal()), so only a system user may bring one back. The same holds
 * for a folder whose deletion took a system folder with it (a system user deleted a member's folder
 * holding one): its restore would bring the system folder back, and no one else may delete such a
 * folder either.
 *
 * Until then the rule was the owner's, the deleter's, the partition admins' and system users'
 * (RecentlyDeleted::query()), with no exception: the member who owned a system tag (its creator)
 * and the partition's admins listed it once a system user had deleted it, and restored it.
 *
 * Each case deletes through the module's own DELETE route as the system user (the real HTTP kernel,
 * an RS256 JWT: RouteSweep). Listed and restorable stay one rule: whoever does not list it gets, for
 * its restore, the answer of a record that never existed.
 */
class RecentlyDeletedSystemRecordsTest extends TestCase
{
    use RefreshDatabase;
    use RouteSweep;

    private const LIST = 'api/recently-deleted';

    /** type (RecentlyDeleted::TYPES) => the module's own DELETE route of one record */
    private const DELETE_ROUTES = [
        'tags' => 'api/tags/{id}',
        'folders' => 'api/folders/{id}',
    ];

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    /** @return array<string, array{0: string}> */
    public static function types(): array
    {
        return ['a system tag' => ['tags'], 'a system folder' => ['folders']];
    }

    #[Test]
    #[DataProvider('types')]
    public function test_a_deleted_system_record_is_listed_and_restored_for_system_users_only(string $typeKey): void
    {
        $table = $this->table($typeKey);
        $id = TenantWorld::rowId(TenantWorld::A, $table);
        // a member of A created it; the platform made it a system record (is_system: code only)
        DB::table($table)->where('record_id', $id)->update([
            'created_by' => TenantWorld::userId('a_member'), 'is_system' => true, 'is_public' => true, 'deleted' => false,
        ]);

        $this->deleteAs('system', $typeKey, $id);

        foreach (['a_member' => 'its owner', 'a_admin' => 'the partition\'s admin'] as $user => $who) {
            $this->assertNull($this->listed($user, $typeKey, $id), "not listed for {$who}");
            $this->assertRestoreAnswersAsUnknown($user, $typeKey, $id, $who);
        }
        $this->assertTrue((bool) DB::table($table)->where('record_id', $id)->value('deleted'), 'still deleted');

        $this->assertNotNull($this->listed('system', $typeKey, $id), 'listed for the system user');
        $this->restoreAs('system', $typeKey, $id);
        $this->assertFalse((bool) DB::table($table)->where('record_id', $id)->value('deleted'), 'live again');
    }

    /** The rule is the kind's: a member's own record of the type is hers to see and restore, as before. */
    #[Test]
    #[DataProvider('types')]
    public function test_a_members_own_record_of_the_type_is_still_hers_to_restore(string $typeKey): void
    {
        $table = $this->table($typeKey);
        $id = TenantWorld::rowId(TenantWorld::A, $table);
        DB::table($table)->where('record_id', $id)->update([
            'created_by' => TenantWorld::userId('a_member'), 'is_system' => false, 'deleted' => false,
        ]);

        $this->deleteAs('a_member', $typeKey, $id);

        $this->assertNotNull($this->listed('a_member', $typeKey, $id), 'listed for its owner');
        $this->assertNotNull($this->listed('a_admin', $typeKey, $id), 'and for the partition\'s admin');
        $this->restoreAs('a_member', $typeKey, $id);
        $this->assertFalse((bool) DB::table($table)->where('record_id', $id)->value('deleted'), 'live again');
    }

    /**
     * A member's folder holding a system folder: only a system user may delete it (its delete takes
     * the system folder: systemFolderRefusal()), and only a system user lists and restores it.
     */
    #[Test]
    public function test_a_folder_whose_deletion_took_a_system_folder_is_restored_by_system_users_only(): void
    {
        $parent = TenantWorld::rowId(TenantWorld::A, 'folders');
        DB::table('folders')->where('record_id', $parent)->update([
            'created_by' => TenantWorld::userId('a_member'), 'is_system' => false, 'deleted' => false, 'parent_folder_id' => null,
        ]);
        $child = TenantWorld::uuid('system-subfolder');
        $row = (array) DB::table('folders')->where('record_id', $parent)->first();
        DB::table('folders')->insert(array_merge($row, [
            'record_id' => $child, 'name' => 'Platform subfolder', 'parent_folder_id' => $parent, 'is_system' => true, 'is_public' => true,
        ]));

        $this->deleteAs('system', 'folders', $parent);
        $this->assertTrue((bool) DB::table('folders')->where('record_id', $child)->value('deleted'), 'the subfolder went with it');

        foreach (['a_member' => 'its owner', 'a_admin' => 'the partition\'s admin'] as $user => $who) {
            $this->assertNull($this->listed($user, 'folders', $parent), "not listed for {$who}");
            $this->assertNull($this->listed($user, 'folders', $child), "nor the subfolder, for {$who}");
            $this->assertRestoreAnswersAsUnknown($user, 'folders', $parent, $who);
        }
        $this->assertTrue((bool) DB::table('folders')->where('record_id', $child)->value('deleted'), 'the system folder still deleted');

        $this->assertNotNull($this->listed('system', 'folders', $parent), 'listed for the system user');
        $this->restoreAs('system', 'folders', $parent);
        $this->assertFalse((bool) DB::table('folders')->where('record_id', $parent)->value('deleted'), 'live again');
        $this->assertFalse((bool) DB::table('folders')->where('record_id', $child)->value('deleted'), 'with its system subfolder');
    }

    private function table(string $typeKey): string
    {
        $type = RecentlyDeleted::types()[$typeKey] ?? null;
        $this->assertNotNull($type, "{$typeKey} is a listed type core serves");

        return $type->table;
    }

    private function deleteAs(string $user, string $typeKey, string $id): void
    {
        [$status, $body] = $this->send($user, 'DELETE', str_replace('{id}', $id, self::DELETE_ROUTES[$typeKey]));
        $this->assertSame(200, $status, "{$user} deletes {$typeKey} {$id}: ".json_encode($body));
        $this->assertTrue((bool) DB::table($this->table($typeKey))->where('record_id', $id)->value('deleted'), 'deleted');
    }

    private function restoreAs(string $user, string $typeKey, string $id): void
    {
        [$status, $body] = $this->send($user, 'POST', "api/recently-deleted/{$typeKey}/{$id}/restore");
        $this->assertSame(200, $status, "{$user} restores {$typeKey} {$id}: ".json_encode($body));
        $this->assertSame([$typeKey, $id], [$body['result']['type'] ?? null, $body['result']['id'] ?? null]);
    }

    private function assertRestoreAnswersAsUnknown(string $user, string $typeKey, string $id, string $who): void
    {
        $this->assertSame(
            $this->send($user, 'POST', "api/recently-deleted/{$typeKey}/".TenantWorld::uuid('never|'.$typeKey).'/restore'),
            $this->send($user, 'POST', "api/recently-deleted/{$typeKey}/{$id}/restore"),
            "{$who}'s restore answers as one of a record that never existed"
        );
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
            'REMOTE_ADDR' => '10.9.1.'.(++$this->sent % 250 + 1),
        ];
        $response = $this->call($method, '/'.$uri, [], [], [], $server);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }
}
