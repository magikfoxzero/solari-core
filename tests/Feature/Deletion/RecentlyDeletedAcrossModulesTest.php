<?php

namespace NewSolari\Core\Deletion {
    /*
     * An app that does not load every module (a module service has its own packages only):
     * RecentlyDeleted's unqualified class_exists() resolves to this function first (PHP's fallback
     * for an unqualified function call in a namespace), which answers as the global one does except
     * for the plugin classes a test of this file says are not loaded. PHPUnit loads every test file
     * before running any test, so this is defined before RecentlyDeleted's first call.
     */
    if (! \function_exists(__NAMESPACE__.'\class_exists')) {
        function class_exists(string $class, bool $autoload = true): bool
        {
            if (in_array(ltrim($class, '\\'), \NewSolari\Core\Tests\Feature\Deletion\ModulesNotLoaded::$classes, true)) {
                return false;
            }

            return \class_exists($class, $autoload);
        }
    }
}

namespace NewSolari\Core\Tests\Feature\Deletion {
    require_once __DIR__.'/../../Property/Support/TenantWorld.php';
    require_once __DIR__.'/../../Property/Support/RouteSweep.php';

    use Illuminate\Foundation\Testing\RefreshDatabase;
    use Illuminate\Support\Facades\DB;
    use NewSolari\Core\Deletion\RecentlyDeleted;
    use NewSolari\Core\Tests\Property\Support\RouteSweep;
    use NewSolari\Core\Tests\Property\Support\TenantWorld;
    use Tests\TestCase;

    /**
     * "Recently deleted" across modules (MUT8-CORE, 2026-12-08: RecentlyDeleted's lines no test ran):
     *
     *  - the types served are those whose plugin the app loads: a module the app does not load, or a
     *    plugin class that is not a mini-app, is left out, and every other type is still served;
     *  - the limit (200) holds for the whole list, not per type: records of several types that are
     *    exactly the limit together are the whole list; one more and the oldest deletion is left out
     *    (whichever type it is) and the list says it is truncated.
     *
     * The list through the real HTTP kernel with an RS256 JWT (RouteSweep), in partition A of the
     * tenant world (TenantWorld): its member a_member deleted the records.
     */
    class RecentlyDeletedAcrossModulesTest extends TestCase
    {
        use RefreshDatabase;
        use RouteSweep;

        private int $sent = 0;

        protected function setUp(): void
        {
            parent::setUp();
            ModulesNotLoaded::$classes = [];
            $this->setUpWorld();
        }

        protected function tearDown(): void
        {
            ModulesNotLoaded::$classes = [];
            parent::tearDown();
        }

        public function test_a_module_the_app_does_not_load_or_a_plugin_that_is_no_mini_app_is_left_out_and_the_rest_served(): void
        {
            $all = array_keys(RecentlyDeleted::TYPES);
            $this->assertSame($all, array_keys(RecentlyDeleted::types()), 'every module loaded');
            $this->assertContains('notes', $all);
            $this->assertNotSame('notes', end($all), 'types after notes are served too');

            ModulesNotLoaded::$classes = [RecentlyDeleted::TYPES['notes'][0]];
            $this->assertSame(array_values(array_diff($all, ['notes'])), array_keys(RecentlyDeleted::types()), 'notes not loaded');

            ModulesNotLoaded::$classes = [];
            $this->app->instance(RecentlyDeleted::TYPES['budgets'][0], new \stdClass);
            $this->assertSame(array_values(array_diff($all, ['budgets'])), array_keys(RecentlyDeleted::types()), 'budgets is no mini-app');
        }

        public function test_the_limit_holds_for_the_whole_list_across_types(): void
        {
            $this->assertSame(200, RecentlyDeleted::LIMIT);
            $folder = $this->deletedFolder(TenantWorld::uuid('rd-across|folder'), now()->subMinutes(100)->format('Y-m-d H:i:s'));
            $notes = [];
            for ($i = 1; $i < RecentlyDeleted::LIMIT; $i++) {
                $minutes = $i < 100 ? $i : $i + 1; // the folder is the 100th latest
                $notes[$minutes] = $this->deletedNote(TenantWorld::uuid('rd-across|'.$i), now()->subMinutes($minutes)->format('Y-m-d H:i:s'));
            }
            $expected = $notes + [100 => $folder];
            ksort($expected);

            $list = $this->listBody('a_member');
            $this->assertFalse($list['truncated'], '199 notes and a folder: the limit, all of it');
            $this->assertSame(array_values($expected), array_column($list['items'], 'id'), 'the latest first, both types');

            // one more deletion, the latest: the oldest (a note) is left out
            $latest = $this->deletedFolder(TenantWorld::uuid('rd-across|latest folder'), now()->format('Y-m-d H:i:s'));
            $oldest = array_pop($expected);
            $list = $this->listBody('a_member');
            $this->assertTrue($list['truncated'], 'one more across types: truncated');
            $this->assertSame([$latest, ...array_values($expected)], array_column($list['items'], 'id'));
            $this->assertNotContains($oldest, array_column($list['items'], 'id'));
            $this->assertSame(RecentlyDeleted::LIMIT, count($list['items']));
        }

        /** The table of a listed type. */
        private function table(string $typeKey): string
        {
            $type = RecentlyDeleted::types()[$typeKey] ?? null;
            $this->assertNotNull($type, "{$typeKey} is a listed type core serves");

            return $type->table;
        }

        /** A note of A that its owner a_member deleted at $at, a copy of A's seeded note. */
        private function deletedNote(string $id, string $at): string
        {
            $table = $this->table('notes');
            $this->copyRow($table, TenantWorld::rowId(TenantWorld::A, $table), $id, ['title' => 'Deleted '.$id, 'updated_at' => $at]);

            return $id;
        }

        /** A folder of A that its owner a_member deleted at $at, a copy of A's seeded folder. */
        private function deletedFolder(string $id, string $at): string
        {
            $table = $this->table('folders');
            $this->copyRow($table, TenantWorld::rowId(TenantWorld::A, $table), $id, [
                'name' => 'Deleted '.$id, 'is_system' => false, 'updated_at' => $at,
            ]);

            return $id;
        }

        /** @param  array<string, mixed>  $changes */
        private function copyRow(string $table, string $from, string $id, array $changes): void
        {
            $row = DB::table($table)->where('record_id', $from)->first();
            $this->assertNotNull($row, "A's seeded {$table} row");
            $member = TenantWorld::userId('a_member');
            DB::table($table)->insert(array_merge((array) $row, [
                'record_id' => $id, 'created_by' => $member, 'deleted' => true, 'deleted_by' => $member,
            ], $changes));
        }

        /** @return array{items: list<array<string, mixed>>, truncated: bool} */
        private function listBody(string $user): array
        {
            self::flushCaches();
            self::forgetUser();
            $response = $this->call('GET', '/api/recently-deleted', [], [], [], [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->token($user),
                'REMOTE_ADDR' => '10.9.4.'.(++$this->sent % 250 + 1),
            ]);
            $body = json_decode((string) $response->getContent(), true);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $this->assertIsArray($body);
            $result = $body['result'] ?? null;
            $this->assertIsArray($result);
            $this->assertIsList($result['items'] ?? null);
            $this->assertIsBool($result['truncated'] ?? null);

            return ['items' => $result['items'], 'truncated' => $result['truncated']];
        }
    }

    /** The plugin classes the app under test does not load (the class_exists() above). */
    final class ModulesNotLoaded
    {
        /** @var list<string> */
        public static array $classes = [];
    }
}
