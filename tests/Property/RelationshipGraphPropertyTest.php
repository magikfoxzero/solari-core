<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/PropertyIterationsRollBack.php';

use Eris\Generators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Core\Tests\Property\Support\PropertyIterationsRollBack;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Notes\Models\Note;
use PHPUnit\Framework\Attributes\Test;

/**
 * The relationship graph through the real routes (CORE-20; CORE-REL, 2026-12-02). Generated
 * sequences of link (POST /api/notes/{id}/relationships), unlink (DELETE .../relationships/{rel}),
 * sync (POST .../relationships/sync), record deletion (DELETE /api/notes/{id}) and restore (the
 * model: no route restores a note), by a member of partition A and a system user working in A,
 * over three notes of A and one of B, with two relationship types. After every step, against an
 * independent reference of the rows:
 *
 *  - every answer is the reference's (201 / 200 / 404; never a 5xx);
 *  - no row, live or deleted, joins two partitions, and each row is in its ends' partition;
 *  - a live row has two live ends (a deletion soft-deletes its record's rows);
 *  - at most one live row per pair and type, in either direction;
 *  - the live rows are exactly the reference's: what was linked and not unlinked, minus the rows
 *    a deletion took (a restore brings none back: RelationshipRestorePinnedTest pins that);
 *  - the records' deleted flags are the reference's.
 *
 * A coverage gate fails the run unless it linked again after an unlink or a restore (the unique
 * key), had a system user's cross-partition link refused, and ran every kind of step.
 *
 * Before 2026-12-02 linking two notes again after their link was removed answered 500
 * (idx_unique_relationship covers deleted rows; HasUnifiedRelationships::attachEntity looked for
 * live ones only), and a system user's target was looked up in every partition.
 * Record-level access (who may link what) is CORE-09's (tla/authz) and not generated here: both
 * actors may write every note of A.
 */
class RelationshipGraphPropertyTest extends PropertyTestCase
{
    use PropertyIterationsRollBack;
    use RefreshDatabase;

    private const A = 'part-relgraph-0000-0000-00000000000a';

    private const B = 'part-relgraph-0000-0000-00000000000b';

    private const TYPES = ['related_to', 'cites'];

    private const ENTITIES = ['a1', 'a2', 'a3'];

    private const NOTES = ['a1', 'a2', 'a3', 'b1'];

    /** @var array<string, IdentityUser> owner (member of A), sys (system user, home A), other (member of B) */
    private array $users = [];

    /** @var array<string, string> note name => record_id */
    private array $ids = [];

    /** @var array<string, int> what the run reached (the coverage gate) */
    private array $reached = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // only the graph is under test: no limiter may refuse a generated request
        config([
            'ratelimits.global.max_attempts' => 1000000,
            'ratelimits.global.max_attempts_limit' => 1000000,
            'ratelimits.write.standard' => ['max_attempts' => 1000000, 'decay_minutes' => 1],
            'ratelimits.write.strict' => ['max_attempts' => 1000000, 'decay_minutes' => 1],
        ]);

        IdentityPartition::create(['record_id' => self::A, 'name' => 'Relationship graph A']);
        IdentityPartition::create(['record_id' => self::B, 'name' => 'Relationship graph B']);
        $this->users['owner'] = $this->user('relgraph_owner', self::A, false);
        $this->users['sys'] = $this->user('relgraph_sys', self::A, true);
        $this->users['other'] = $this->user('relgraph_other', self::B, false);

        $permissions = [];
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permissions[] = Permission::create([
                'record_id' => (string) Str::uuid(),
                'name' => "notes.{$action}",
                'permission_type' => 'entity',
                'entity_type' => 'notes',
            ])->record_id;
        }
        foreach ([self::A => ['owner', 'sys'], self::B => ['other']] as $partition => $members) {
            $group = Group::create([
                'record_id' => (string) Str::uuid(),
                'name' => 'Members',
                'partition_id' => $partition,
                'is_active' => true,
            ]);
            foreach ($permissions as $permission) {
                $group->assignPermission($permission);
            }
            foreach ($members as $member) {
                $group->addUser($this->users[$member]->record_id);
            }
            app(\NewSolari\Core\Contracts\PartitionAppServiceContract::class)->initializeDefaults($partition, true);
        }

        foreach (self::NOTES as $name) {
            $note = new Note;
            $note->forceFill([
                'record_id' => (string) Str::uuid(),
                'partition_id' => $name === 'b1' ? self::B : self::A,
                'created_by' => $this->users[$name === 'b1' ? 'other' : 'owner']->record_id,
                'title' => "relgraph {$name}",
                'content' => "relgraph {$name} body",
                'is_public' => false,
            ])->save();
            $this->ids[$name] = (string) $note->record_id;
        }
    }

    private function user(string $username, string $partition, bool $system): IdentityUser
    {
        $user = new IdentityUser;
        $user->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $partition,
            'username' => $username,
            'email' => "{$username}@example.com",
            'password_hash' => 'password',
            'is_active' => true,
            'is_system_user' => $system,
        ])->save();
        DB::table('identity_user_partitions')->insert(['user_id' => $user->record_id, 'partition_id' => $partition]);

        return $user;
    }

    #[Test]
    public function test_the_graph_through_the_routes_equals_the_reference(): void
    {
        $this->property(60)
            ->forAll(Generators::choose(0, 2147483647), Generators::choose(3, 14))
            ->then(function (int $seed, int $steps): void {
                self::rolledBack(fn () => $this->runSequence($seed, $steps));
            });

        foreach (['link', 'relink', 'sys_cross_partition_refused', 'unlink', 'sync', 'delete', 'restore', 'link_after_restore'] as $what) {
            $this->assertGreaterThan(0, $this->reached[$what] ?? 0, "coverage: no step reached '{$what}' (".json_encode($this->reached).')');
        }
    }

    private function runSequence(int $seed, int $steps): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $pick = static fn (array $xs): mixed => $xs[$rng->getInt(0, count($xs) - 1)];

        // the reference: deleted flags; live rows as "type|x|y" (x < y: either direction)
        $del = array_fill_keys(self::NOTES, false);
        $live = [];
        $restored = [];
        $log = [];

        for ($i = 0; $i < $steps; $i++) {
            $kind = $pick(['link', 'link', 'link', 'unlink', 'unlink', 'sync', 'delete', 'restore', 'restore']);
            $actor = $pick(['owner', 'sys']);
            $type = $pick(self::TYPES);

            if ($kind === 'link') {
                // half the links go again where a row was removed (an unlink, a sync, a deletion):
                // the unique key's case, which random pairs reach too rarely
                $twins = $rng->getInt(0, 1) === 0 ? $this->deletedRows() : [];
                if ($twins !== []) {
                    [$s, $t, $type] = $pick($twins);
                } else {
                    $s = $pick(self::ENTITIES);
                    $t = $pick(array_values(array_diff(self::NOTES, [$s])));
                }
                $expected = ($del[$s] || $t === 'b1' || $del[$t]) ? 404 : 201;
                $deletedTwin = $this->hasDeletedRow($s, $t, $type) && ! isset($live[self::key($type, $s, $t)]);
                $response = $this->send($actor, 'POST', "/api/notes/{$this->ids[$s]}/relationships", [
                    'target_type' => 'note',
                    'target_id' => $this->ids[$t],
                    'relationship_type' => $type,
                ]);
                $log[] = "{$actor} links {$s} -> {$t} ({$type}): ".$response->status();
                $this->assertStatus($expected, $response, $log);
                if ($expected === 201) {
                    $live[self::key($type, $s, $t)] = true;
                    $this->reach('link');
                    if ($deletedTwin) {
                        $this->reach('relink');
                    }
                    if (isset($restored[$s]) || isset($restored[$t])) {
                        $this->reach('link_after_restore');
                    }
                } elseif ($actor === 'sys' && $t === 'b1' && ! $del[$s]) {
                    $this->reach('sys_cross_partition_refused');
                }
            } elseif ($kind === 'unlink') {
                $e = $pick(self::ENTITIES);
                $rows = $del[$e] ? [] : $this->liveRowsOf($e);
                if ($rows === []) {
                    continue;
                }
                $row = $pick($rows);
                $response = $this->send($actor, 'DELETE', "/api/notes/{$this->ids[$e]}/relationships/{$row['record_id']}");
                $log[] = "{$actor} unlinks {$row['key']} from {$e}: ".$response->status();
                $this->assertStatus(200, $response, $log);
                unset($live[$row['key']]);
                $this->reach('unlink');
            } elseif ($kind === 'sync') {
                $s = $pick(self::ENTITIES);
                $others = array_values(array_diff(self::NOTES, [$s]));
                $targets = array_values(array_filter($others, fn () => $rng->getInt(0, 1) === 1));
                if ($targets === []) {
                    $targets = [$pick($others)];
                }
                $refused = $del[$s] || array_filter($targets, fn (string $t): bool => $t === 'b1' || $del[$t]) !== [];
                $response = $this->send($actor, 'POST', "/api/notes/{$this->ids[$s]}/relationships/sync", [
                    'target_type' => 'note',
                    'relationship_type' => $type,
                    'entities' => array_map(fn (string $t): string => $this->ids[$t], $targets),
                ]);
                $log[] = "{$actor} syncs {$s} to [".implode(', ', $targets)."] ({$type}): ".$response->status();
                $this->assertStatus($refused ? 404 : 200, $response, $log);
                if (! $refused) {
                    foreach ($others as $y) {
                        if (in_array($y, $targets, true)) {
                            $live[self::key($type, $s, $y)] = true;
                        } else {
                            unset($live[self::key($type, $s, $y)]);
                        }
                    }
                    $this->reach('sync');
                }
            } elseif ($kind === 'delete') {
                $r = $pick(self::ENTITIES);
                $response = $this->send($actor, 'DELETE', "/api/notes/{$this->ids[$r]}");
                $log[] = "{$actor} deletes {$r}: ".$response->status();
                if ($del[$r]) {
                    $this->assertStatus(404, $response, $log);
                } else {
                    $this->assertTrue($response->status() >= 200 && $response->status() < 300, implode("\n", $log)."\n".$response->getContent());
                    $del[$r] = true;
                    foreach (array_keys($live) as $key) {
                        if (in_array($r, array_slice(explode('|', $key), 1), true)) {
                            unset($live[$key]);
                        }
                    }
                    $this->reach('delete');
                }
            } else {
                $deleted = array_keys(array_filter(array_intersect_key($del, array_flip(self::ENTITIES))));
                if ($deleted === []) {
                    continue;
                }
                $r = $pick($deleted);
                $note = Note::withoutGlobalScopes()->findOrFail($this->ids[$r]);
                $this->assertTrue($note->restore(), "restore {$r}");
                $log[] = "restore {$r}";
                $del[$r] = false;
                $restored[$r] = true;
                $this->reach('restore');
            }

            $this->assertDatabaseIsTheReference($del, $live, $log);
        }
    }

    /**
     * @param  array<string, bool>  $del
     * @param  array<string, true>  $live
     * @param  list<string>  $log
     */
    private function assertDatabaseIsTheReference(array $del, array $live, array $log): void
    {
        $trace = "\nsteps:\n  ".implode("\n  ", $log);
        $names = array_flip($this->ids);
        $notes = DB::table('notes')->whereIn('record_id', array_values($this->ids))->get(['record_id', 'partition_id', 'deleted']);
        $part = [];
        foreach ($notes as $note) {
            $name = $names[$note->record_id];
            $part[$name] = $note->partition_id;
            $this->assertSame($del[$name], (bool) $note->deleted, "note {$name} deleted flag{$trace}");
        }

        $liveFound = [];
        foreach (DB::table('entity_relationships')->get() as $row) {
            $this->assertSame(['note', 'note'], [$row->source_type, $row->target_type], "a row of another type{$trace}");
            $s = $names[$row->source_id] ?? null;
            $t = $names[$row->target_id] ?? null;
            $this->assertNotNull($s, "a row from an unknown record{$trace}");
            $this->assertNotNull($t, "a row to an unknown record{$trace}");
            $this->assertSame($part[$s], $part[$t], "a row between partitions: {$s} -> {$t} ({$row->relationship_type}){$trace}");
            $this->assertSame($part[$s], $row->partition_id, "a row outside its ends' partition: {$s} -> {$t}{$trace}");
            if ((bool) $row->deleted) {
                continue;
            }
            $this->assertFalse($del[$s] || $del[$t], "a live row with a deleted end: {$s} -> {$t}{$trace}");
            $key = self::key((string) $row->relationship_type, $s, $t);
            $this->assertArrayNotHasKey($key, $liveFound, "two live rows for {$key}{$trace}");
            $liveFound[$key] = true;
        }
        ksort($liveFound);
        ksort($live);
        $this->assertSame(array_keys($live), array_keys($liveFound), "the live rows{$trace}");
    }

    private function send(string $actor, string $method, string $uri, array $body = []): TestResponse
    {
        // the next request starts without a user, as a fresh PHP process does
        $guard = Auth::guard();
        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        }

        return $this->authenticateAs($this->users[$actor], self::A)->json($method, $uri, $body);
    }

    /** @param list<string> $log */
    private function assertStatus(int $expected, TestResponse $response, array $log): void
    {
        $this->assertSame($expected, $response->status(), "status\nsteps:\n  ".implode("\n  ", $log)."\n".$response->getContent());
    }

    /** @return list<array{record_id: string, key: string}> the live rows touching a note */
    private function liveRowsOf(string $name): array
    {
        $names = array_flip($this->ids);
        $rows = [];
        foreach (DB::table('entity_relationships')->where('deleted', false)
            ->where(fn ($q) => $q->where('source_id', $this->ids[$name])->orWhere('target_id', $this->ids[$name]))
            ->orderBy('record_id')->get() as $row) {
            $rows[] = [
                'record_id' => (string) $row->record_id,
                'key' => self::key((string) $row->relationship_type, $names[$row->source_id], $names[$row->target_id]),
            ];
        }

        return $rows;
    }

    /** @return list<array{string, string, string}> [source, target, type] of every deleted row */
    private function deletedRows(): array
    {
        $names = array_flip($this->ids);
        $rows = [];
        foreach (DB::table('entity_relationships')->where('deleted', true)->orderBy('record_id')->get() as $row) {
            $rows[] = [$names[$row->source_id], $names[$row->target_id], (string) $row->relationship_type];
        }

        return $rows;
    }

    private function hasDeletedRow(string $s, string $t, string $type): bool
    {
        return DB::table('entity_relationships')->where('deleted', true)
            ->where('source_id', $this->ids[$s])->where('target_id', $this->ids[$t])
            ->where('relationship_type', $type)->exists();
    }

    private static function key(string $type, string $x, string $y): string
    {
        return $type.'|'.min($x, $y).'|'.max($x, $y);
    }

    private function reach(string $what): void
    {
        $this->reached[$what] = ($this->reached[$what] ?? 0) + 1;
    }
}
