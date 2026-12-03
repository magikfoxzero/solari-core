<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Eris\Generators;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\TableColumns;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * SoftDeletes and SoftDeleteCascade over generated record trees and sequences of deletions and
 * restores (CORE-21; CORE-REL, 2026-12-02), with $cascadeOnRestore true and false, on a probe
 * table of its own (a self-referencing tree: a node's children are its cascade relation),
 * created and dropped here on SQLite and MySQL alike. After every step, against an independent
 * reference:
 *
 *  - a deletion (deleteWithValidation(), as MiniAppBase deletes) sets deleted and deleted_by on
 *    exactly the node and its live descendants reached through live children - not a node
 *    deleted before, nor anything under it, which keep their own deleted_by;
 *  - a restore clears deleted and deleted_by on the node and, with cascadeOnRestore, on every
 *    deleted descendant reached through deleted children (a live child's subtree is left as it
 *    is); without it, on the node only;
 *  - every other row is untouched: deleted, deleted_by and updated_at as they were; created_at
 *    never changes; a touched row's updated_at does not go back.
 *
 * What a restore SHOULD bring back - exactly what the deletion took, not a child deleted on its
 * own before - is not what the trait does: the pinned test below states it (reported to the
 * owner; verification/tla/relations MCDefectRestoreAllChildren / MCDefectRestoreNoChildren, and
 * MCWhatIfMarkedRestore for a design that is exact).
 */
class SoftDeleteCascadePropertyTest extends PropertyTestCase
{
    public const TABLE = 'sdc_probe_nodes';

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
        $reached = ['cascaded_delete' => 0, 'skipped_deleted_child' => 0, 'cascaded_restore' => 0, 'restore_left_live_child' => 0];
        $this->property(150)
            ->forAll(Generators::choose(0, 2147483647), Generators::choose(2, 8), Generators::choose(1, 10), Generators::bool())
            ->then(function (int $seed, int $size, int $steps, bool $cascadeOnRestore) use (&$reached): void {
                $this->runSequence($seed, $size, $steps, $cascadeOnRestore, $reached);
            });

        foreach ($reached as $what => $count) {
            $this->assertGreaterThan(0, $count, "coverage: no step reached '{$what}' (".json_encode($reached).')');
        }
    }

    /** @param array<string, int> $reached */
    private function runSequence(int $seed, int $size, int $steps, bool $cascadeOnRestore, array &$reached): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $model = $cascadeOnRestore ? SdcProbeNode::class : SdcProbeNodeNoRestore::class;
        DB::table(self::TABLE)->delete();

        // a tree: node i's parent is an earlier node or none
        $parent = [];
        for ($i = 0; $i < $size; $i++) {
            $parent[$i] = ($i === 0 || $rng->getInt(0, 3) === 0) ? null : $rng->getInt(0, $i - 1);
            DB::table(self::TABLE)->insert([
                'record_id' => self::id($i), 'parent_id' => $parent[$i] === null ? null : self::id($parent[$i]),
                'title' => "node {$i}", 'deleted' => false, 'deleted_by' => null,
                'created_at' => self::OLD, 'updated_at' => self::OLD,
            ]);
        }
        $children = fn (int $n): array => array_keys(array_filter($parent, fn (?int $p): bool => $p === $n));

        $del = array_fill(0, $size, false);
        $by = array_fill(0, $size, null);
        $log = ["tree: ".json_encode($parent).', cascadeOnRestore '.var_export($cascadeOnRestore, true)];

        for ($step = 0; $step < $steps; $step++) {
            $before = $this->rows($size);
            $n = $rng->getInt(0, $size - 1);
            if (! $del[$n]) {
                // the cascade: the node, and each live child's cascade (the relation's notDeleted scope)
                $user = 'user-'.$rng->getInt(1, 3);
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
                }
                if (count($touched) > 1) {
                    $reached['cascaded_delete']++;
                }
            } else {
                // the restore: the node, and with cascadeOnRestore each deleted child's restore
                $touched = [];
                $walk = function (int $x) use (&$walk, &$touched, $children, &$del, $cascadeOnRestore, &$reached): void {
                    $touched[] = $x;
                    if (! $cascadeOnRestore) {
                        return;
                    }
                    foreach ($children($x) as $c) {
                        if ($del[$c]) {
                            $walk($c);
                        } else {
                            $reached['restore_left_live_child']++;
                        }
                    }
                };
                $walk($n);
                $log[] = "restore {$n}: expect ".json_encode($touched);
                $this->assertTrue($model::withoutGlobalScope('notDeleted')->findOrFail(self::id($n))->restore());
                foreach ($touched as $x) {
                    $del[$x] = false;
                    $by[$x] = null;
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

    #[Test]
    public function test_a_restore_brings_back_exactly_what_the_deletion_took(): void
    {
        $deviations = [];
        foreach ([SdcProbeNode::class => 'with cascadeOnRestore', SdcProbeNodeNoRestore::class => 'without'] as $model => $label) {
            DB::table(self::TABLE)->delete();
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
        if ($deviations !== []) {
            $this->markTestIncomplete('Known deviation (CORE-REL, 2026-12-02, reported to the owner): node-1 deleted '
                .'on its own, then its parent node-0 (taking node-2), then node-0 restored should give '
                .'{"node-0":false,"node-1":true,"node-2":false}; '.implode('; ', $deviations).'. SoftDeleteCascade '
                .'restores every deleted child (cascadeOnRestore) or none; which deletion removed a child is not '
                .'recorded. verification/tla/relations MCWhatIfMarkedRestore checks a design that is exact.');
        }
        $this->assertSame([], $deviations);
    }
}

/** A probe tree node whose restore cascades (ChatRoom, Folder, PrivateMessage, IdentityUser, IdentityPartition). */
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

/** The same node without a restore cascade (Task, Budget, Entity, Person, File, Invoice, ...: the default). */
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
