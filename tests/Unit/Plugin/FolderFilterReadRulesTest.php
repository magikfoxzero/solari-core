<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

require_once __DIR__.'/../../Support/ContractUser.php';

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Plugin\PluginBase;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Folders\Models\Folder;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * Whether a user may read the folder a list is filtered by (PluginBase::canReadFolderRow(), the
 * `?folder_id=` filter of every mini-app; MUT8-CORE, 2026-12-08: its mutation survivors):
 *
 *  - only a folder of the partition the list is asked in counts, for anyone but a system user:
 *    the user's own folder of their home partition does not, when the list is of another;
 *  - an empty id is never a folder (not even a row stored with one);
 *  - a share counts under the folder's morph class, and where no alias of folders is mapped (a
 *    service without the folders package, the case the method reads the table by name for) under
 *    'folder', the class's morph class where it is mapped; a share under 'folders' then does not.
 */
class FolderFilterReadRulesTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, class-string> */
    private array $morphMap = [];

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => 'p-a', 'name' => 'Folder filter A']);
        foreach (['u-member', 'u-other'] as $id) { // record_shares' user columns are keys
            IdentityUser::create([
                'record_id' => $id, 'partition_id' => 'p-a', 'username' => str_replace('-', '_', $id).'_ffr',
                'email' => $id.'@example.com', 'password_hash' => 'password', 'is_active' => true,
            ]);
        }
        $this->morphMap = Relation::morphMap();
    }

    protected function tearDown(): void
    {
        Relation::morphMap($this->morphMap, false);
        parent::tearDown();
    }

    public function test_only_a_folder_of_the_partition_asked_counts_except_for_a_system_user(): void
    {
        $mine = $this->folder(Str::uuid()->toString(), 'u-member', false);

        $this->assertTrue($this->readable($mine, $this->member(), 'p-a'));
        $this->assertFalse($this->readable($mine, $this->member(), 'p-b'), 'their own folder, but the list is of another partition');
        $this->assertTrue($this->readable($mine, new ContractUser('u-sys', 'p-x', system: true), 'p-b'), 'a system user: any partition');
    }

    public function test_an_empty_id_is_never_a_folder(): void
    {
        $this->folder('', 'u-member', true);

        $this->assertTrue((bool) DB::table('folders')->where('record_id', '')->exists(), 'a row stored with an empty id');
        $this->assertFalse($this->readable('', $this->member(), 'p-a'));
        $this->assertFalse($this->readable('', new ContractUser('u-sys', 'p-a', system: true), 'p-a'));
    }

    public function test_a_share_counts_under_folder_where_no_folder_alias_is_mapped(): void
    {
        $this->assertSame('folder', (new Folder)->getMorphClass(), "where it is mapped, 'folder' is the class's morph class");
        $shared = $this->folder(Str::uuid()->toString(), 'u-other', false);
        $this->share($shared, 'folder');
        $sharedAsFolders = $this->folder(Str::uuid()->toString(), 'u-other', false);
        $this->share($sharedAsFolders, 'folders');
        $this->assertTrue($this->readable($shared, $this->member(), 'p-a'), 'mapped');
        $this->assertFalse($this->readable($sharedAsFolders, $this->member(), 'p-a'), "mapped: not under 'folders'");

        Relation::morphMap(array_diff_key($this->morphMap, ['folder' => 0, 'folders' => 0]), false);
        $this->assertSame([], array_keys(Relation::morphMap(), Folder::class, true), 'no alias of folders');

        $this->assertTrue($this->readable($shared, $this->member(), 'p-a'), "unmapped: under 'folder'");
        $this->assertFalse($this->readable($sharedAsFolders, $this->member(), 'p-a'), "unmapped: not under 'folders'");
    }

    private function member(): ContractUser
    {
        return new ContractUser('u-member', 'p-a');
    }

    private function readable(string $folderId, IdentityUserContract $user, ?string $partitionId): bool
    {
        $probe = new class extends PluginBase
        {
            protected $pluginId = 'folder-filter-probe';

            protected $pluginName = 'Folder filter probe';

            protected $pluginType = 'mini-app';

            public function readable(string $folderId, IdentityUserContract $user, ?string $partitionId): bool
            {
                return $this->canReadFolderRow($folderId, $user, $partitionId);
            }
        };

        return $probe->readable($folderId, $user, $partitionId);
    }

    private function folder(string $id, string $by, bool $public): string
    {
        DB::table('folders')->insert([
            'record_id' => $id, 'partition_id' => 'p-a', 'name' => 'Folder '.($id === '' ? 'empty' : substr($id, 0, 8)), 'path' => '/'.$id,
            'created_by' => $by, 'is_public' => $public, 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function share(string $folderId, string $type): void
    {
        DB::table('record_shares')->insert([
            'record_id' => (string) Str::uuid(), 'shareable_type' => $type, 'shareable_id' => $folderId,
            'shared_with_user_id' => 'u-member', 'permission' => 'read', 'shared_by' => 'u-other', 'partition_id' => 'p-a',
            'created_by' => 'u-other', 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
