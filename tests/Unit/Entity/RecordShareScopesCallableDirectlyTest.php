<?php

namespace NewSolari\Core\Tests\Unit\Entity;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Entity\Models\RecordShare;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The public scopes of RecordShare are part of its interface: each is called here directly, from
 * outside the model, and the rows it selects are checked. Made protected, the call would go through
 * Model::__call to the query builder, which has no such method (BadMethodCallException); the builder's
 * own ->forUser() etc. work either way, so only a direct call tells the two apart. (REVIEW8-FIXES,
 * 2026-12-12; MUT-8.md "Who can reach a method": a public method can be called directly.)
 */
class RecordShareScopesCallableDirectlyTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function methods(): array
    {
        $names = [
            'RecordShare::scopeForUser', 'RecordShare::scopeActive', 'RecordShare::scopeForEntity', 'RecordShare::scopeWithPermission',
        ];

        return array_combine($names, array_map(fn (string $n): array => [$n], $names));
    }

    #[Test]
    #[DataProvider('methods')]
    public function test_the_scope_is_callable_directly_and_selects_its_rows(string $name): void
    {
        $this->shares();
        [$class, $method] = explode('::', $name);
        $this->{'check'.$class.ucfirst($method)}();
    }

    /**
     * rs-1 notes/n-1 to u-a read; rs-2 notes/n-1 to u-b write; rs-3 notes/n-2 to u-a write, expired;
     * rs-4 tasks/n-1 to u-a read, deleted; rs-5 notes/n-3 to u-a write, expires in a day.
     */
    private function shares(): void
    {
        IdentityPartition::create(['record_id' => 'p-r8f', 'name' => 'Direct calls']);
        foreach (['u-a', 'u-b', 'u-owner'] as $id) {
            IdentityUser::create([
                'record_id' => $id, 'partition_id' => 'p-r8f', 'username' => str_replace('-', '_', $id).'_r8f',
                'email' => $id.'-r8f@example.com', 'password_hash' => 'password', 'is_active' => true,
            ]);
        }
        foreach ([
            ['rs-1', 'notes', 'n-1', 'u-a', 'read', null, false],
            ['rs-2', 'notes', 'n-1', 'u-b', 'write', null, false],
            ['rs-3', 'notes', 'n-2', 'u-a', 'write', now()->subDay(), false],
            ['rs-4', 'tasks', 'n-1', 'u-a', 'read', null, true],
            ['rs-5', 'notes', 'n-3', 'u-a', 'write', now()->addDay(), false],
        ] as [$id, $type, $entity, $with, $permission, $expires, $deleted]) {
            DB::table('record_shares')->insert([
                'record_id' => $id, 'shareable_type' => $type, 'shareable_id' => $entity, 'shared_with_user_id' => $with,
                'permission' => $permission, 'shared_by' => 'u-owner', 'expires_at' => $expires, 'partition_id' => 'p-r8f',
                'created_by' => 'u-owner', 'deleted' => $deleted, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** @return list<string> */
    private static function ids(Builder $query): array
    {
        return $query->withoutGlobalScopes()->orderBy('record_id')->pluck('record_id')->all();
    }

    private static function shareQuery(): Builder
    {
        return RecordShare::query()->withoutGlobalScopes();
    }

    private function checkRecordShareScopeForUser(): void
    {
        $query = self::shareQuery();
        $this->assertSame($query, (new RecordShare)->scopeForUser($query, 'u-a'));
        $this->assertSame(['rs-1', 'rs-3', 'rs-4', 'rs-5'], self::ids($query));
        $this->assertSame(['rs-2'], self::ids(self::shareQuery()->forUser('u-b')));
    }

    private function checkRecordShareScopeActive(): void
    {
        $query = self::shareQuery();
        $this->assertSame($query, (new RecordShare)->scopeActive($query));
        $this->assertSame(['rs-1', 'rs-2', 'rs-5'], self::ids($query));
        $this->assertSame(['rs-1', 'rs-2', 'rs-5'], self::ids(self::shareQuery()->active()));
    }

    private function checkRecordShareScopeForEntity(): void
    {
        $query = self::shareQuery();
        $this->assertSame($query, (new RecordShare)->scopeForEntity($query, 'notes', 'n-1'));
        $this->assertSame(['rs-1', 'rs-2'], self::ids($query));
        $this->assertSame(['rs-4'], self::ids(self::shareQuery()->forEntity('tasks', 'n-1')));
    }

    private function checkRecordShareScopeWithPermission(): void
    {
        $write = self::shareQuery();
        $this->assertSame($write, (new RecordShare)->scopeWithPermission($write, 'write'));
        $this->assertSame(['rs-2', 'rs-3', 'rs-5'], self::ids($write));
        $this->assertSame(['rs-1', 'rs-2', 'rs-3', 'rs-4', 'rs-5'], self::ids((new RecordShare)->scopeWithPermission(self::shareQuery(), 'read')));
    }
}
