<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

require_once __DIR__.'/../../Support/CapturesLogs.php';
require_once __DIR__.'/../../Support/ContractUser.php';
require_once __DIR__.'/../../Support/ListProbe.php';

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Entity\Models\EntityTypeRegistry;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Core\Tests\Support\ListProbe;
use NewSolari\Core\Tests\Support\ListProbeItem;
use NewSolari\Core\Tests\Support\ListProbePlugin;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * What a mini-app's list holds (MiniAppBase::getDataQuery() and applyVisibilityScope(); MUT8-CORE,
 * 2026-12-08: their mutation survivors):
 *
 *  - one partition only: the one the caller names (`_partition_context`, a non-empty string), else
 *    the request's validated one, else the user's home;
 *  - a system user and an admin of that partition list all of it; anyone else their own, the
 *    public and what is shared with them by a live share (not deleted, not expired) - also in a
 *    plugin's own query that joins another table (the scope's columns are the table's own);
 *  - a folder filter lists the records linked to a readable folder in either direction under any
 *    of the model's types (the plugin's, the registry's, every morph alias) and no other type; an
 *    empty one is no filter; an unreadable folder lists nothing, logs who asked, reads no further
 *    filter;
 *  - records a meta-app created are hidden when the request or the partition's setting says so,
 *    unless all sources are asked for; a flag that is not a boolean is a 422 naming it;
 *  - filters: a non-scalar one is skipped, the rest still apply; search goes to the plugin;
 *  - an export limit (an int above 0) limits the rows;
 *  - a denial of access to a record whose privacy field is unset logs it as not public;
 *  - escapeLikePattern() escapes \ % and _.
 */
class MiniAppListQueryRulesTest extends TestCase
{
    use CapturesLogs;
    use RefreshDatabase;

    /** @var array<string, class-string> */
    private array $morphMap = [];

    protected function setUp(): void
    {
        parent::setUp();

        ListProbe::createTable();
        IdentityPartition::create(['record_id' => 'p-a', 'name' => 'List rules A']);
        foreach (['u-member', 'u-other'] as $id) { // record_shares' user columns are keys
            IdentityUser::create([
                'record_id' => $id, 'partition_id' => 'p-a', 'username' => str_replace('-', '_', $id).'_list',
                'email' => $id.'@example.com', 'password_hash' => 'password', 'is_active' => true,
            ]);
        }
        $this->morphMap = Relation::morphMap();
        Relation::morphMap(['list_probe_item' => ListProbeItem::class, 'list_probe_entry' => ListProbeItem::class]);
        $this->app->instance('request', Request::create('/api/list-probes'));
        $this->captureLogs();
    }

    protected function tearDown(): void
    {
        Relation::morphMap($this->morphMap, false);
        EntityTypeRegistry::clearAllCaches();
        parent::tearDown();
    }

    public function test_a_member_lists_own_public_and_live_shared_records_of_the_partition(): void
    {
        $this->row('Mine', 'u-member');
        $this->row('Theirs, private', 'u-other');
        $this->row('Theirs, public', 'u-other', true);
        $this->shareWithMember($this->row('Shared', 'u-other'));
        $this->shareWithMember($this->row('Shared until tomorrow', 'u-other'), ['expires_at' => now()->addDay()]);
        $this->shareWithMember($this->row('Share withdrawn', 'u-other'), ['deleted' => true]);
        $this->shareWithMember($this->row('Share expired', 'u-other'), ['expires_at' => now()->subMinute()]);
        $this->row('Mine, in B', 'u-member', true, 'p-b');

        $this->assertSame(['Mine', 'Shared', 'Shared until tomorrow', 'Theirs, public'], $this->names(ListProbePlugin::make()->getDataQuery($this->member())));
        $this->assertSame(['Mine', 'Shared', 'Shared until tomorrow', 'Theirs, public'], $this->names(ListProbePlugin::make()->joinedListQuery($this->member(), 'p-a')),
            "a plugin's own query joining another table");
    }

    public function test_a_system_user_and_a_partition_admin_list_the_whole_partition_and_only_it(): void
    {
        $this->row('Mine', 'u-member');
        $this->row('Theirs, private', 'u-other');
        $this->row('In B', 'u-other', true, 'p-b');

        foreach (['system user' => $this->system(), 'partition admin' => new ContractUser('u-admin', 'p-a', adminOf: ['p-a'])] as $who => $user) {
            $this->assertSame(['Mine', 'Theirs, private'], $this->names(ListProbePlugin::make()->getDataQuery($user)), $who);
        }
    }

    public function test_the_partition_is_the_named_one_else_the_requests_else_home(): void
    {
        $this->row('In A', 'u-other');
        $this->row('In B', 'u-other', false, 'p-b');
        $this->row('In C', 'u-other', false, 'p-c');
        $plugin = ListProbePlugin::make();

        $this->assertSame(['In B'], $this->names($plugin->getDataQuery($this->system(), ['_partition_context' => 'p-b'])), 'named by the controller');
        foreach (['empty' => '', 'not a string' => 5, 'null' => null] as $case => $context) {
            $this->assertSame(['In A'], $this->names($plugin->getDataQuery($this->system(), ['_partition_context' => $context])), "$case: home");
        }

        $request = Request::create('/api/list-probes');
        $request->attributes->set(PartitionContext::ATTRIBUTE, 'p-b');
        $this->app->instance('request', $request);
        $this->assertSame(['In B'], $this->names($plugin->getDataQuery($this->system())), "the request's over home");
        // (the model's PartitionScope holds the request's partition too; without it, the query's own)
        $this->assertSame(['In C'], $this->names($plugin->getDataQuery($this->system(), [], 'p-c')->withoutGlobalScopes()), "the caller's over the request's");
    }

    public function test_a_folder_lists_what_is_linked_to_it_in_either_direction_under_any_of_the_models_types(): void
    {
        $folder = $this->folder('u-member', false);
        EntityTypeRegistry::create(['type_key' => 'list_probe_legacy', 'model_class' => ListProbeItem::class, 'table_name' => 'list_probe_items', 'display_name' => 'List probe', 'is_active' => true]);
        EntityTypeRegistry::clearAllCaches();
        $this->link('folder', $folder, 'list_probe', $this->row('Under the plugin type', 'u-member'));
        $this->link('list_probe_item', $this->row('Linking to the folder', 'u-member'), 'folders', $folder);
        $this->link('folder', $folder, 'list_probe_entry', $this->row('Under the second alias', 'u-member'));
        $this->link('folder', $folder, 'list_probe_legacy', $this->row('Under the registry type', 'u-member'));
        $this->link('folder', $folder, 'note', $this->row('A note with the same id', 'u-member'));
        $this->row('Not in the folder', 'u-member');

        $this->assertSame(
            ['Linking to the folder', 'Under the plugin type', 'Under the registry type', 'Under the second alias'],
            $this->names(ListProbePlugin::make()->getDataQuery($this->member(), ['folder_id' => $folder])),
        );
        $this->assertCount(6, $this->names(ListProbePlugin::make()->getDataQuery($this->member(), ['folder_id' => ''])), 'an empty folder_id is no filter');
    }

    public function test_an_unreadable_folder_lists_nothing_logs_who_asked_and_reads_no_further_filter(): void
    {
        $this->row('Mine', 'u-member');
        $theirs = $this->folder('u-other', false);

        $query = ListProbePlugin::make()->getDataQuery($this->member(), ['folder_id' => $theirs, 'exclude_meta_app' => 'maybe']);

        $this->assertSame([], $this->names($query));
        $this->assertSame([['folder_id' => $theirs, 'user_id' => 'u-member']],
            $this->loggedContexts('debug', 'Folder filter denied: folder not found, wrong partition or access denied'));
    }

    public function test_meta_app_records_are_hidden_when_asked_or_set_unless_all_sources_are_asked_for(): void
    {
        $this->row('Native', 'u-member');
        $this->row('From a meta-app', 'u-member', false, 'p-a', ['source_plugin' => 'investigations']);
        $plugin = ListProbePlugin::make();
        $both = ['From a meta-app', 'Native'];

        $this->assertSame($both, $this->names($plugin->getDataQuery($this->member())), 'the partition setting off');
        $this->assertSame(['Native'], $this->names($plugin->getDataQuery($this->member(), ['exclude_meta_app' => 'true'])), 'asked');
        $plugin->excludeMetaAppSetting = true;
        $this->assertSame(['Native'], $this->names($plugin->getDataQuery($this->member())), 'the partition setting on');
        $this->assertSame($both, $this->names($plugin->getDataQuery($this->member(), ['include_all_sources' => 'true'])), 'all sources asked for');
        $this->assertSame($both, $this->names($plugin->getDataQuery($this->member(), ['exclude_meta_app' => 'false'])), 'the request over the setting');

        try {
            $plugin->getDataQuery($this->member(), ['exclude_meta_app' => 'maybe']);
            $this->fail('a flag that is not a boolean was read');
        } catch (ValidationException $e) {
            $this->assertSame(['exclude_meta_app' => ['The exclude_meta_app filter must be true or false.']], $e->errors());
        }
    }

    public function test_a_non_scalar_filter_is_skipped_the_rest_apply_and_search_goes_to_the_plugin(): void
    {
        $this->row('Alpha', 'u-member');
        $this->row('Beta', 'u-member');
        $plugin = ListProbePlugin::make();

        $this->assertSame(['Alpha'], $this->names($plugin->getDataQuery($this->member(), ['tagline' => ['x'], 'name' => 'Alpha'])));
        $this->assertSame(['Alpha'], $this->names($plugin->getDataQuery($this->member(), ['search' => 'Alp'])));
    }

    public function test_an_export_limit_above_zero_limits_the_rows(): void
    {
        foreach (['One', 'Two', 'Three'] as $name) {
            $this->row($name, 'u-member');
        }
        $plugin = ListProbePlugin::make();

        $this->assertCount(2, $this->names($plugin->getDataQuery($this->member(), ['_export_limit' => 2])));
        foreach (['zero' => 0, 'not an int' => '2'] as $case => $limit) {
            $this->assertCount(3, $this->names($plugin->getDataQuery($this->member(), ['_export_limit' => $limit])), $case);
        }
    }

    public function test_a_denial_logs_a_record_with_no_privacy_value_as_not_public(): void
    {
        $item = new ListProbeItem;
        $item->forceFill(['record_id' => 'r-unset', 'partition_id' => 'p-a', 'created_by' => 'u-other']);

        $this->assertFalse(ListProbePlugin::make()->checkDataAccess($item, $this->member()));

        $contexts = $this->loggedContexts('debug', 'Data access denied');
        $this->assertCount(1, $contexts);
        $this->assertFalse($contexts[0]['is_public']);
    }

    public function test_like_patterns_escape_backslash_percent_and_underscore(): void
    {
        $this->assertSame('50\\%\\_a\\\\b', ListProbePlugin::make()->likePattern('50%_a\\b'));
    }

    private function member(): ContractUser
    {
        return new ContractUser('u-member', 'p-a');
    }

    private function system(): ContractUser
    {
        return new ContractUser('u-sys', 'p-a', system: true);
    }

    /** @param  array<string, mixed>  $extra */
    private function row(string $name, string $by, bool $public = false, string $partition = 'p-a', array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table(ListProbe::TABLE)->insert($extra + [
            'record_id' => $id, 'partition_id' => $partition, 'name' => $name, 'is_public' => $public,
            'created_by' => $by, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** @param  array<string, mixed>  $extra */
    private function shareWithMember(string $recordId, array $extra = []): void
    {
        DB::table('record_shares')->insert($extra + [
            'record_id' => (string) Str::uuid(), 'shareable_type' => (new ListProbeItem)->getMorphClass(), 'shareable_id' => $recordId,
            'shared_with_user_id' => 'u-member', 'permission' => 'read', 'shared_by' => 'u-other', 'partition_id' => 'p-a',
            'created_by' => 'u-other', 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function folder(string $by, bool $public): string
    {
        $id = (string) Str::uuid();
        DB::table('folders')->insert([
            'record_id' => $id, 'partition_id' => 'p-a', 'name' => 'Folder '.substr($id, 0, 8), 'path' => '/'.$id,
            'created_by' => $by, 'is_public' => $public, 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function link(string $sourceType, string $sourceId, string $targetType, string $targetId): void
    {
        DB::table('entity_relationships')->insert([
            'record_id' => (string) Str::uuid(), 'source_type' => $sourceType, 'source_id' => $sourceId,
            'target_type' => $targetType, 'target_id' => $targetId, 'relationship_type' => 'contains',
            'partition_id' => 'p-a', 'priority' => 0, 'is_primary' => false, 'deleted' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @param  Builder<ListProbeItem>  $query
     * @return list<string>
     */
    private function names(Builder $query): array
    {
        $names = array_map(static fn (mixed $name): string => (string) $name, $query->pluck('list_probe_items.name')->all());
        sort($names);

        return $names;
    }
}
