<?php

namespace NewSolari\Core\Tests\Support;

require_once __DIR__.'/CaseRecordsWorld.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as LaravelEvent;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\Notes\Models\Note;

/**
 * What deleting an investigation does to the records made from it (the owner's decision of 2026-12-23;
 * NewSolari\Core\Deletion\MadeFromRecords; coverage/investigations.md INVS-39 to INVS-42), through
 * DELETE /api/investigations/{id}. The SAME scenarios run in both deployment forms: webos, which
 * loads every module (core's Feature/Deletion/DeletedCaseKeepsItsRecordsTest), and the investigations
 * service, which loads eight of them (its Feature/API/DeletedCaseKeepsItsRecordsTest), so that a
 * difference between them fails one of the two.
 */
trait DeletedCaseScenarios
{
    use CaseRecordsWorld;

    public function test_by_default_every_record_made_from_a_deleted_case_is_kept_as_it_is(): void
    {
        $seen = 0;
        foreach (array_keys(self::DELETABLE + self::ALWAYS_KEPT) as $table) {
            $this->made($table, "{$table}-ann", 'ann');
            $this->made($table, "{$table}-ben-private", 'ben'); // ann may not see it: kept, and not told of
            $this->made($table, "{$table}-ben-public", 'ben', 'case-1', true);
            $seen += 2;
        }
        $before = DB::table('notes')->orderBy('record_id')->get()->all();

        foreach (['', '?delete_records=0'] as $i => $query) {
            $this->makeCase("case-none-{$i}", 'ann');
            $this->assertSame([0, 0], $this->counts($this->deleteCase('ann', $query, "case-none-{$i}")), 'nothing was made from this one');
        }
        $response = $this->deleteCase('ann');
        $this->assertSame([0, $seen], $this->counts($response), 'the count is of the records ann may see');
        $this->assertSame(['message', 'deleted_id', 'records_deleted', 'records_kept'], array_keys($response->json('result')));

        $this->assertFalse($this->live('investigations', 'case-1'));
        foreach (array_keys(self::DELETABLE + self::ALWAYS_KEPT) as $table) {
            foreach (['ann', 'ben-private', 'ben-public'] as $which) {
                $this->assertTrue($this->live($table, "{$table}-{$which}"), "{$table}-{$which}");
            }
        }
        $this->assertEquals($before, DB::table('notes')->orderBy('record_id')->get()->all(), 'untouched: the source included');
        // kept records work: read by their readers, while the case they came from is not found
        $this->send('GET', 'ann', '/api/notes/notes-ann')->assertOk();
        $this->send('GET', 'ben', '/api/notes/notes-ben-private')->assertOk();
        $this->send('GET', 'ann', '/api/investigations/case-1')->assertNotFound();
    }

    public function test_asked_to_it_deletes_the_records_its_deleter_may_delete_and_no_other(): void
    {
        foreach (array_keys(self::DELETABLE + self::ALWAYS_KEPT) as $table) {
            $this->made($table, "{$table}-ann", 'ann');
            $this->made($table, "{$table}-ben-private", 'ben');
            $this->made($table, "{$table}-ben-public", 'ben', 'case-1', true);
            $this->made($table, "{$table}-elsewhere", 'ann', 'case-2');
            $this->made($table, "{$table}-other-app", 'ann', 'case-1', false, 'dc-p1', 'event-planning-meta-app');
            $this->made($table, "{$table}-native", 'ann', null);
            $this->made($table, "{$table}-far", 'far', 'case-1', false, 'dc-p2');
        }
        $deletable = count(self::DELETABLE);
        $kept = $deletable + 2 * count(self::ALWAYS_KEPT); // ben's public ones, and ann's of the other types

        $this->assertSame([$deletable, $kept], $this->counts($this->deleteCase('ann', '?delete_records=1')));

        foreach (array_keys(self::DELETABLE + self::ALWAYS_KEPT) as $table) {
            $this->assertSame(! isset(self::DELETABLE[$table]), $this->live($table, "{$table}-ann"), "{$table}-ann");
            foreach (['ben-private', 'ben-public', 'elsewhere', 'other-app', 'native', 'far'] as $which) {
                $this->assertTrue($this->live($table, "{$table}-{$which}"), "{$table}-{$which}");
            }
        }
        $this->assertSame('ann', DB::table('notes')->where('record_id', 'notes-ann')->value('deleted_by'));
    }

    /**
     * The oracle is each type's own DELETE route: whatever it answers this user for a record like it,
     * deleting the case with the choice made does the same.
     */
    public function test_a_record_goes_exactly_when_its_own_delete_route_would_delete_it(): void
    {
        $aliases = ['entities' => 'entity', 'events' => 'event', 'hypotheses' => 'hypothesis', 'inventory_objects' => 'inventory_object',
            'motives' => 'motive', 'notes' => 'note', 'people' => 'person', 'places' => 'place'];
        config(['ratelimits.global.max_attempts' => 10000]); // more than a minute's 120 requests
        $answers = [];
        foreach (['ann', 'cat', 'sys'] as $as) {
            $this->makeCase("case-{$as}", $as);
            $ids = [];
            foreach (array_keys(self::DELETABLE) as $table) {
                foreach (['own' => $as, 'private' => 'ben', 'public' => 'ben', 'read' => 'ben', 'write' => 'ben'] as $how => $owner) {
                    foreach (['a' => null, 'b' => "case-{$as}"] as $twin => $case) {
                        $id = substr($table, 0, 12)."-{$as}-{$how}-{$twin}";
                        $this->made($table, $id, $owner, $case, $how === 'public');
                        if (in_array($how, ['read', 'write'], true)) {
                            $this->share($aliases[$table], $id, $as, $how);
                        }
                    }
                    $ids[] = [$table, substr($table, 0, 12)."-{$as}-{$how}-"];
                }
            }
            foreach ($ids as [$table, $id]) {
                $answers["{$id}a"] = $this->send('DELETE', $as, '/api/'.str_replace('_', '-', $table)."/{$id}a")->status();
            }
            $deleted = $this->counts($this->deleteCase($as, '?delete_records=1', "case-{$as}"))[0];
            $this->assertSame(count(array_filter($ids, fn (array $i): bool => $answers["{$i[1]}a"] === 200)), $deleted);
            foreach ($ids as [$table, $id]) {
                $this->assertSame($answers["{$id}a"] === 200, ! $this->live($table, "{$id}a"), "{$id}a by its route");
                $this->assertSame($answers["{$id}a"] === 200, ! $this->live($table, "{$id}b"), "{$id}b with the case, as {$id}a by its route");
            }
        }
        // not vacuous: ann's own went, ben's private ones were refused her and not the admin
        $this->assertSame([200, 403, 200, 200], [$answers['notes-ann-own-a'], $answers['notes-ann-private-a'], $answers['notes-cat-private-a'], $answers['notes-sys-private-a']]);
    }

    public function test_a_type_whose_delete_is_not_open_to_its_deleter_is_kept(): void
    {
        $this->revoke('ann', 'notes.delete');
        $this->revoke('ann', 'people.delete');
        $this->revoke('ann', 'people.read'); // nor may she see people: they are not counted
        DB::table('partition_apps')->insert(['id' => (string) Str::uuid(), 'partition_id' => 'dc-p1', 'plugin_id' => 'places-mini-app',
            'is_enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        config(['modules.motives.enabled' => false]);
        $gone = [];
        foreach (array_keys(self::DELETABLE) as $table) {
            $this->made($table, "{$table}-ann", 'ann');
            $status = $this->send('DELETE', 'ann', '/api/'.str_replace('_', '-', $table).'/'.$this->made($table, "{$table}-twin", 'ann', null))->status();
            $this->assertSame(! in_array($table, ['notes', 'people', 'places', 'motives'], true), $status === 200, "DELETE {$table}: {$status}");
        }

        $this->assertSame([4, 1], $this->counts($this->deleteCase('ann', '?delete_records=1')), 'the note is kept in her sight; the others are not told of');

        foreach (array_keys(self::DELETABLE) as $table) {
            $gone[$table] = ! $this->live($table, "{$table}-ann");
        }
        $this->assertSame(['entities' => true, 'events' => true, 'hypotheses' => true, 'inventory_objects' => true, 'motives' => false,
            'notes' => false, 'people' => false, 'places' => false], $gone);
    }

    public function test_a_delete_that_fails_part_way_leaves_everything_as_it_was(): void
    {
        foreach (['notes-1', 'notes-2', 'notes-3'] as $id) {
            $this->made('notes', $id, 'ann');
        }
        $this->made('events', 'events-1', 'ann');
        $this->made('places', 'places-1', 'ann');
        InvestigationNode::create(['record_id' => 'node-1', 'investigation_id' => 'case-1', 'entity_type' => 'note', 'entity_id' => 'notes-1', 'x' => 1, 'y' => 1, 'partition_id' => 'dc-p1']);
        $fail = null;
        LaravelEvent::listen('eloquent.deleting: *', function (string $event, array $models) use (&$fail): ?bool {
            if ($fail !== null && $models[0]->getKey() === $fail[0]) {
                return $fail[1] === 'throws' ? throw new \RuntimeException('disk full') : false;
            }

            return null;
        });

        foreach ([['notes-2', 'throws'], ['notes-2', 'refuses'], ['case-1', 'throws'], ['case-1', 'refuses']] as $fail) {
            $answer = $this->deleteCase('ann', '?delete_records=1');
            $answer->assertStatus(500);
            $this->assertStringNotContainsString('disk full', (string) $answer->getContent());
            foreach (['notes' => ['notes-1', 'notes-2', 'notes-3'], 'events' => ['events-1'], 'places' => ['places-1'], 'investigations' => ['case-1'], 'investigation_nodes' => ['node-1']] as $table => $ids) {
                foreach ($ids as $id) {
                    $this->assertTrue($this->live($table, $id), "{$fail[0]} {$fail[1]}: {$id} stays");
                }
            }
            $this->assertSame(0, DB::table(DeletionLedger::TABLE)->count(), 'no deletion recorded');
        }

        $fail = null;
        $this->assertSame([5, 0], $this->counts($this->deleteCase('ann', '?delete_records=1')), 'the same request, nothing in its way');
    }

    public function test_the_records_deleted_along_belong_to_the_cases_deletion_and_come_back_with_it(): void
    {
        $this->made('notes', 'notes-before', 'ann');
        $this->send('DELETE', 'ann', '/api/notes/notes-before')->assertOk(); // on its own, before
        $this->made('notes', 'notes-1', 'ann');
        $this->made('people', 'people-1', 'ann');
        $this->made('notes', 'notes-ben', 'ben');
        InvestigationNode::create(['record_id' => 'node-1', 'investigation_id' => 'case-1', 'entity_type' => 'note', 'entity_id' => 'notes-1', 'x' => 1, 'y' => 1, 'partition_id' => 'dc-p1']);

        $this->assertSame([2, 0], $this->counts($this->deleteCase('ann', '?delete_records=1')));

        $entries = DB::table(DeletionLedger::TABLE)->where('member_id', '!=', 'notes-before')->get()->keyBy('member_id');
        $this->assertEqualsCanonicalizing(['case-1', 'node-1', 'notes-1', 'people-1'], $entries->keys()->all());
        $this->assertCount(1, $entries->pluck('batch_id')->unique(), 'one deletion');
        $this->assertNull($entries['case-1']->taken_by_id, 'the case was deleted on its own');
        foreach (['node-1', 'notes-1', 'people-1'] as $id) {
            $this->assertSame(['investigations', 'case-1'], [$entries[$id]->taken_by_table, $entries[$id]->taken_by_id], $id);
        }

        $this->assertTrue(Investigation::withoutGlobalScopes()->findOrFail('case-1')->restore());

        foreach (['investigations' => 'case-1', 'investigation_nodes' => 'node-1', 'notes' => 'notes-1', 'people' => 'people-1'] as $table => $id) {
            $this->assertTrue($this->live($table, $id), "{$id} is back");
        }
        $this->assertFalse($this->live('notes', 'notes-before'), 'deleted on its own before: stays deleted');
        $this->assertSame(['case-1', self::SOURCE], [DB::table('notes')->where('record_id', 'notes-1')->value('source_record_id'), DB::table('notes')->where('record_id', 'notes-ben')->value('source_plugin')], 'connected again');
    }

    public function test_a_choice_that_is_no_yes_or_no_is_refused_and_nothing_deleted(): void
    {
        $this->made('notes', 'notes-1', 'ann');
        foreach (['?delete_records=maybe', '?delete_records[]=1'] as $query) {
            $this->deleteCase('ann', $query)->assertStatus(422);
            $this->assertTrue($this->live('investigations', 'case-1'));
        }
        $this->assertTrue($this->live('notes', 'notes-1'));
    }

    public function test_who_may_not_delete_the_case_deletes_nothing_of_it(): void
    {
        $this->made('notes', 'notes-ben', 'ben');
        DB::table('investigations')->where('record_id', 'case-1')->update(['is_public' => true]);
        $this->deleteCase('ben', '?delete_records=1')->assertStatus(403);
        $this->deleteCase('far', '?delete_records=1')->assertStatus(404);
        $this->revoke('ann', 'investigations.delete');
        $this->deleteCase('ann', '?delete_records=1')->assertStatus(403);
        $this->assertSame([true, true], [$this->live('investigations', 'case-1'), $this->live('notes', 'notes-ben')]);
    }

    public function test_a_case_another_request_deleted_meanwhile_is_not_found_and_nothing_goes_with_it(): void
    {
        $this->made('notes', 'notes-1', 'ann');
        $done = false;
        LaravelEvent::listen('eloquent.retrieved: '.Investigation::class, function (Investigation $case) use (&$done): void {
            if (! $done) { // right after the action's own read
                $done = true;
                DB::table('investigations')->where('record_id', $case->record_id)->update(['deleted' => true]);
            }
        });
        $answer = $this->deleteCase('ann', '?delete_records=1');
        $this->assertSame([404, 'Investigation not found'], [$answer->status(), $answer->json('result')]);
        $this->assertTrue($this->live('notes', 'notes-1'));
        $this->assertSame(0, DB::table(DeletionLedger::TABLE)->count());
    }

    /**
     * The check and the count are of the records as they are at the delete: one that is no longer ann's
     * when its turn comes stays (the first note's delete hands the second to ben), one gone is neither.
     */
    public function test_a_record_is_judged_as_it_is_when_its_turn_comes(): void
    {
        foreach (['notes-1', 'notes-2', 'notes-3', 'notes-4'] as $id) {
            $this->made('notes', $id, 'ann');
        }
        LaravelEvent::listen('eloquent.deleted: '.Note::class, function (Note $note): void {
            if ($note->record_id === 'notes-1') {
                DB::table('notes')->where('record_id', 'notes-2')->update(['created_by' => 'ben']);
                DB::table('notes')->where('record_id', 'notes-3')->update(['deleted' => true]);
            }
        });
        $this->assertSame([2, 0], $this->counts($this->deleteCase('ann', '?delete_records=1')));
        $this->assertSame([false, true, false, false], array_map(fn (string $id): bool => $this->live('notes', $id), ['notes-1', 'notes-2', 'notes-3', 'notes-4']));
        $this->assertNull(DB::table('notes')->where('record_id', 'notes-3')->value('deleted_by'), 'deleted by the other request, not here');
    }
}
