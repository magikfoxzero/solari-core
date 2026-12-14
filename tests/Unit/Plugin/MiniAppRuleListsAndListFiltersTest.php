<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

require_once __DIR__.'/../../Support/ContractUser.php';
require_once __DIR__.'/../../Support/ListProbe.php';

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Core\Tests\Support\ListProbe;
use NewSolari\Core\Tests\Support\ListProbeItem;
use NewSolari\Core\Tests\Support\ListProbePlugin;
use Tests\TestCase;

/**
 * Three MiniAppBase rules no test reached (MUT8-CORE, 2026-12-08: lines a coverage run of core's
 * suite left unrun):
 *
 *  - on an update, a rule given as a list has its 'required' entry made 'sometimes'; every other
 *    entry (required_with, a rule object) is kept; a piped entry's head 'required' is made
 *    'sometimes' too (the rules the update hands the validator; 2026-12-12);
 *  - a filter on a boolean column is read as a boolean (true / yes / 1, false / no / 0); one that
 *    names no boolean lists nothing, whatever other filter is given;
 *  - a user with no partition at all (none named, none validated, no home) lists nothing, not
 *    even a record whose partition is blank.
 */
class MiniAppRuleListsAndListFiltersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        ListProbe::createTable();
        $this->app->instance('request', Request::create('/api/list-probes'));
    }

    public function test_an_update_makes_required_in_a_rule_list_sometimes_and_keeps_every_other_entry(): void
    {
        $refusesBad = new class implements ValidationRule
        {
            public function validate(string $attribute, mixed $value, \Closure $fail): void
            {
                if ($value === 'bad') {
                    $fail('The :attribute is bad.');
                }
            }
        };
        $plugin = ListProbePlugin::make();
        $plugin->rules['name'] = ['required', 'string', 'max:50'];
        $plugin->rules['tagline'] = ['required', 'max:5', $refusesBad];
        $plugin->rules['secret'] = ['required_with:tagline', 'nullable', 'string'];
        // stored: name 'Kept', no tagline (an update validates the stored value of a field it does not give)
        $mine = ListProbeItem::findOrFail($this->row('Kept', 'u-member'));

        $data = $plugin->validateData(['is_public' => true], 'update', $this->member(), $mine);
        $this->assertTrue($data['is_public'], 'the stored null tagline passes: required is sometimes');
        $this->assertNull($data['tagline']);
        $this->assertSame('Shorter', $plugin->validateData(['tagline' => 'Short', 'secret' => 's', 'name' => 'Shorter'], 'update', $this->member(), $mine)['name']);

        $refused = [
            'name: string kept' => [['name' => 123], 'name'],
            'name: max kept' => [['name' => str_repeat('n', 51)], 'name'],
            'tagline: max kept' => [['tagline' => 'Too long', 'secret' => 's'], 'tagline'],
            'tagline: the rule object kept' => [['tagline' => 'bad', 'secret' => 's'], 'tagline'],
            'secret: required_with kept' => [['tagline' => 'Short'], 'secret'],
        ];
        foreach ($refused as $case => [$input, $field]) {
            try {
                $plugin->validateData($input, 'update', $this->member(), $mine);
                $this->fail("$case: passed");
            } catch (ValidationException $e) {
                $this->assertSame([$field], array_keys($e->errors()), $case);
            }
        }

        // a create still requires them
        try {
            $plugin->validateData([], 'create', $this->member());
            $this->fail('a create without the required fields passed');
        } catch (ValidationException $e) {
            $this->assertEqualsCanonicalizing(['name', 'tagline'], array_keys($e->errors()));
        }
    }

    /**
     * Laravel keeps an entry of a rule list whole (ValidationRuleParser::explodeExplicitRule() splits
     * only a rule string at '|'), so 'required|string|max:20' in a list is one rule of that name: an
     * unknown one, a BadMethodCallException whenever it is validated (an update validates the stored
     * value of every field, null included), rewritten or not; a create skips it while the field is
     * absent. What the update's rewrite changes is the rules it hands the validator, so the test reads
     * those (MUT8-CORE, 2026-12-12).
     */
    public function test_an_update_relaxes_required_at_the_head_of_a_piped_entry_in_a_rule_list(): void
    {
        $plugin = ListProbePlugin::make();
        $written = ['required|string|max:20', 'required_with:tagline|string', 'string'];
        $plugin->rules['nickname'] = $written;
        $mine = ListProbeItem::findOrFail($this->row('Kept', 'u-member'));
        $asked = [];
        $this->app->make('validator')->resolver(
            function (Translator $translator, array $data, array $rules, array $messages, array $attributes) use (&$asked): Validator {
                if (array_key_exists('nickname', $rules)) {
                    $asked[] = $rules['nickname'];
                }

                return new Validator($translator, $data, $rules, $messages, $attributes);
            }
        );

        try {
            $plugin->validateData(['is_public' => true], 'update', $this->member(), $mine);
            $this->fail('an update validated an entry Laravel has no rule for');
        } catch (\BadMethodCallException) {
            // the stored null nickname is validated: no rule is named 'sometimes|string|max' either
        }
        try {
            $plugin->validateData(['name' => 'New', 'tagline' => 'Tag'], 'create', $this->member());
        } catch (ValidationException) {
            // the create's other rules may refuse it: the rules it asked for are what is read
        }

        $this->assertSame([
            ['sometimes|string|max:20', 'required_with:tagline|string', 'string'],
            $written,
        ], $asked, 'the update relaxes the head required of a piped entry (not required_with); a create asks as written');
    }

    public function test_a_boolean_column_filter_is_read_as_a_boolean_and_one_naming_none_lists_nothing(): void
    {
        $this->row('Public', 'u-member', true);
        $this->row('Private', 'u-member', false);
        $plugin = ListProbePlugin::make();

        foreach (['true', 'yes', '1', 'ON', true, 1] as $value) {
            $this->assertSame(['Public'], $this->names($plugin->getDataQuery($this->member(), ['is_public' => $value])), var_export($value, true));
        }
        foreach (['false', 'no', '0', 'off', false, 0] as $value) {
            $this->assertSame(['Private'], $this->names($plugin->getDataQuery($this->member(), ['is_public' => $value])), var_export($value, true));
        }
        $this->assertSame([], $this->names($plugin->getDataQuery($this->member(), ['is_public' => 'maybe'])), 'names no boolean');
        $this->assertSame([], $this->names($plugin->getDataQuery($this->member(), ['is_public' => 'maybe', 'name' => 'Public'])), 'with another filter');
        $this->assertSame(['Private', 'Public'], $this->names($plugin->getDataQuery($this->member(), [])), 'no filter');
    }

    public function test_a_user_with_no_partition_at_all_lists_nothing(): void
    {
        $this->row('In A', 'u-member', true);
        $this->row('Blank partition', 'u-member', true, '');
        $plugin = ListProbePlugin::make();

        foreach (['no home' => null, 'a blank home' => ''] as $case => $home) {
            $this->assertSame([], $this->names($plugin->getDataQuery(new ContractUser('u-nowhere', $home, system: true))), $case);
        }
        // the same user with a home lists it
        $this->assertSame(['In A'], $this->names($plugin->getDataQuery(new ContractUser('u-nowhere', 'p-a', system: true))));
    }

    private function member(): ContractUser
    {
        return new ContractUser('u-member', 'p-a');
    }

    private function row(string $name, string $by, bool $public = false, string $partition = 'p-a'): string
    {
        $id = (string) Str::uuid();
        DB::table(ListProbe::TABLE)->insert([
            'record_id' => $id, 'partition_id' => $partition, 'name' => $name, 'tagline' => null, 'is_public' => $public,
            'created_by' => $by, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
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
