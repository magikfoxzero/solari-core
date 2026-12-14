<?php

namespace NewSolari\Core\Tests\Feature\Security;

require_once __DIR__.'/../../Support/ContractUser.php';

use Illuminate\Cache\ArrayStore;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Plugin\PluginBase;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\Core\Security\TokenRevocation;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * Where a table or a store an access rule reads is missing, the rule refuses rather than allows
 * (MUT8-CORE, 2026-12-08: lines a coverage run of core's suite left unrun). A module service has
 * only its own packages' tables, so core's rules read the shared ones by name:
 *
 *  - a row is readable only by a user (anything else is refused before any rule);
 *  - without a record_shares table nothing is shared: a share holder reads nothing through it,
 *    while the owner still reads their own row;
 *  - without a folders table no folder filters a list (not even for its owner or a system user);
 *  - a token revocation the shared store does not take throws, so a logout cannot report success.
 */
class MissingTablesAndStoresRefuseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => 'p-a', 'name' => 'Missing tables A']);
        foreach (['u-member', 'u-other'] as $id) { // record_shares' user columns are keys
            IdentityUser::create([
                'record_id' => $id, 'partition_id' => 'p-a', 'username' => str_replace('-', '_', $id).'_mts',
                'email' => $id.'@example.com', 'password_hash' => 'password', 'is_active' => true,
            ]);
        }
    }

    public function test_a_row_is_readable_only_by_a_user(): void
    {
        $row = ['record_id' => 'r-public', 'partition_id' => 'p-a', 'created_by' => 'u-other', 'is_public' => true, 'deleted' => false];

        $this->assertTrue(RecordAccess::canReadRow($row, ['folder'], $this->member()), 'a public row of the partition');
        foreach (['no user' => null, 'a user id' => 'u-member', 'an array' => ['record_id' => 'u-member']] as $case => $notAUser) {
            $this->assertFalse(RecordAccess::canReadRow($row, ['folder'], $notAUser), $case);
            $this->assertFalse(RecordAccess::canReadRow((object) $row, ['folder'], $notAUser), "$case (a stdClass row)");
        }
    }

    public function test_without_a_record_shares_table_nothing_is_shared(): void
    {
        $shared = $this->folder('u-other');
        $this->share($shared, 'write');
        $notShared = $this->folder('u-other');
        $mine = $this->folder('u-member');
        $row = fn (string $id): object => DB::table('folders')->where('record_id', $id)->first() ?? new \stdClass;
        $this->assertTrue(RecordAccess::canReadRow($row($shared), ['folder'], $this->member()), 'shared, while the table is there');

        $sharedRow = $row($shared);
        $notSharedRow = $row($notShared);
        $mineRow = $row($mine);
        $this->tableIsMissing('record_shares');

        $this->assertFalse(RecordAccess::canReadRow($sharedRow, ['folder'], $this->member()), 'the share is not there to read');
        $this->assertFalse(RecordAccess::canReadRow($notSharedRow, ['folder'], $this->member()), 'never shared');
        $this->assertTrue(RecordAccess::canReadRow($mineRow, ['folder'], $this->member()), 'their own row needs no share');
    }

    public function test_without_a_folders_table_no_folder_filters_a_list(): void
    {
        $mine = $this->folder('u-member');
        $system = new ContractUser('u-sys', 'p-a', system: true);
        $this->assertTrue($this->folderReadable($mine, $this->member()), 'while the table is there');
        $this->assertTrue($this->folderReadable($mine, $system), 'while the table is there');

        $this->tableIsMissing('folders');

        $this->assertFalse($this->folderReadable($mine, $this->member()), 'its owner');
        $this->assertFalse($this->folderReadable($mine, $system), 'a system user');
    }

    public function test_a_revocation_the_shared_store_does_not_take_throws(): void
    {
        TokenRevocation::revoke('jti-taken', 60);
        $this->assertTrue(TokenRevocation::isRevoked('jti-taken'), 'a store that takes it');

        Cache::extend('refusing', fn () => Cache::repository(new RefusingStore));
        config(['cache.stores.'.TokenRevocation::STORE => ['driver' => 'refusing']]);
        app('cache')->forgetDriver(TokenRevocation::STORE);

        try {
            TokenRevocation::revoke('jti-refused', 60);
            $this->fail('a revocation the store did not take was reported done');
        } catch (\RuntimeException $e) {
            $this->assertSame('The token revocation could not be stored', $e->getMessage());
        }
        $this->assertFalse(TokenRevocation::isRevoked('jti-refused'));
    }

    private function member(): ContractUser
    {
        return new ContractUser('u-member', 'p-a');
    }

    /** Every later query that reads $table fails as a missing table does (a QueryException). */
    private function tableIsMissing(string $table): void
    {
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($table): void {
            if (preg_match('/\b(from|join)\s+[`"]?'.$table.'[`"]?(\s|$)/i', $sql) === 1) {
                throw new QueryException(DB::connection()->getName() ?? 'default', $sql, $bindings, new \PDOException("no such table: {$table}"));
            }
        });
    }

    private function folderReadable(string $folderId, IdentityUserContract $user): bool
    {
        $probe = new class extends PluginBase
        {
            protected $pluginId = 'missing-tables-probe';

            protected $pluginName = 'Missing tables probe';

            protected $pluginType = 'mini-app';

            public function readable(string $folderId, IdentityUserContract $user, ?string $partitionId): bool
            {
                return $this->canReadFolderRow($folderId, $user, $partitionId);
            }
        };

        return $probe->readable($folderId, $user, 'p-a');
    }

    private function folder(string $by): string
    {
        $id = (string) Str::uuid();
        DB::table('folders')->insert([
            'record_id' => $id, 'partition_id' => 'p-a', 'name' => 'Folder '.substr($id, 0, 8), 'path' => '/'.$id,
            'created_by' => $by, 'is_public' => false, 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function share(string $folderId, string $permission): void
    {
        DB::table('record_shares')->insert([
            'record_id' => (string) Str::uuid(), 'shareable_type' => 'folder', 'shareable_id' => $folderId,
            'shared_with_user_id' => 'u-member', 'permission' => $permission, 'shared_by' => 'u-other', 'partition_id' => 'p-a',
            'created_by' => 'u-other', 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

/** A cache store that takes nothing (a full or read-only shared store). */
class RefusingStore extends ArrayStore
{
    public function put($key, $value, $seconds)
    {
        return false;
    }
}
