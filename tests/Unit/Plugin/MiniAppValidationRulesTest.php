<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

require_once __DIR__.'/../../Support/ContractUser.php';
require_once __DIR__.'/../../Support/ListProbe.php';

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Core\Tests\Support\ListProbe;
use NewSolari\Core\Tests\Support\ListProbeItem;
use NewSolari\Core\Tests\Support\ListProbeLooseItem;
use NewSolari\Core\Tests\Support\ListProbePlugin;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/**
 * What MiniAppBase::validateData() makes of a create's or an update's data, and how it scopes
 * `exists:` rules (MUT8-CORE, 2026-12-08: their mutation survivors):
 *
 *  - a create goes in the request's partition, else the one a system user names (a non-empty
 *    string), else the user's home;
 *  - record_id, created_by, updated_by and deleted_by in the data are ignored: the creator and
 *    updater are the user;
 *  - privacy is changed only by its owner, an admin or a system user, compared as booleans with the
 *    stored record of an update (no stored record, nothing to compare: a create, or an update given
 *    none); a create fills nothing from a stored record; a new record is private unless it says;
 *  - an update keeps partition_id, record_id, created_by and created_at out, and a field the rules
 *    make 'required' is 'sometimes' there (a stored null passes);
 *  - `exists:<table>,<column>` (exactly that) points into the partition for a table with a
 *    partition_id, in a rule string or list; identity_* tables, other rules, rule objects and
 *    longer exists rules are left as they are. A plugin may call it (protected).
 */
class MiniAppValidationRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        ListProbe::createTable();
        $this->app->instance('request', Request::create('/api/list-probes', 'POST'));
    }

    public function test_a_create_goes_in_the_requests_partition_else_the_one_a_system_user_names_else_home(): void
    {
        $system = new ContractUser('u-sys', 'p-a', system: true);
        $partition = fn (mixed $named, IdentityUserContract $user): mixed => ListProbePlugin::make()
            ->validateData(['name' => 'New', 'partition_id' => $named], 'create', $user)['partition_id'];

        $this->assertSame('p-x', $partition('p-x', $system), 'a system user names another');
        foreach (['empty' => '', 'not a string' => 5, 'none' => null] as $case => $named) {
            $this->assertSame('p-a', $partition($named, $system), "$case: home");
        }
        $this->assertSame('p-a', $partition('p-a', $this->member()));

        $request = Request::create('/api/list-probes', 'POST');
        $request->attributes->set(PartitionContext::ATTRIBUTE, 'p-r');
        $this->app->instance('request', $request);
        $this->assertSame('p-r', $partition('p-x', $system), "the request's first");
    }

    public function test_system_fields_in_the_data_are_ignored(): void
    {
        $data = ListProbePlugin::make()->validateData(
            ['name' => 'New', 'record_id' => 'r-chosen', 'created_by' => 'u-else', 'updated_by' => 'u-else', 'deleted_by' => 'u-else'],
            'create',
            $this->member(),
        );

        $this->assertArrayNotHasKey('record_id', $data);
        $this->assertArrayNotHasKey('deleted_by', $data);
        $this->assertSame(['u-member', 'u-member'], [$data['created_by'], $data['updated_by']]);
    }

    public function test_privacy_is_compared_as_booleans_with_the_stored_record_of_an_update_only(): void
    {
        $theirsPublic = ListProbeItem::findOrFail($this->stored('u-other', true));
        $plugin = ListProbePlugin::make();

        // not a change (1 is true): no refusal for a member who may not change it
        $this->assertSame(1, $plugin->validateData(['is_public' => 1], 'update', $this->member(), $theirsPublic)['is_public']);
        $loose = ListProbeLooseItem::findOrFail($theirsPublic->record_id);
        $this->assertNotSame(true, $loose->getAttribute('is_public'), 'stored as the database returns it');
        $this->assertTrue($plugin->validateData(['is_public' => true], 'update', $this->member(), $loose)['is_public']);
        // a change is refused
        try {
            $plugin->validateData(['is_public' => false], 'update', $this->member(), $theirsPublic);
            $this->fail('a member made their record private');
        } catch (AccessDeniedHttpException $e) {
            $this->assertSame('Permission denied: only the owner or an administrator can change privacy settings', $e->getMessage());
        }

        // a create has no stored value, even when given a record, and fills nothing from it
        $this->assertFalse($plugin->validateData(['name' => 'New', 'is_public' => false], 'create', $this->member(), $theirsPublic)['is_public']);
        try {
            $plugin->validateData(['tagline' => 'no name'], 'create', $this->member(), $theirsPublic);
            $this->fail('the create took the name of the record it was given');
        } catch (ValidationException $e) {
            $this->assertSame(['name'], array_keys($e->errors()));
        }
        // nor has an update given no stored record
        $this->assertSame(['Renamed', true], array_values(array_intersect_key(
            $plugin->validateData(['name' => 'Renamed', 'is_public' => true], 'update', $this->member()),
            ['name' => 0, 'is_public' => 0],
        )));
    }

    public function test_a_new_record_is_private_unless_it_says(): void
    {
        $plugin = ListProbePlugin::make();

        $data = $plugin->validateData(['name' => 'New'], 'create', $this->member());
        $this->assertArrayHasKey('is_public', $data);
        $this->assertFalse($data['is_public']);
        $this->assertTrue($plugin->validateData(['name' => 'New', 'is_public' => true], 'create', $this->member())['is_public']);

        $plugin->setSupportsPublicData(false);
        $this->assertArrayNotHasKey('is_public', $plugin->validateData(['name' => 'New'], 'create', $this->member()), 'no privacy field: no default');
        $this->assertTrue($plugin->validateData(['name' => 'New', 'is_public' => true], 'create', $this->member())['is_public']);
    }

    public function test_an_update_keeps_the_immutable_fields_out_and_a_required_field_is_sometimes(): void
    {
        $plugin = ListProbePlugin::make();
        $plugin->rules['tagline'] = 'required';
        $mine = ListProbeItem::findOrFail($this->stored('u-member', false));

        $data = $plugin->validateData(['name' => 'Renamed'], 'update', $this->member(), $mine);

        foreach (['partition_id', 'record_id', 'created_by', 'created_at'] as $field) {
            $this->assertArrayNotHasKey($field, $data, $field);
        }
        $this->assertSame(['Renamed', null, 'u-member'], [$data['name'], $data['tagline'], $data['updated_by']]);
    }

    public function test_exists_rules_point_into_the_partition_and_nothing_else_is_touched(): void
    {
        $inA = $this->stored('u-member', false, 'p-a');
        $inB = $this->stored('u-member', false, 'p-b');
        $object = new class implements ValidationRule
        {
            public string $describes = 'exists:list_probe_items,record_id';

            public function validate(string $attribute, mixed $value, \Closure $fail): void {}
        };
        $untouched = [
            'plain' => 'required|string',
            'member' => 'exists:identity_users,record_id',
            'longer' => 'exists:list_probe_items,record_id,deleted,0',
            'one_of' => 'in:exists:list_probe_items,record_id',
            'object' => $object,
        ];
        $scoped = [
            'parent_id' => 'nullable|exists:list_probe_items,record_id',
            'listed' => ['nullable', 'exists:list_probe_items,record_id'],
            'after_identity' => ['exists:identity_users,record_id', 'exists:list_probe_items,record_id'],
        ];

        $rules = ListProbePlugin::make()->rulesScopedTo($untouched + $scoped, 'p-a');

        foreach ($untouched as $field => $rule) {
            $this->assertSame($rule, $rules[$field], $field);
        }
        $this->assertIsArray($rules['after_identity']);
        $this->assertSame('exists:identity_users,record_id', $rules['after_identity'][0], 'an identity table: as it is');
        $checked = ['parent_id' => $rules['parent_id'], 'listed' => $rules['listed'], 'after_identity' => [$rules['after_identity'][1]]];
        foreach ($checked as $field => $rule) {
            $this->assertTrue(Validator::make([$field => $inA], [$field => $rule])->passes(), "$field: a record of the partition");
            $this->assertTrue(Validator::make([$field => $inB], [$field => $rule])->fails(), "$field: a record of another partition");
        }
        $this->assertSame($untouched + $scoped, ListProbePlugin::make()->rulesScopedTo($untouched + $scoped, null), 'no partition: as they are');
    }

    private function member(): ContractUser
    {
        return new ContractUser('u-member', 'p-a');
    }

    private function stored(string $by, bool $public, string $partition = 'p-a'): string
    {
        $id = (string) Str::uuid();
        DB::table(ListProbe::TABLE)->insert([
            'record_id' => $id, 'partition_id' => $partition, 'name' => 'Kept', 'tagline' => null, 'is_public' => $public,
            'created_by' => $by, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}
