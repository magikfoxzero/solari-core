<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/PropertyRunsOutsideTestTransaction.php';

use Eris\Generators;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Core\Entity\TableColumns;
use NewSolari\Core\Tests\Property\Support\PropertyRunsOutsideTestTransaction;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * SoftDeletes and SoftDeleteCascade over generated record trees and sequences of deletions and
 * restores (CORE-21; CORE-REL, 2026-12-02; the exact restore since CORE-RESTORE, 2026-12-06: the
 * owner's answer W4-10), on a probe table of its own (a self-referencing tree: a node's children
 * are its cascade relation), created and dropped here on SQLite and MySQL alike, with
 * $cascadeOnRestore true and false (no longer read: both behave the same). After every step,
 * against an independent reference that keeps, for each deleted node, the node whose deletion took
 * it (none: deleted on its own):
 *
 *  - a deletion (deleteWithValidation(), as MiniAppBase deletes) sets deleted and deleted_by on
 *    exactly the node and its live descendants reached through live children - not a node
 *    deleted before, nor anything under it, which keep their own deleted_by;
 *  - a restore clears deleted and deleted_by on exactly the node and what its deletion took: each
 *    child its cascade took, and what that child's took, recursively - not a child deleted on its
 *    own before (nor anything under it), and a node deleted on its own is restored with its own
 *    subtree whatever its parent's state (a cascaded node restored directly too);
 *  - every other row is untouched: deleted, deleted_by and updated_at as they were; created_at
 *    never changes; a touched row's updated_at does not go back;
 *  - the deletion ledger holds one entry per deleted node, naming the node whose deletion took it,
 *    and none for a live node.
 *
 * Before 2026-12-06 a restore cleared every deleted descendant reached through deleted children
 * (cascadeOnRestore) or the node only (verification/tla/relations MCDefectRestoreAllChildren /
 * MCDefectRestoreNoChildren). The coverage gate's outcomes are reached by fixed sequences first
 * (FIXED), then the generated ones.
 */
class SoftDeleteCascadePropertyTest extends PropertyTestCase
{
    use PropertyRunsOutsideTestTransaction;

    public const TABLE = 'sdc_probe_nodes';

    /**
     * Sequences that reach every outcome of the coverage gate by construction: [parent of each
     * node, steps as [node, user] (a user deletes a live node; a deleted node is restored)].
     *
     * @var list<array{list<int|null>, list<int>}>
     */
    private const FIXED = [
        // 0 > 1 > 2: delete 1 on its own, delete 0 (skips 1), restore 0 (1 stays), restore 1 (2 back with it)
        [[null, 0, 1], [1, 0, 0, 1]],
        // 0 > 1, 0 > 2: delete 0 (takes 1, 2), restore 1 directly (its parent deleted), restore 0 (2 back, 1 live)
        [[null, 0, 0], [0, 1, 0]],
    ];

    private const OLD = '2020-01-02 03:04:05';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists(self::TABLE);
        TableColumns::forget();
        Schema::create(self::TABLE, function (Blueprint $t) {
            $t->string('record_id', 36)->primary();
            $t->string('parent_id', 36)->nullable();
            $t->string('title')->nullable();
            $t->boolean('deleted')->default(false);
            $t->string('deleted_by', 36)->nullable();
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists(self::TABLE);
        TableColumns::forget();
        parent::tearDown();
    }

    #[Test]
    public function test_deletions_and_restores_touch_exactly_the_cascade(): void
    {
        $reached = ['cascaded_delete' => 0, 'skipped_deleted_child' => 0, 'cascaded_restore' => 0, 'restore_left_live_child' => 0,
            'restore_left_own_deleted_child' => 0, 'restore_of_taken_node' => 0];
        foreach (self::FIXED as $k => [$parent, $steps]) {
            foreach ([true, false] as $cascadeOnRestore) {
                $this->runSequence($parent, $steps, $cascadeOnRestore, $reached, "fixed {$k}");
            }
        }
        $this->property(150)
            ->forAll(Generators::choose(0, 2147483647), Generators::choose(2, 8), Generators::choose(1, 10), Generators::bool())
            ->then(function (int $seed, int $size, int $count, bool $cascadeOnRestore) use (&$reached): void {
                $rng = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
                // a tree: node i's parent is an earlier node or none
                $parent = [];
                for ($i = 0; $i < $size; $i++) {
                    $parent[$i] = ($i === 0 || $rng->getInt(0, 3) === 0) ? null : $rng->getInt(0, $i - 1);
                }
                $steps = [];
                for ($s = 0; $s < $count; $s++) {
                    $steps[] = $rng->getInt(0, $size - 1);
                }
                $this->runSequence($parent, $steps, $cascadeOnRestore, $reached, "seed {$seed}");
            });

        foreach ($reached as $what => $count) {
            $this->assertGreaterThan(0, $count, "coverage: no step reached '{$what}' (".json_encode($reached).')');
        }
    }

    /**
     * @param  list<int|null>  $parent  each node's parent (an earlier node) or null
     * @param  list<int>  $steps  the node each step deletes (when live) or restores (when deleted)
     * @param  array<string, int>  $reached
     */
    private function runSequence(array $parent, array $steps, bool $cascadeOnRestore, array &$reached, string $label): void
    {
        $model = $cascadeOnRestore ? SdcProbeNode::class : SdcProbeNodeNoRestore::class;
        $size = count($parent);
        DB::table(self::TABLE)->delete();
        DB::table(DeletionLedger::TABLE)->where('member_table', self::TABLE)->delete();

        foreach ($parent as $i => $p) {
            DB::table(self::TABLE)->insert([
                'record_id' => self::id($i), 'parent_id' => $p === null ? null : self::id($p),
                'title' => "node {$i}", 'deleted' => false, 'deleted_by' => null,
                'created_at' => self::OLD, 'updated_at' => self::OLD,
            ]);
        }
        $children = fn (int $n): array => array_keys(array_filter($parent, fn (?int $p): bool => $p === $n));

        // the reference: deleted flags, deleters, and the node whose deletion took each deleted
        // node (null: deleted on its own)
        $del = array_fill(0, $size, false);
        $by = array_fill(0, $size, null);
        $cause = array_fill(0, $size, null);
        $log = ["{$label}: tree ".json_encode($parent).', cascadeOnRestore '.var_export($cascadeOnRestore, true)];
        $users = ['user-1', 'user-2', 'user-3'];

        foreach ($steps as $step => $n) {
            $before = $this->rows($size);
            if (! $del[$n]) {
                // the cascade: the node, and each live child's cascade (the relation's notDeleted scope)
                $user = $users[$step % 3];
                $touched = [];
                $walk = function (int $x) use (&$walk, &$touched, $children, &$del, &$reached): void {
                    $touched[] = $x;
                    foreach ($children($x) as $c) {
                        if ($del[$c]) {
                            $reached['skipped_deleted_child']++;
                        } else {
                            $walk($c);
                        }
                    }
                };
                $walk($n);
                $log[] = "delete {$n} by {$user}: expect ".json_encode($touched);
                $this->assertTrue($model::query()->findOrFail(self::id($n))->deleteWithValidation($user));
                foreach ($touched as $x) {
                    $del[$x] = true;
                    $by[$x] = $user;
                    $cause[$x] = $x === $n ? null : $parent[$x];
                }
                if (count($touched) > 1) {
                    $reached['cascaded_delete']++;
                }
            } else {
                // the restore: the node, and each deleted child whose deletion the node's took, and
                // theirs (a child deleted on its own, or a live one, is left as it is)
                $touched = [];
                if ($cause[$n] !== null) {
                    $reached['restore_of_taken_node']++;
                }
                $walk = function (int $x) use (&$walk, &$touched, $children, &$del, &$cause, &$reached): void {
                    $touched[] = $x;
                    foreach ($children($x) as $c) {
                        if (! $del[$c]) {
                            $reached['restore_left_live_child']++;
                        } elseif ($cause[$c] === $x) {
                            $walk($c);
                        } else {
                            $reached['restore_left_own_deleted_child']++;
                        }
                    }
                };
                $walk($n);
                $log[] = "restore {$n}: expect ".json_encode($touched);
                $this->assertTrue($model::withoutGlobalScope('notDeleted')->findOrFail(self::id($n))->restore());
                foreach ($touched as $x) {
                    $del[$x] = false;
                    $by[$x] = null;
                    $cause[$x] = null;
                }
                if (count($touched) > 1) {
                    $reached['cascaded_restore']++;
                }
            }

            $after = $this->rows($size);
            $trace = "\n  ".implode("\n  ", $log);
            for ($x = 0; $x < $size; $x++) {
                $this->assertSame([$del[$x], $by[$x]], [$after[$x]['deleted'], $after[$x]['deleted_by']], "node {$x}{$trace}");
                $this->assertSame(self::OLD, $after[$x]['created_at'], "node {$x} created_at{$trace}");
                if (in_array($x, $touched, true)) {
                    $this->assertGreaterThanOrEqual($before[$x]['updated_at'], $after[$x]['updated_at'], "node {$x} updated_at went back{$trace}");
                    $this->assertNotSame(self::OLD, $after[$x]['updated_at'], "node {$x} was saved{$trace}");
                } else {
                    $this->assertSame($before[$x], $after[$x], "node {$x} was not to be touched{$trace}");
                }
            }
            // the ledger: one entry per deleted node, naming what took it; none for a live one
            $ledger = [];
            foreach (DB::table(DeletionLedger::TABLE)->where('member_table', self::TABLE)->get() as $entry) {
                $ledger[(int) substr((string) $entry->member_id, 5)] = $entry->taken_by_id === null ? null
                    : [(string) $entry->taken_by_table, (string) $entry->taken_by_id];
            }
            ksort($ledger);
            $expected = [];
            for ($x = 0; $x < $size; $x++) {
                if ($del[$x]) {
                    $expected[$x] = $cause[$x] === null ? null : [self::TABLE, self::id($cause[$x])];
                }
            }
            $this->assertSame($expected, $ledger, "the deletion ledger{$trace}");
        }
    }

    /** @return array<int, array{deleted: bool, deleted_by: string|null, created_at: string, updated_at: string}> */
    private function rows(int $size): array
    {
        $rows = [];
        foreach (DB::table(self::TABLE)->get() as $row) {
            $rows[(int) substr((string) $row->record_id, 5)] = [
                'deleted' => (bool) $row->deleted,
                'deleted_by' => $row->deleted_by === null ? null : (string) $row->deleted_by,
                'created_at' => substr((string) $row->created_at, 0, 19),
                'updated_at' => substr((string) $row->updated_at, 0, 19),
            ];
        }
        ksort($rows);
        $this->assertCount($size, $rows, 'no row lost or added');

        return $rows;
    }

    private static function id(int $i): string
    {
        return 'node-'.$i;
    }

    /**
     * The owner's case (W4-10; CORE-REL's F3, pinned incomplete from 2026-12-02 until the exact
     * restore of 2026-12-06): node-1 deleted on its own, then its parent node-0 (taking node-2),
     * then node-0 restored: node-2 comes back, node-1 stays deleted - with cascadeOnRestore true
     * (it brought node-1 back) and false (it left node-2 deleted) alike.
     */
    #[Test]
    public function test_a_restore_brings_back_exactly_what_the_deletion_took(): void
    {
        $deviations = [];
        foreach ([SdcProbeNode::class => 'with cascadeOnRestore', SdcProbeNodeNoRestore::class => 'without'] as $model => $label) {
            DB::table(self::TABLE)->delete();
            DB::table(DeletionLedger::TABLE)->where('member_table', self::TABLE)->delete();
            foreach ([['node-0', null], ['node-1', 'node-0'], ['node-2', 'node-0']] as [$id, $parentId]) {
                DB::table(self::TABLE)->insert(['record_id' => $id, 'parent_id' => $parentId, 'deleted' => false,
                    'created_at' => self::OLD, 'updated_at' => self::OLD]);
            }
            // node-1 deleted on its own, then the parent (which takes node-2), then the parent restored
            $model::query()->findOrFail('node-1')->deleteWithValidation('user-1');
            $model::query()->findOrFail('node-0')->deleteWithValidation('user-2');
            $model::withoutGlobalScope('notDeleted')->findOrFail('node-0')->restore();

            $deleted = DB::table(self::TABLE)->orderBy('record_id')->pluck('deleted', 'record_id')->map(fn ($d): bool => (bool) $d)->all();
            $exact = ['node-0' => false, 'node-1' => true, 'node-2' => false];
            if ($deleted !== $exact) {
                $deviations[] = "{$label}, the deleted flags after the restore are ".json_encode($deleted);
            }
        }
        $this->assertSame([], $deviations, 'node-1 deleted on its own, then its parent node-0 (taking node-2), then node-0 '
            .'restored should give {"node-0":false,"node-1":true,"node-2":false}');
    }
}

/** A probe tree node declaring $cascadeOnRestore (ChatRoom, Folder, PrivateMessage, IdentityUser, IdentityPartition), no longer read. */
class SdcProbeNode extends BaseEntity
{
    /** @var list<string> */
    protected static array $cascadeOnDelete = ['children'];

    protected static bool $cascadeOnRestore = true;

    protected $table = SoftDeleteCascadePropertyTest::TABLE;

    /** @var list<string> */
    protected $fillable = ['record_id', 'parent_id', 'title'];

    /** @return HasMany<SdcProbeNode, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id', 'record_id');
    }
}

/** The same node without $cascadeOnRestore (Task, Budget, Entity, Person, File, Invoice, ...). */
class SdcProbeNodeNoRestore extends BaseEntity
{
    /** @var list<string> */
    protected static array $cascadeOnDelete = ['children'];

    protected $table = SoftDeleteCascadePropertyTest::TABLE;

    /** @var list<string> */
    protected $fillable = ['record_id', 'parent_id', 'title'];

    /** @return HasMany<SdcProbeNodeNoRestore, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id', 'record_id');
    }
}
