<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * The `?folder_id=` list filter (MiniAppBase/MetaAppBase) reads the folder from the folders table
 * (PluginBase::canReadFolderRow) instead of the folders package's Folder model, which most
 * services do not install (identity's MiniAppFolderFilterTest: the 500 that caused). The rule is
 * the one the Folder-based check applied: system user, or a live folder of the partition that
 * the user administers, owns, that is public, or that is shared with them.
 */
class PluginFolderAccessTest extends TestCase
{
    use RefreshDatabase;

    private IdentityUser $owner;

    private IdentityUser $other;

    private object $plugin;

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => 'pfa-partition', 'name' => 'PFA']);
        IdentityPartition::create(['record_id' => 'pfa-elsewhere', 'name' => 'PFA elsewhere']);
        $this->owner = $this->user('pfa-owner');
        $this->other = $this->user('pfa-other');

        $this->plugin = new class extends MiniAppBase
        {
            protected $pluginId = 'pfa-mini-app';

            public function getDataModel(): string
            {
                return IdentityUser::class;
            }

            public function getValidationRules(): array
            {
                return [];
            }

            public function canRead(string $folderId, IdentityUserContract $user, ?string $partitionId): bool
            {
                return $this->canReadFolderRow($folderId, $user, $partitionId);
            }
        };
    }

    private function user(string $id): IdentityUser
    {
        return IdentityUser::create([
            'record_id' => $id,
            'partition_id' => 'pfa-partition',
            'username' => str_replace('-', '', $id),
            'email' => $id.'@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function folder(string $id, array $overrides = []): void
    {
        DB::table('folders')->insert($overrides + [
            'record_id' => $id,
            'name' => $id,
            'path' => '/'.$id,
            'partition_id' => 'pfa-partition',
            'created_by' => $this->owner->record_id,
            'is_public' => false,
            'deleted' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_the_owner_reads_their_private_folder_and_no_one_else_does(): void
    {
        $this->folder('pfa-private');

        $this->assertTrue($this->plugin->canRead('pfa-private', $this->owner, 'pfa-partition'));
        $this->assertFalse($this->plugin->canRead('pfa-private', $this->other, 'pfa-partition'));
    }

    public function test_a_public_folder_is_readable_in_its_partition(): void
    {
        $this->folder('pfa-public', ['is_public' => true]);

        $this->assertTrue($this->plugin->canRead('pfa-public', $this->other, 'pfa-partition'));
    }

    public function test_a_share_under_the_folder_morph_class_grants_read(): void
    {
        $this->folder('pfa-shared');
        DB::table('record_shares')->insert([
            'record_id' => 'pfa-share',
            'shareable_type' => 'folder',
            'shareable_id' => 'pfa-shared',
            'shared_with_user_id' => $this->other->record_id,
            'shared_by' => $this->owner->record_id,
            'permission' => 'read',
            'partition_id' => 'pfa-partition',
            'created_by' => $this->owner->record_id,
            'deleted' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertTrue($this->plugin->canRead('pfa-shared', $this->other, 'pfa-partition'));
    }

    public function test_a_deleted_or_foreign_folder_is_no_one_s_and_a_system_user_reads_any_live_one(): void
    {
        $this->folder('pfa-deleted', ['deleted' => true]);
        $this->folder('pfa-foreign', ['partition_id' => 'pfa-elsewhere', 'is_public' => true]);
        $system = $this->user('pfa-system');
        $system->setSystemUser(true);

        $this->assertFalse($this->plugin->canRead('pfa-deleted', $this->owner, 'pfa-partition'));
        $this->assertFalse($this->plugin->canRead('pfa-foreign', $this->owner, 'pfa-partition'));
        $this->assertFalse($this->plugin->canRead('pfa-deleted', $system, null));
        $this->assertTrue($this->plugin->canRead('pfa-foreign', $system, null));
        $this->assertFalse($this->plugin->canRead('', $system, null));
    }
}
