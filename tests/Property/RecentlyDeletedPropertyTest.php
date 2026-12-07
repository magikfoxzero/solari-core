<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/TenantWorld.php';
require_once __DIR__.'/Support/RouteSweep.php';

use Carbon\Carbon;
use Eris\Generators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Deletion\RecentlyDeleted;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Core\Tests\Property\Support\RouteSweep;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use PHPUnit\Framework\Attributes\Test;

/**
 * "Recently deleted" (the owner's answer 6, 2026-12-06; core Deletion\RecentlyDeleted, TRASH-6):
 * the route pair GET /api/recently-deleted and POST /api/recently-deleted/{type}/{id}/restore,
 * through the real HTTP kernel with real RS256 JWTs, over every listed module at once.
 *
 * World (Support/TenantWorld): partitions A and B, one row of every listed table in each. Each
 * iteration generates, for every one of those rows: live, deleted on its own (with or without its
 * deletion's ledger entry) or taken by another record's deletion (a ledger entry naming its taker);
 * its owner (created_by) and deleter (deleted_by, where the table has it) any user of either
 * partition; when it was deleted. Then partition apps switched off or admin-only, a module's delete
 * permission taken from every group but A's admins, a module switched off for the instance; a
 * caller (members, admins, a member of A who administers B, an inactive member, system users with
 * and without a selected partition, members selecting the other partition, no token); a target.
 *
 * Judged against an independent model of the owner's rule: a record is listed, and restorable, for
 * a caller exactly when it was deleted on its own, is in the partition the caller works in (a
 * system user's selected partition, else its home; anyone else's home), its type is open there
 * (module on, partition app on, admin-only for admins, the module's delete permission held: system
 * users and the home partition's admins hold every one) and the caller is a system user, an admin
 * of that partition, its owner or its deleter. Its restore then answers 200 and the row is live,
 * its deleter and ledger entry cleared; any other restore answers byte for byte as the restore of
 * a record that never existed and changes nothing. The list shows each record's type, title,
 * deletion time and deleter, newest first, "kept until" its deletion time plus the archive's own
 * retention for the table.
 *
 * Then, deterministically: a record stays restorable until archive:records moves it (at its "kept
 * until", to the second), and then is not found; a folder whose name was taken since is refused
 * with the module's 409 and stays deleted; a subtask its task's deletion took is not listed nor
 * restorable alone, and comes back with its task.
 */
class RecentlyDeletedPropertyTest extends PropertyTestCase
{
    use RefreshDatabase;
    use RouteSweep;

    private const LIST = 'api/recently-deleted';

    /** who may own or have deleted a generated record: anyone, of either partition */
    private const PEOPLE = ['a_member', 'a_admin', 'a_cross_admin', 'b_member', 'b_admin', 'system'];

    /** caller => [user (null: no token), X-Partition-ID (null: none)] */
    private const CALLERS = [
        'a_member' => ['a_member', null],
        'a_member selecting B' => ['a_member', TenantWorld::B],
        'a_cross_admin' => ['a_cross_admin', null],
        'a_cross_admin selecting B' => ['a_cross_admin', TenantWorld::B],
        'a_admin' => ['a_admin', null],
        'a_inactive' => ['a_inactive', null],
        'b_member' => ['b_member', null],
        'b_admin' => ['b_admin', null],
        'system' => ['system', null],
        'system selecting A' => ['system', TenantWorld::A],
        'system selecting B' => ['system', TenantWorld::B],
        'anonymous' => [null, null],
    ];

    /** user => [home partition, the partition whose admins group it is in (null: none), system user, active] (TenantWorld) */
    private const USERS = [
        'a_member' => [TenantWorld::A, null, false, true],
        'a_admin' => [TenantWorld::A, TenantWorld::A, false, true],
        'a_cross_admin' => [TenantWorld::A, TenantWorld::B, false, true],
        'a_inactive' => [TenantWorld::A, null, false, false],
        'b_member' => [TenantWorld::B, null, false, true],
        'b_admin' => [TenantWorld::B, TenantWorld::B, false, true],
        'system' => [TenantWorld::A, null, true, true],
    ];

    private int $sent = 0;

    /** @var array<string, bool> table => has deleted_by */
    private array $deleterColumn = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    // ------------------------------------------------------------------ the model

    /**
     * The partition $user works in on these routes, or null when the request is refused before
     * them (no token, an inactive account, a non-system user selecting a partition not its home).
     */
    private static function workingPartition(?string $user, ?string $header): ?string
    {
        if ($user === null) {
            return null;
        }
        [$home, , $system, $active] = self::USERS[$user];
        if (! $active) {
            return null;
        }
        if ($system) {
            return $header ?? $home;
        }

        return $header === null || $header === $home ? $home : null;
    }

    private static function administers(string $user, string $partition): bool
    {
        [$home, $adminOf, $system] = self::USERS[$user];

        return $system || ($home === $partition && $adminOf === $partition);
    }

    /**
     * @param  array{key: string, table: string, plugin: string, partition: string, state: string, owner: string, deleter: ?string, has_deleter: bool}  $r
     */
    private static function restorable(array $r, string $user, string $w, ?string $revoked, ?string $moduleOff): bool
    {
        if (! in_array($r['state'], ['own', 'own, ledger root'], true) || $r['partition'] !== $w || $r['key'] === $moduleOff) {
            return false;
        }
        $admin = self::administers($user, $w);
        $app = DB::table('partition_apps')->where('partition_id', $w)->where('plugin_id', $r['plugin'])->first();
        if ($app !== null && (! (bool) $app->is_enabled || ((bool) $app->admin_only && ! $admin))) {
            return false;
        }
        [$home, $adminOf, $system] = self::USERS[$user];
        if ($r['key'] === $revoked && ! $system && $adminOf !== $home) {
            return false;
        }

        return $admin || $r['owner'] === $user || ($r['has_deleter'] && $r['deleter'] === $user);
    }

    /**
     * $n generated rows from $seed (its own Mersenne Twister: Eris's mt_rand state is left alone):
     * [state, owner, deleter, minutes since the deletion]. States: deleted on its own 3/7 (with its
     * ledger root entry 1/7 more), live 2/7, taken 1/7; the deleter is nobody 1/4.
     *
     * @return list<array{0: string, 1: string, 2: ?string, 3: int}>
     */
    private static function rows(int $seed, int $n): array
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $states = ['own', 'own', 'own', 'live', 'live', 'taken', 'own, ledger root'];
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = [
                $states[$rng->getInt(0, 6)],
                self::PEOPLE[$rng->getInt(0, count(self::PEOPLE) - 1)],
                $rng->getInt(0, 3) === 0 ? null : self::PEOPLE[$rng->getInt(0, count(self::PEOPLE) - 1)],
                $rng->getInt(1, 200000),
            ];
        }

        return $rows;
    }

    /** A generated record as a failure message names it: "notes/A own, owner a_member, deleter b_admin". */
    private static function describe(array $r): string
    {
        return "{$r['key']}/".($r['partition'] === TenantWorld::A ? 'A' : 'B')." {$r['state']}, owner {$r['owner']}, deleter "
            .($r['has_deleter'] ? ($r['deleter'] ?? 'none') : '(no column)');
    }

    // ------------------------------------------------------------------ requests

    /** @return array{0: int, 1: mixed} status, decoded body */
    private function send(string $caller, string $method, string $uri): array
    {
        [$user, $header] = self::CALLERS[$caller];
        self::flushCaches();
        self::forgetUser();
        $server = ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '10.8.'.intdiv($this->sent % 60000, 250).'.'.($this->sent % 250 + 1)];
        $this->sent++;
        if ($user !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$this->token($user);
        }
        if ($header !== null) {
            $server['HTTP_X_PARTITION_ID'] = $header;
        }
        $response = $this->call($method, '/'.$uri, [], [], [], $server);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    /** The answer to restoring a record that never existed. @return array{0: int, 1: mixed} */
    private function neverExisted(string $caller, string $type = 'notes'): array
    {
        return $this->send($caller, 'POST', "api/recently-deleted/{$type}/".TenantWorld::uuid('never|'.$this->sent).'/restore');
    }

    private function hasDeleter(string $table): bool
    {
        return $this->deleterColumn[$table] ??= Schema::hasColumn($table, 'deleted_by');
    }

    /** A copy of partition A's seeded $table row under a new id, with $changes. */
    private function copyOfSeeded(string $table, string $id, array $changes): void
    {
        $row = (array) DB::table($table)->where('record_id', TenantWorld::rowId(TenantWorld::A, $table))->first();
        $this->assertNotSame([], $row, "A's seeded {$table} row");
        if (isset($row['id']) && is_int($row['id'])) {
            unset($row['id']);
        }
        DB::table($table)->insert(array_replace($row, ['record_id' => $id], $changes));
    }

    // ------------------------------------------------------------------ the property

    #[Test]
    public function test_a_deleted_record_is_seen_and_restored_by_its_deleter_owner_partition_admins_and_system_users_only(): void
    {
        $types = RecentlyDeleted::types();
        $keys = array_keys(RecentlyDeleted::TYPES);
        $this->assertSame($keys, array_keys($types), 'core serves every listed type');
        foreach ($types as $key => $type) {
            foreach ([TenantWorld::A, TenantWorld::B] as $p) {
                $this->assertTrue(DB::table('partition_apps')->where('partition_id', $p)->where('plugin_id', $type->plugin->getId())->exists(), "{$key}'s partition app row");
            }
        }

        // The 42 rows come from one generated seed, not a vector of 42 generated tuples: shrinking
        // such a vector exhausted 4 GB (Eris keeps every shrink candidate's tree); a failure names
        // every row's state in its message instead.
        $this->property(100)->forAll(
            Generators::choose(0, 2147483647),
            Generators::vector(3, Generators::tuple(
                Generators::elements(...$keys),
                Generators::elements(TenantWorld::A, TenantWorld::B),
                Generators::frequency([4, Generators::constant(null)], [1, Generators::constant('off')], [1, Generators::constant('admin_only')])
            )),
            Generators::frequency([3, Generators::constant(null)], [1, Generators::elements(...$keys)]),
            Generators::frequency([4, Generators::constant(null)], [1, Generators::elements(...$keys)]),
            Generators::elements(...array_keys(self::CALLERS)),
            Generators::tuple(
                Generators::choose(0, count($keys) * 2 - 1),
                Generators::frequency([8, Generators::constant('record')], [1, Generators::constant('unknown type')])
            )
        )->then(function (int $seed, array $apps, ?string $revoked, ?string $moduleOff, string $caller, array $target) use ($types, $keys) {
            $rows = self::rows($seed, count($keys) * 2);
            $level = DB::transactionLevel();
            DB::beginTransaction();
            $restoreConfig = null;
            try {
                // the scenario
                $records = [];
                foreach ($rows as $i => [$state, $owner, $deleter, $minutes]) {
                    $key = $keys[intdiv($i, 2)];
                    $p = $i % 2 === 0 ? TenantWorld::A : TenantWorld::B;
                    $type = $types[$key];
                    $id = TenantWorld::rowId($p, $type->table);
                    $hasDeleter = $this->hasDeleter($type->table);
                    $update = ['created_by' => TenantWorld::userId($owner)];
                    if ($state !== 'live') {
                        $update['deleted'] = true;
                        $update['updated_at'] = now()->subMinutes($minutes)->format('Y-m-d H:i:s');
                    }
                    if ($hasDeleter) {
                        $update['deleted_by'] = $state === 'live' || $deleter === null ? null : TenantWorld::userId($deleter);
                    }
                    // (not update()'s count: MySQL counts the rows it changed, 0 for a row already so)
                    $this->assertTrue(DB::table($type->table)->where('record_id', $id)->exists(), "{$type->table}'s seeded row in {$p}");
                    DB::table($type->table)->where('record_id', $id)->update($update);
                    if ($state === 'taken' || $state === 'own, ledger root') {
                        DB::table(DeletionLedger::TABLE)->insert([
                            'batch_id' => TenantWorld::uuid("batch|{$i}"), 'member_table' => $type->table, 'member_id' => $id,
                            'member_class' => $type->model,
                            'taken_by_table' => $state === 'taken' ? 'tasks' : null,
                            'taken_by_id' => $state === 'taken' ? TenantWorld::rowId($p, 'tasks') : null,
                            'created_at' => now()->format('Y-m-d H:i:s'),
                        ]);
                    }
                    $records[$i] = [
                        'key' => $key, 'table' => $type->table, 'plugin' => $type->plugin->getId(), 'partition' => $p, 'id' => $id,
                        'state' => $state, 'owner' => $owner, 'deleter' => $hasDeleter ? $deleter : null, 'has_deleter' => $hasDeleter,
                        'deleted_at' => $update['updated_at'] ?? null,
                    ];
                }
                foreach ($apps as [$key, $p, $flag]) {
                    if ($flag !== null) {
                        DB::table('partition_apps')->where('partition_id', $p)->where('plugin_id', $types[$key]->plugin->getId())
                            ->update($flag === 'off' ? ['is_enabled' => false] : ['admin_only' => true]);
                    }
                }
                if ($revoked !== null) {
                    $permission = DB::table('permissions')->where('name', $types[$revoked]->permission)->value('record_id');
                    DB::table('group_permissions')->where('permission_id', $permission)
                        ->where('group_id', '!=', $this->world->groups[TenantWorld::A]['admins'])->delete();
                }
                if ($moduleOff !== null) {
                    $configKey = 'modules.'.$types[$moduleOff]->module.'.enabled';
                    $restoreConfig = [$configKey, config($configKey)];
                    config([$configKey => false]);
                }

                // the model
                [$user, $header] = self::CALLERS[$caller];
                $w = self::workingPartition($user, $header);
                $expected = [];
                $byItem = [];
                foreach ($records as $r) {
                    $byItem[$r['key'].'/'.$r['id']] = $r;
                    if ($user !== null && $w !== null && self::restorable($r, $user, $w, $revoked, $moduleOff)) {
                        $expected[] = $r['key'].'/'.$r['id'];
                    }
                }
                sort($expected);
                $label = "{$caller} (works in ".($w === null ? 'none' : ($w === TenantWorld::A ? 'A' : 'B')).') revoked '.var_export($revoked, true)
                    .' module off '.var_export($moduleOff, true).' apps '.json_encode(array_values(array_filter($apps, fn ($a) => $a[2] !== null)));

                // the list
                [$status, $body] = $this->send($caller, 'GET', self::LIST);
                if ($w === null) {
                    $this->assertContains($status, [401, 403], "{$label}: refused before the route");
                } else {
                    $this->assertSame(200, $status, "{$label}: ".json_encode($body));
                    $items = $body['result']['items'];
                    $listed = array_map(fn (array $item) => $item['type'].'/'.$item['id'], $items);
                    sort($listed);
                    $show = fn (string $item) => isset($byItem[$item]) ? self::describe($byItem[$item]) : $item;
                    $this->assertSame(array_map($show, $expected), array_map($show, $listed), "{$label}: listed");
                    $this->assertFalse($body['result']['truncated']);
                    $previous = PHP_INT_MAX;
                    foreach ($items as $item) {
                        $r = $byItem[$item['type'].'/'.$item['id']];
                        $type = $types[$r['key']];
                        $this->assertSame($type->label, $item['type_label']);
                        $this->assertIsString($item['title'], "{$r['key']}'s title");
                        $this->assertNotSame('', $item['title']);
                        $deletedAt = Carbon::parse($item['deleted_at']);
                        $this->assertSame(Carbon::parse((string) $r['deleted_at'])->getTimestamp(), $deletedAt->getTimestamp(), 'deleted_at');
                        $this->assertLessThanOrEqual($previous, $deletedAt->getTimestamp(), 'the latest deletion first');
                        $previous = $deletedAt->getTimestamp();
                        if ($r['deleter'] === null) {
                            $this->assertNull($item['deleted_by']);
                        } else {
                            $this->assertSame(TenantWorld::userId($r['deleter']), $item['deleted_by']['id']);
                            $this->assertIsString($item['deleted_by']['name']);
                        }
                        $days = $this->app->make(ArchiveService::class)->keptDays($r['table']);
                        $this->assertSame(
                            $days === null ? null : $deletedAt->copy()->addDays($days)->getTimestamp(),
                            $item['kept_until'] === null ? null : Carbon::parse($item['kept_until'])->getTimestamp(),
                            "{$r['key']}'s kept_until"
                        );
                    }
                }

                // a restore
                [$index, $kind] = $target;
                $r = $records[$index];
                $typeKey = $kind === 'unknown type' ? 'no_such_type' : $r['key'];
                $reference = $this->neverExisted($caller);
                $before = (array) DB::table($r['table'])->where('record_id', $r['id'])->first();
                $ledgerBefore = DB::table(DeletionLedger::TABLE)->where('member_table', $r['table'])->where('member_id', $r['id'])->count();
                [$status, $body] = $this->send($caller, 'POST', "api/recently-deleted/{$typeKey}/{$r['id']}/restore");
                $what = "{$label}: restore {$typeKey}/{$r['id']} (".self::describe($r).')';
                if ($kind === 'record' && in_array($r['key'].'/'.$r['id'], $expected, true)) {
                    $this->assertSame(200, $status, "{$what}: ".json_encode($body));
                    $this->assertSame([$r['key'], $types[$r['key']]->label, $r['id']], [$body['result']['type'], $body['result']['type_label'], $body['result']['id']], $what);
                    $row = DB::table($r['table'])->where('record_id', $r['id'])->first();
                    $this->assertFalse((bool) $row->deleted, "{$what}: live again");
                    if ($r['has_deleter']) {
                        $this->assertNull($row->deleted_by, "{$what}: deleted by no one");
                    }
                    $this->assertSame(0, DB::table(DeletionLedger::TABLE)->where('member_table', $r['table'])->where('member_id', $r['id'])->count(), "{$what}: its ledger entry gone");
                } else {
                    $this->assertSame($reference, [$status, $body], "{$what}: answered as a record that never existed");
                    $this->assertEquals($before, (array) DB::table($r['table'])->where('record_id', $r['id'])->first(), "{$what}: unchanged");
                    $this->assertSame($ledgerBefore, DB::table(DeletionLedger::TABLE)->where('member_table', $r['table'])->where('member_id', $r['id'])->count(), "{$what}: ledger unchanged");
                }
            } finally {
                if ($restoreConfig !== null) {
                    config([$restoreConfig[0] => $restoreConfig[1]]);
                }
                self::rollBackTo($level);
            }
        });
    }

    // ------------------------------------------------------------------ deterministic

    /**
     * "Kept until" is when archive:records moves the record (the table's own retention, the
     * archive's setting): a second before, the archive leaves it; a second after, it moves it, and
     * its restore is a record that does not exist.
     */
    #[Test]
    public function test_a_record_is_restorable_until_the_archive_moves_it_and_then_not_found(): void
    {
        config(['archive.enabled' => true, 'archive.tables.notes.retention_days' => 7]);
        $id = TenantWorld::uuid('recently-deleted|archived note');
        $deletedAt = now()->subDays(3)->startOfSecond();
        $this->copyOfSeeded('notes', $id, ['deleted' => true, 'updated_at' => $deletedAt->format('Y-m-d H:i:s'), 'created_by' => TenantWorld::userId('a_member')]);

        [$status, $body] = $this->send('a_member', 'GET', self::LIST);
        $this->assertSame(200, $status);
        $items = array_values(array_filter($body['result']['items'], fn (array $item) => $item['id'] === $id));
        $this->assertCount(1, $items);
        $keptUntil = Carbon::parse($items[0]['kept_until']);
        $this->assertSame($deletedAt->copy()->addDays(7)->getTimestamp(), $keptUntil->getTimestamp(), 'deleted at + the table\'s retention');

        $archive = $this->app->make(ArchiveService::class);
        Carbon::setTestNow($keptUntil->copy()->subSecond());
        $archive->archiveTable('notes');
        Carbon::setTestNow();
        $this->assertTrue(DB::table('notes')->where('record_id', $id)->exists(), 'a second before its kept_until: still in its table');

        Carbon::setTestNow($keptUntil->copy()->addSecond());
        $result = $archive->archiveTable('notes');
        Carbon::setTestNow();
        $this->assertFalse(DB::table('notes')->where('record_id', $id)->exists(), 'a second after: moved ('.$result->message.')');
        $this->assertSame(1, $result->archived, $result->message);
        $this->assertTrue(DB::table('notes_archive')->where('original_record_id', $id)->exists());

        $restore = $this->send('a_member', 'POST', "api/recently-deleted/notes/{$id}/restore");
        $this->assertSame([404, ['value' => false, 'result' => RecentlyDeleted::NOT_FOUND, 'code' => 404]], $restore);
        $this->assertSame($this->neverExisted('a_member'), $restore);
        [, $body] = $this->send('a_member', 'GET', self::LIST);
        $this->assertSame([], array_values(array_filter($body['result']['items'], fn (array $item) => $item['id'] === $id)));
    }

    /** The module's own restore rule holds: a folder whose name was taken since answers 409 and stays deleted. */
    #[Test]
    public function test_a_folder_whose_name_was_taken_since_is_refused_with_409_and_stays_deleted(): void
    {
        $parent = TenantWorld::rowId(TenantWorld::A, 'folders');
        $old = TenantWorld::uuid('recently-deleted|old folder');
        $new = TenantWorld::uuid('recently-deleted|new folder');
        $this->copyOfSeeded('folders', $old, ['parent_folder_id' => $parent, 'name' => 'Receipts 2026', 'deleted' => true, 'created_by' => TenantWorld::userId('a_member')]);
        $this->copyOfSeeded('folders', $new, ['parent_folder_id' => $parent, 'name' => 'Receipts 2026', 'deleted' => false, 'created_by' => TenantWorld::userId('a_admin')]);

        [$status, $body] = $this->send('a_member', 'POST', "api/recently-deleted/folders/{$old}/restore");
        $this->assertSame(409, $status, json_encode($body));
        $this->assertSame('A folder with this name is in that folder now: rename or move it before restoring this one.', $body['result']);
        $this->assertTrue((bool) DB::table('folders')->where('record_id', $old)->value('deleted'), 'still deleted');

        DB::table('folders')->where('record_id', $new)->update(['name' => 'Receipts 2026 (2)']);
        [$status] = $this->send('a_member', 'POST', "api/recently-deleted/folders/{$old}/restore");
        $this->assertSame(200, $status);
        $this->assertFalse((bool) DB::table('folders')->where('record_id', $old)->value('deleted'));
    }

    /** A subtask its task's deletion took (the module's own delete, the ledger names the taker) comes back with its task only. */
    #[Test]
    public function test_a_subtask_its_tasks_deletion_took_is_not_listed_and_comes_back_with_its_task(): void
    {
        $task = TenantWorld::uuid('recently-deleted|task');
        $subtask = TenantWorld::uuid('recently-deleted|subtask');
        $owner = TenantWorld::userId('a_member');
        $this->copyOfSeeded('tasks', $task, ['parent_task_id' => null, 'created_by' => $owner, 'deleted' => false]);
        $this->copyOfSeeded('tasks', $subtask, ['parent_task_id' => $task, 'created_by' => $owner, 'deleted' => false]);
        $model = RecentlyDeleted::types()['tasks']->model;
        $this->assertTrue((bool) $model::query()->withoutGlobalScopes()->findOrFail($task)->delete());
        $this->assertTrue((bool) DB::table('tasks')->where('record_id', $subtask)->value('deleted'), 'the task\'s deletion took its subtask');

        [, $body] = $this->send('a_member', 'GET', self::LIST);
        $listed = array_map(fn (array $item) => $item['id'], array_filter($body['result']['items'], fn (array $item) => $item['type'] === 'tasks'));
        $this->assertContains($task, $listed);
        $this->assertNotContains($subtask, $listed);

        $this->assertSame($this->neverExisted('a_member', 'tasks'), $this->send('a_member', 'POST', "api/recently-deleted/tasks/{$subtask}/restore"));
        $this->assertTrue((bool) DB::table('tasks')->where('record_id', $subtask)->value('deleted'), 'not restored alone');

        [$status] = $this->send('a_member', 'POST', "api/recently-deleted/tasks/{$task}/restore");
        $this->assertSame(200, $status);
        $this->assertFalse((bool) DB::table('tasks')->where('record_id', $task)->value('deleted'));
        $this->assertFalse((bool) DB::table('tasks')->where('record_id', $subtask)->value('deleted'), 'back with its task');
    }
}
