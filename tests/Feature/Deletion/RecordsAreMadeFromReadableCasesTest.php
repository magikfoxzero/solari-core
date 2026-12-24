<?php

namespace NewSolari\Core\Tests\Feature\Deletion;

require_once __DIR__.'/../../Support/CaseRecordsWorld.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use NewSolari\Core\Tests\Support\CaseRecordsWorld;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A record can be made from (source_plugin, source_record_id) an investigation its maker may read, and
 * from no other: anyone could name someone else's private one (MadeFromRecords::sourceRule(), asked by
 * MiniAppBase::validateData() for every module, and by the blocknotes' own store request; the owner's
 * decision of 2026-12-23). The refusal is the one for an id that names nothing: it tells nobody that a
 * case exists.
 */
class RecordsAreMadeFromReadableCasesTest extends TestCase
{
    use CaseRecordsWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cast();
        $this->makeCase('case-ben', 'ben');
        $this->makeCase('case-public', 'ben', true);
        $this->makeCase('case-shared', 'ben');
        $this->share('investigation', 'case-shared', 'ann', 'read');
        $this->makeCase('case-deleted', 'ann');
        DB::table('investigations')->where('record_id', 'case-deleted')->update(['deleted' => true]);
        DB::table('investigations')->insert(['record_id' => 'case-far', 'title' => 'f', 'case_number' => 'f', 'partition_id' => 'dc-p2',
            'created_by' => 'far', 'is_public' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['folders', 'reference_materials', 'blocknotes'] as $type) {
            IdentityUser::findOrFail('ann')->assignPermission($this->permission("{$type}.create"));
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>}> */
    public static function modules(): array
    {
        return [
            'notes' => ['notes', 'notes', ['title' => 't', 'content' => 'c']],
            'people' => ['people', 'people', ['first_name' => 'a', 'last_name' => 'b']],
            'places' => ['places', 'places', ['name' => 'p']],
            'events' => ['events', 'events', ['title' => 't', 'start_date' => '2026-01-01', 'end_date' => '2026-01-02']],
            'entities' => ['entities', 'entities', ['name' => 'e', 'entity_type' => 'organization']],
            'hypotheses' => ['hypotheses', 'hypotheses', ['name' => 'h']],
            'motives' => ['motives', 'motives', ['name' => 'm']],
            'inventory objects' => ['inventory-objects', 'inventory_objects', ['name' => 'i']],
            'tasks' => ['tasks', 'tasks', ['title' => 't']],
            'tags' => ['tags', 'tags', ['name' => 'g']],
            'folders' => ['folders', 'folders', ['name' => 'f']],
            'budgets' => ['budgets', 'budgets', ['name' => 'b']],
            'reference materials' => ['reference-materials', 'reference_materials', ['title' => 'r', 'material_type' => 'document']],
            'blocknotes' => ['blocknotes', 'blocknotes', ['title' => 'b', 'content' => 'c', 'chain_type' => 'user']],
        ];
    }

    /** @param  array<string, mixed>  $record */
    #[DataProvider('modules')]
    public function test_a_record_is_made_only_from_a_case_its_maker_may_read(string $app, string $table, array $record): void
    {
        $make = fn (string $case): TestResponse => $this->send('POST', 'ann', "/api/{$app}",
            ($app === 'tags' ? ['name' => $case] : []) + $record + ['source_plugin' => self::SOURCE, 'source_record_id' => $case]);

        $nothing = $make('no-such-case')->assertStatus(422);
        $this->assertStringContainsString('The selected source record id is invalid.', (string) $nothing->getContent());
        foreach (['case-ben', 'case-deleted', 'case-far'] as $case) {
            $this->assertSame($nothing->json(), $make($case)->assertStatus(422)->json(), "{$case} is answered as no case is");
        }
        $this->assertSame(0, DB::table($table)->where('source_plugin', self::SOURCE)->count(), 'nothing stored');

        foreach (['case-1', 'case-shared', 'case-public'] as $case) {
            $answer = $make($case);
            $this->assertSame(201, $answer->status(), "{$case}: ".$answer->getContent());
            $this->assertSame(1, DB::table($table)->where('source_plugin', self::SOURCE)->where('source_record_id', $case)->count());
        }
    }

    public function test_another_source_is_taken_as_before(): void
    {
        foreach ([['some-other-app', 'anything'], ['Investigations-Meta-App', 'case-ben'], [self::SOURCE, null], [null, 'case-ben']] as $i => [$plugin, $id]) {
            $this->send('POST', 'ann', '/api/notes', ['title' => "n{$i}", 'content' => 'c', 'source_plugin' => $plugin, 'source_record_id' => $id])->assertStatus(201);
        }
        // a spelling MySQL's collation takes for the app's is still not the app's: such a note is none of the case's
        DB::table('notes')->where('title', 'n1')->update(['source_record_id' => 'case-1']);
        $this->assertSame([0, 0], $this->counts($this->deleteCase('ann', '?delete_records=1')));
        $this->assertSame(0, DB::table('notes')->where('deleted', true)->count());
    }

    /** The source stands once made: editing a record needs no access to the case it came from, unless the edit names another. */
    public function test_a_record_stays_editable_whatever_became_of_its_case(): void
    {
        $this->made('places', 'places-1', 'ann', 'case-deleted');
        $this->made('places', 'places-2', 'ann', 'case-ben');
        foreach (['places-1' => 'case-deleted', 'places-2' => 'case-ben'] as $id => $case) {
            $this->send('PUT', 'ann', "/api/places/{$id}", ['name' => 'renamed'])->assertOk();
            $this->send('PUT', 'ann', "/api/places/{$id}", ['name' => 'again', 'source_plugin' => self::SOURCE, 'source_record_id' => $case])->assertOk();
            $this->assertSame(['again', $case], [DB::table('places')->where('record_id', $id)->value('name'), DB::table('places')->where('record_id', $id)->value('source_record_id')]);
        }
        $this->send('PUT', 'ann', '/api/places/places-1', ['source_record_id' => 'case-ben'])->assertStatus(422);
        $this->made('places', 'places-3', 'ann', 'case-ben', false, 'dc-p1', 'some-other-app');
        $this->send('PUT', 'ann', '/api/places/places-3', ['source_plugin' => self::SOURCE])->assertStatus(422);
        $this->assertSame('some-other-app', DB::table('places')->where('record_id', 'places-3')->value('source_plugin'));
        $this->send('PUT', 'ann', '/api/places/places-1', ['source_record_id' => 'case-1'])->assertOk();
        $this->assertSame('case-1', DB::table('places')->where('record_id', 'places-1')->value('source_record_id'));
    }
}
