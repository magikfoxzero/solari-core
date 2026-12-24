<?php

namespace NewSolari\Core\Tests\Feature\Deletion;

require_once __DIR__.'/../../Support/DeletedCaseScenarios.php';

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Deletion\MadeFromRecords;
use NewSolari\Core\Entity\RecordGoneException;
use NewSolari\Core\Entity\Traits\HasSourcePlugin;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\Core\Tests\Support\DeletedCaseScenarios;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/**
 * DeletedCaseScenarios in the webos app, which loads every module; and what only that app can show:
 * "Recently deleted" (served by core alone), and that MadeFromRecords::TABLES names every table with
 * the source columns, under its model's own share type.
 */
class DeletedCaseKeepsItsRecordsTest extends TestCase
{
    use DeletedCaseScenarios;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cast();
    }

    /** @return list<string> "type:id" of what $as may restore */
    private function recentlyDeleted(string $as): array
    {
        $items = $this->send('GET', $as, '/api/recently-deleted')->assertOk()->json('result.items');
        $listed = array_map(fn (array $item): string => "{$item['type']}:{$item['id']}", $items);
        sort($listed);

        return $listed;
    }

    public function test_a_deleted_case_is_in_its_owners_recently_deleted_and_restored_there_with_what_went_with_it(): void
    {
        $this->made('notes', 'notes-ann', 'ann');
        $this->made('notes', 'notes-ben', 'ben');
        // the admin deletes ann's case and, asked to, what was made from it: ben's private note too
        $this->assertSame([2, 0], $this->counts($this->deleteCase('cat', '?delete_records=1')));

        $this->assertSame(['investigations:case-1', 'notes:notes-ann'], $this->recentlyDeleted('ann'));
        $this->assertSame(['notes:notes-ben'], $this->recentlyDeleted('ben'), 'his note, though the case took it; not the case');
        $this->assertSame(['investigations:case-1', 'notes:notes-ann', 'notes:notes-ben'], $this->recentlyDeleted('cat'));
        $this->assertSame([], $this->recentlyDeleted('far'));
        $this->send('POST', 'ben', '/api/recently-deleted/investigations/case-1/restore')->assertNotFound();
        $this->send('POST', 'ann', '/api/recently-deleted/notes/notes-ben/restore')->assertNotFound();

        // ben takes his note back, and deletes it himself; the case's restore no longer touches it
        $this->send('POST', 'ben', '/api/recently-deleted/notes/notes-ben/restore')->assertOk();
        $this->assertSame([false, true], [$this->live('investigations', 'case-1'), $this->live('notes', 'notes-ben')]);
        $this->send('DELETE', 'ben', '/api/notes/notes-ben')->assertOk();

        $restored = $this->send('POST', 'ann', '/api/recently-deleted/investigations/case-1/restore')->assertOk();
        $this->assertStringContainsString('case-1', (string) $restored->getContent());
        $this->assertSame([true, true, false], [$this->live('investigations', 'case-1'), $this->live('notes', 'notes-ann'), $this->live('notes', 'notes-ben')]);
        $this->send('GET', 'ann', '/api/investigations/case-1')->assertOk();
        $this->assertSame([], $this->recentlyDeleted('ann'));
    }

    public function test_recently_deleted_lists_a_case_only_to_who_may_delete_cases(): void
    {
        $this->deleteCase('ann')->assertOk();
        $this->revoke('ann', 'investigations.delete');
        $this->assertSame([], $this->recentlyDeleted('ann'));
        $this->send('POST', 'ann', '/api/recently-deleted/investigations/case-1/restore')->assertNotFound();
    }

    /** What an investigation's own delete takes (its canvas) still comes back with it only. */
    public function test_a_subtask_is_still_listed_with_its_task_only(): void
    {
        $this->made('tasks', 'tasks-1', 'ann', null);
        $this->made('tasks', 'tasks-2', 'ann', null);
        DB::table('tasks')->where('record_id', 'tasks-2')->update(['parent_task_id' => 'tasks-1']);
        $this->send('DELETE', 'ann', '/api/tasks/tasks-1')->assertOk();
        $this->assertFalse($this->live('tasks', 'tasks-2'));
        $this->assertSame(['tasks:tasks-1'], $this->recentlyDeleted('ann'));
    }

    /** A type listed for deletion that the app cannot delete (not loaded, or no mini-app's): nothing is deleted, not even the types it can. */
    public function test_a_type_the_app_cannot_delete_stops_the_delete_before_it_starts(): void
    {
        $this->made('notes', 'notes-1', 'ann');
        foreach (['invoice_lines', 'investigations'] as $type) {
            try {
                MadeFromRecords::settle(Investigation::findOrFail('case-1'), new InvestigationsPlugin, IdentityUser::findOrFail('ann'), ['notes', $type]);
                $this->fail("{$type} was accepted");
            } catch (\LogicException $e) {
                $this->assertSame("MadeFromRecords: {$type} is not a type whose records this app can delete", $e->getMessage());
            }
        }
        $this->assertTrue($this->live('notes', 'notes-1'));
    }

    public function test_nothing_was_made_from_a_record_in_no_partition(): void
    {
        $case = new Investigation(['record_id' => 'case-1', 'title' => 'x']);
        $this->made('notes', 'notes-1', 'ann');
        $this->assertSame(['deleted' => 0, 'kept' => 0], MadeFromRecords::settle($case, new InvestigationsPlugin, IdentityUser::findOrFail('ann'), ['notes']));
        $this->assertTrue($this->live('notes', 'notes-1'));
    }

    /** What is kept is counted only where its app is open, by the app's own id (inventory-objects, not the table's inventory_objects). */
    public function test_a_kept_record_of_an_app_closed_to_its_deleter_is_not_counted(): void
    {
        $this->made('inventory_objects', 'thing-1', 'ann');
        $this->made('notes', 'notes-1', 'ann');
        config(['modules.inventory-objects.enabled' => false]);
        $this->assertSame([0, 1], $this->counts($this->deleteCase('ann')));
        $this->assertTrue($this->live('inventory_objects', 'thing-1'));
    }

    /** The rows are read by the columns their judgement needs, of those the table has (notes have no uploaded_by), never their text; and by the exact ids. */
    public function test_only_the_columns_needed_are_read_and_only_rows_with_the_exact_source(): void
    {
        $this->made('notes', 'notes-1', 'ann');
        $this->made('notes', 'notes-2', 'ann', 'CASE-1');
        $this->made('notes', 'notes-3', 'ann', 'case-1', source: 'Investigations-Meta-App');
        $read = [];
        DB::listen(function (QueryExecuted $query) use (&$read): void {
            if (preg_match('/^select (.*) from .notes. where .source_plugin./', $query->sql, $m) === 1) {
                $read[] = str_replace(['`', '"'], '', $m[1]);
            }
        });
        $this->assertSame([1, 0], $this->counts($this->deleteCase('ann', '?delete_records=1')));
        $this->assertSame(['record_id, source_plugin, source_record_id, partition_id, deleted, created_by, is_public'], $read);
        $this->assertSame([false, true, true], [$this->live('notes', 'notes-1'), $this->live('notes', 'notes-2'), $this->live('notes', 'notes-3')]);
    }

    /** A module service's own test database has not every table. */
    public function test_a_table_this_database_lacks_has_no_records(): void
    {
        $this->assertSame([], (new \ReflectionMethod(MadeFromRecords::class, 'rowsMadeFrom'))->invoke(null, 'no_such_table', self::SOURCE, 'case-1', 'dc-p1'));
    }

    /** The plugin's own delete, as any caller has it: refused, gone, failed or done, each told and logged for what it is. */
    public function test_the_plugins_delete_keeps_the_records_by_default_and_says_what_became_of_it(): void
    {
        $this->made('notes', 'notes-1', 'ann');
        $this->makeCase('case-2', 'ann');
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
            if (str_contains($log->message, 'eta-app container')) {
                $logged[] = [$log->level, $log->message, $log->context];
            }
        });
        $told = function (string $as, string $case): mixed {
            try {
                return (new InvestigationsPlugin)->deleteContainerItem(Investigation::findOrFail($case), IdentityUser::findOrFail($as));
            } catch (\Exception $e) {
                return [$e::class, $e->getMessage()];
            }
        };
        $failed = fn (string $as, string $why): array => ['error', 'Failed to delete meta-app container',
            ['plugin' => self::SOURCE, 'entity_id' => 'case-1', 'error' => $why, 'user_id' => $as]];

        $this->assertSame([AccessDeniedHttpException::class, 'Permission denied: cannot delete this container'], $told('ben', 'case-1'));
        Investigation::deleting(fn (Investigation $case) => $case->record_id === 'case-1' ? throw new \RuntimeException('disk full') : null);
        $this->assertSame([\RuntimeException::class, 'disk full'], $told('ann', 'case-1'));
        $this->assertTrue($this->live('investigations', 'case-1'));
        $this->assertSame([$failed('ben', 'Permission denied: cannot delete this container'), $failed('ann', 'disk full')], $logged);

        $logged = [];
        $this->made('notes', 'notes-2', 'ann', 'case-2');
        $gone = Investigation::findOrFail('case-2');
        $this->assertSame(['deleted' => 0, 'kept' => 1], $told('ann', 'case-2'));
        $this->assertTrue($this->live('notes', 'notes-2'));
        $this->assertSame([['info', 'Meta-app container deleted', ['plugin' => self::SOURCE, 'entity_id' => 'case-2', 'user_id' => 'ann',
            'made_from_deleted' => 0, 'made_from_kept' => 1]]], $logged);

        $logged = [];
        try {
            (new InvestigationsPlugin)->deleteContainerItem($gone, IdentityUser::findOrFail('ann'));
            $this->fail('deleted twice');
        } catch (RecordGoneException) {
            $this->assertSame([], $logged, 'losing a race is no failure');
        }
    }

    /** A blocknote is never deleted, whoever asks (BLK-13): it stays, its chain as it was, counted once whatever its versions. */
    public function test_a_blocknote_made_from_a_case_stays(): void
    {
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            IdentityUser::findOrFail('ann')->assignPermission($this->permission("blocknotes.{$action}"));
        }
        $source = ['source_plugin' => self::SOURCE, 'source_record_id' => 'case-1'];
        $made = $this->send('POST', 'ann', '/api/blocknotes', ['title' => 'b', 'content' => 'c', 'chain_type' => 'user'] + $source)->assertStatus(201);
        $this->send('PUT', 'ann', '/api/blocknotes/'.$made->json('result.blocknote.record_id'), ['content' => 'd'])->assertOk();
        $current = DB::table('blocknotes')->where('source_record_id', 'case-1')->where('is_current', true)->value('record_id');
        $this->send('PUT', 'ann', "/api/blocknotes/{$current}", ['content' => 'e'])->assertOk();
        $this->assertSame(3, DB::table('blocknotes')->where('source_record_id', 'case-1')->count(), 'three versions');
        $before = DB::table('blocknotes')->orderBy('record_id')->get()->all();

        $this->assertSame([0, 1], $this->counts($this->deleteCase('cat', '?delete_records=1')));
        $this->assertEquals($before, DB::table('blocknotes')->orderBy('record_id')->get()->all());
    }

    public function test_every_table_with_a_source_is_named_with_its_models_share_type_first(): void
    {
        $tables = [];
        foreach ((require base_path('vendor/autoload.php'))->getPrefixesPsr4() as $prefix => $dirs) {
            foreach ($dirs as $dir) {
                foreach (str_starts_with($prefix, 'NewSolari\\') ? (glob(realpath($dir).'/Models/*.php') ?: []) : [] as $file) {
                    $class = $prefix.'Models\\'.basename($file, '.php');
                    if (is_subclass_of($class, Model::class) && in_array(HasSourcePlugin::class, class_uses_recursive($class), true)) {
                        $model = new $class;
                        $aliases = RecordAccess::morphAliases($model);
                        $named = MadeFromRecords::TABLES[$model->getTable()] ?? [];
                        $this->assertSame($model->getMorphClass(), $named[0] ?? null, $class);
                        $this->assertSame([], array_diff($aliases, $named), "{$class}'s aliases");
                        $tables[] = $model->getTable();
                    }
                }
            }
        }
        sort($tables);
        $this->assertSame($tables, array_keys(MadeFromRecords::TABLES));
        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasColumns($table, ['source_plugin', 'source_record_id', 'partition_id', 'deleted']), $table);
        }
    }
}
