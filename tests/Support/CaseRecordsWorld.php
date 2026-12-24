<?php

namespace NewSolari\Core\Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;

/**
 * An investigation, records made from it, and the people around them, for the tests of
 * NewSolari\Core\Deletion\MadeFromRecords in webos and in the investigations service.
 *
 * Cast (partition dc-p1): ann owns case-1; ben is another member; cat administers the partition;
 * sys is a system user; far is in dc-p2. Members hold every type's read, create, update and delete
 * permission unless a test takes one away. Not autoloaded: require_once it.
 */
trait CaseRecordsWorld
{
    protected const SOURCE = 'investigations-meta-app';

    /** The types both forms can delete along with a case => one record's own columns. */
    protected const DELETABLE = [
        'entities' => ['name' => 'x'],
        'events' => ['title' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01'],
        'hypotheses' => ['name' => 'x'],
        'inventory_objects' => ['name' => 'x'],
        'motives' => ['name' => 'x'],
        'notes' => ['title' => 'x', 'content' => 'x'],
        'people' => ['first_name' => 'x', 'last_name' => 'x'],
        'places' => ['name' => 'x'],
    ];

    /** Types always kept (a sample: those whose rows need no more columns). */
    protected const ALWAYS_KEPT = ['tasks' => ['title' => 'x'], 'tags' => ['name' => 'x'], 'budgets' => ['name' => 'x']];

    /** @var array<string, string> permission name => id */
    private array $permissionIds = [];

    private function cast(): void
    {
        foreach (['dc-p1', 'dc-p2'] as $partition) {
            IdentityPartition::create(['record_id' => $partition, 'name' => $partition, 'description' => 't']);
        }
        $all = ['investigations.read', 'investigations.delete'];
        foreach (array_keys(self::DELETABLE + self::ALWAYS_KEPT) as $type) {
            array_push($all, "{$type}.read", "{$type}.create", "{$type}.update", "{$type}.delete");
        }
        $this->user('ann', $all);
        $this->user('ben', $all);
        $this->user('cat', []);
        $group = Group::create(['record_id' => 'dc-admins', 'name' => 'Partition Admins', 'partition_id' => 'dc-p1', 'is_active' => true]);
        $group->assignPermission($this->permission('partitions.admin'));
        DB::table('identity_user_groups')->insert(['user_id' => 'cat', 'group_id' => 'dc-admins']);
        $this->user('sys', []);
        DB::table('identity_users')->where('record_id', 'sys')->update(['is_system_user' => true]);
        $this->user('far', $all, 'dc-p2');
        $this->makeCase('case-1', 'ann');
    }

    /** @param  list<string>  $permissions */
    private function user(string $id, array $permissions, string $partition = 'dc-p1'): void
    {
        $user = IdentityUser::create(['record_id' => $id, 'partition_id' => $partition, 'username' => "dc{$id}",
            'email' => "dc{$id}@example.com", 'password_hash' => 'password', 'is_active' => true]);
        foreach ($permissions as $name) {
            $user->assignPermission($this->permission($name));
        }
    }

    private function permission(string $name): string
    {
        return $this->permissionIds[$name] ??= DB::table('permissions')->where('name', $name)->value('record_id')
            ?? Permission::create(['record_id' => (string) Str::uuid(), 'name' => $name, 'description' => $name,
                'permission_type' => 'plugin', 'entity_type' => 'x'])->record_id;
    }

    private function revoke(string $user, string $permission): void
    {
        $revoked = DB::table('identity_user_permissions')->where('user_id', $user)->where('permission_id', $this->permission($permission))->delete();
        $this->assertSame(1, $revoked);
    }

    private function makeCase(string $id, string $owner, bool $public = false): void
    {
        Investigation::create(['record_id' => $id, 'title' => $id, 'case_number' => $id, 'partition_id' => 'dc-p1',
            'created_by' => $owner, 'is_public' => $public]);
    }

    /** A record made from $case, a row of its table. */
    private function made(string $table, string $id, string $owner, ?string $case = 'case-1', bool $public = false, string $partition = 'dc-p1', string $source = self::SOURCE): string
    {
        $row = ($table === 'tags' ? ['name' => $id] : []) + (self::DELETABLE + self::ALWAYS_KEPT)[$table] + [
            'record_id' => $id, 'partition_id' => $partition, 'created_by' => $owner, 'updated_by' => $owner, 'is_public' => $public,
            'deleted' => false, 'source_plugin' => $case === null ? null : $source, 'source_record_id' => $case,
            'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table($table)->insert(array_intersect_key($row, array_flip(Schema::getColumnListing($table))));

        return $id;
    }

    private function share(string $type, string $id, string $with, string $permission): void
    {
        DB::table('record_shares')->insert(['record_id' => (string) Str::uuid(), 'shareable_type' => $type, 'shareable_id' => $id,
            'shared_with_user_id' => $with, 'shared_by' => 'ben', 'permission' => $permission, 'partition_id' => 'dc-p1', 'created_by' => 'ben', 'deleted' => false,
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function send(string $method, string $as, string $url, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->authenticateAs(IdentityUser::withoutGlobalScopes()->findOrFail($as), $as === 'far' ? 'dc-p2' : 'dc-p1')->json($method, $url, $data);
    }

    private function deleteCase(string $as, string $query = '', string $id = 'case-1'): TestResponse
    {
        return $this->send('DELETE', $as, "/api/investigations/{$id}{$query}");
    }

    private function live(string $table, string $id): bool
    {
        $row = DB::table($table)->where('record_id', $id)->first();
        $this->assertNotNull($row, "{$table} {$id} is in its table");

        return ! $row->deleted;
    }

    /** @return array{0: mixed, 1: mixed} */
    private function counts(TestResponse $response): array
    {
        $response->assertOk();

        return [$response->json('result.records_deleted'), $response->json('result.records_kept')];
    }
}
