<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

require_once __DIR__.'/../../Support/CapturesLogs.php';
require_once __DIR__.'/../../Support/ContractUser.php';
require_once __DIR__.'/../../Support/RefreshDatabaseWithProbeTables.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Core\Tests\Support\RefreshDatabaseWithProbeTables;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/**
 * MiniAppBase's create, update and delete (MUT8-CORE, 2026-12-08: their mutation survivors): a
 * create needs the app's `<prefix>.create` permission (a system user and an admin of the user's
 * home partition need none) and a refused one stores nothing; an update or delete needs the
 * record rule's access; each refusal is the 403 its message names and is logged as a failure with
 * the plugin, the user and the error (the record for update and delete); each success is logged
 * with the plugin, the record and the user (a create also with its partition). The permission
 * prefix is the plugin id without '-mini-app', dashes as underscores.
 */
class MiniAppWritesAreCheckedAndLoggedTest extends TestCase
{
    use CapturesLogs;
    use RefreshDatabaseWithProbeTables;

    protected function probeTables(): array
    {
        return ['write_probe_items' => function (Blueprint $table) {
            $table->string('record_id')->primary();
            $table->string('partition_id')->nullable();
            $table->string('name');
            $table->boolean('is_public')->default(false);
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->boolean('deleted')->default(false);
            $table->string('deleted_by')->nullable();
            $table->string('source_plugin')->nullable();
            $table->string('source_record_id')->nullable();
            $table->timestamps();
        }];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $request = Request::create('/api/write-probes', 'POST');
        $request->attributes->set(PartitionContext::ATTRIBUTE, 'p-a');
        $this->app->instance('request', $request);

        $this->captureLogs();
    }

    public function test_the_permission_prefix_is_the_plugin_id_without_mini_app_and_with_underscores(): void
    {
        $this->assertSame('write_probe', $this->plugin()->getPermissionPrefix());
        $this->assertSame('write_probe.export', $this->plugin()->getPermissionName('export'));
        $this->assertSame('private_messages', $this->plugin('private-messages-mini-app')->getPermissionPrefix());
        $this->assertSame('tasks', $this->plugin('tasks')->getPermissionPrefix());
    }

    public function test_a_create_without_the_create_permission_is_refused_stores_nothing_and_is_logged(): void
    {
        // an admin of another partition only, holding every other permission of the app
        $member = new ContractUser('u-member', 'p-a', adminOf: ['p-b'], permissions: ['write_probe.read', 'write_probe.update', 'create']);

        try {
            $this->plugin()->createDataItem(['name' => 'New'], $member);
            $this->fail('the create was not refused');
        } catch (AccessDeniedHttpException $e) {
            $this->assertSame('Permission denied: cannot create data', $e->getMessage());
        }

        $this->assertSame(0, DB::table('write_probe_items')->count());
        $this->assertLoggedOnce('error', 'Failed to create data item', [
            'plugin' => 'write-probe-mini-app',
            'error' => 'Permission denied: cannot create data',
            'user_id' => 'u-member',
        ]);
        $this->assertNotLogged('Data item created');
    }

    public function test_a_create_with_the_permission_is_stored_in_the_request_partition_and_logged(): void
    {
        $member = new ContractUser('u-member', 'p-a', permissions: ['write_probe.create']);

        $item = $this->plugin()->createDataItem(['name' => 'New', 'partition_id' => 'p-b'], $member);

        $row = DB::table('write_probe_items')->where('record_id', $item->record_id)->first();
        $this->assertNotNull($row);
        $this->assertSame('p-a', $row->partition_id);
        $this->assertSame('u-member', $row->created_by);
        $this->assertLoggedOnce('info', 'Data item created', [
            'plugin' => 'write-probe-mini-app',
            'entity_id' => $item->record_id,
            'user_id' => 'u-member',
            'partition_id' => 'p-a',
        ]);
        $this->assertNotLogged('Failed to create data item');
    }

    public function test_a_system_user_and_the_home_partitions_admin_create_without_the_permission(): void
    {
        $this->plugin()->createDataItem(['name' => 'By system'], new ContractUser('u-system', 'p-x', system: true));
        $this->plugin()->createDataItem(['name' => 'By admin'], new ContractUser('u-admin', 'p-a', adminOf: ['p-a']));

        $this->assertSame(['By admin', 'By system'], DB::table('write_probe_items')->orderBy('name')->pluck('name')->all());
    }

    public function test_a_create_the_rules_refuse_is_logged_and_stores_nothing(): void
    {
        $member = new ContractUser('u-member', 'p-a', permissions: ['write_probe.create']);

        try {
            $this->plugin()->createDataItem(['is_public' => true], $member);
            $this->fail('the create was not refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }

        $this->assertSame(0, DB::table('write_probe_items')->count());
        $warnings = $this->loggedContexts('warning', 'Data validation failed');
        $this->assertCount(1, $warnings);
        $this->assertSame('write-probe-mini-app', $warnings[0]['plugin']);
        $this->assertArrayHasKey('name', $warnings[0]['errors']);
        $this->assertTrue($warnings[0]['data']['is_public']);
        $this->assertLoggedOnce('error', 'Failed to create data item', ['user_id' => 'u-member']);
    }

    public function test_an_update_without_access_is_refused_changes_nothing_and_is_logged(): void
    {
        $item = $this->stored('u-owner');
        $member = new ContractUser('u-member', 'p-a', permissions: ['write_probe.update']);

        try {
            $this->plugin()->updateDataItem($item, ['name' => 'Taken'], $member);
            $this->fail('the update was not refused');
        } catch (AccessDeniedHttpException $e) {
            $this->assertSame('Permission denied: cannot access this data', $e->getMessage());
        }

        $this->assertSame('Original', DB::table('write_probe_items')->where('record_id', $item->record_id)->value('name'));
        $this->assertLoggedOnce('error', 'Failed to update data item', [
            'plugin' => 'write-probe-mini-app',
            'entity_id' => $item->record_id,
            'error' => 'Permission denied: cannot access this data',
            'user_id' => 'u-member',
        ]);
        $this->assertNotLogged('Data item updated');
    }

    public function test_the_owners_update_is_saved_and_logged(): void
    {
        $item = $this->stored('u-owner');

        $this->assertTrue($this->plugin()->updateDataItem($item, ['name' => 'Renamed'], new ContractUser('u-owner', 'p-a')));

        $row = DB::table('write_probe_items')->where('record_id', $item->record_id)->first();
        $this->assertSame('Renamed', $row->name);
        $this->assertSame('u-owner', $row->updated_by);
        $this->assertLoggedOnce('info', 'Data item updated', [
            'plugin' => 'write-probe-mini-app',
            'entity_id' => $item->record_id,
            'user_id' => 'u-owner',
        ]);
        $this->assertNotLogged('Failed to update data item');
    }

    public function test_a_delete_without_access_is_refused_keeps_the_record_and_is_logged(): void
    {
        $item = $this->stored('u-owner', public: true);
        $member = new ContractUser('u-member', 'p-a', permissions: ['write_probe.delete']);

        try {
            $this->plugin()->deleteDataItem($item, $member);
            $this->fail('the delete was not refused');
        } catch (AccessDeniedHttpException $e) {
            $this->assertSame('Permission denied: cannot delete this data', $e->getMessage());
        }

        $this->assertFalse((bool) DB::table('write_probe_items')->where('record_id', $item->record_id)->value('deleted'));
        $this->assertLoggedOnce('error', 'Failed to delete data item', [
            'plugin' => 'write-probe-mini-app',
            'entity_id' => $item->record_id,
            'error' => 'Permission denied: cannot delete this data',
            'user_id' => 'u-member',
        ]);
        $this->assertNotLogged('Data item deleted');
    }

    public function test_the_owners_delete_is_a_soft_delete_by_them_and_is_logged(): void
    {
        $item = $this->stored('u-owner');

        $this->assertTrue($this->plugin()->deleteDataItem($item, new ContractUser('u-owner', 'p-a')));

        $row = DB::table('write_probe_items')->where('record_id', $item->record_id)->first();
        $this->assertTrue((bool) $row->deleted);
        $this->assertSame('u-owner', $row->deleted_by);
        $this->assertLoggedOnce('info', 'Data item deleted', [
            'plugin' => 'write-probe-mini-app',
            'entity_id' => $item->record_id,
            'user_id' => 'u-owner',
        ]);
        $this->assertNotLogged('Failed to delete data item');
    }

    private function stored(string $owner, bool $public = false): WriteProbeItem
    {
        DB::table('write_probe_items')->insert([
            'record_id' => 'item-1', 'partition_id' => 'p-a', 'name' => 'Original', 'is_public' => $public,
            'created_by' => $owner, 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $item = WriteProbeItem::withoutGlobalScopes()->find('item-1');
        $this->assertInstanceOf(WriteProbeItem::class, $item);

        return $item;
    }

    private function plugin(string $id = 'write-probe-mini-app'): MiniAppBase
    {
        $plugin = new class extends MiniAppBase
        {
            protected $pluginName = 'Write probes';

            public function setId(string $id): void
            {
                $this->pluginId = $id;
            }

            public function getDataModel(): string
            {
                return WriteProbeItem::class;
            }

            public function getValidationRules(): array
            {
                // as the modules' plugins list them: validated() keeps only the rules' fields
                return [
                    'partition_id' => 'sometimes|string|max:36',
                    'name' => 'required|string|max:50',
                    'is_public' => 'boolean',
                    'created_by' => 'sometimes|string|max:36',
                    'updated_by' => 'nullable|string|max:36',
                ];
            }
        };
        $plugin->setId($id);

        return $plugin;
    }
}

class WriteProbeItem extends BaseEntity
{
    protected $table = 'write_probe_items';

    protected $fillable = ['record_id', 'partition_id', 'name', 'is_public', 'created_by', 'updated_by', 'source_plugin', 'source_record_id'];

    protected $casts = ['is_public' => 'boolean'];
}
