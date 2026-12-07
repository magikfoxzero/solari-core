<?php

namespace NewSolari\Core\Tests\Unit\Entity;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\Traits\HasHierarchy;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * HasHierarchy's loop check walks soft-deleted ancestors too (verification/smt/m20_trees.py (T4);
 * coverage/core.md CORE-48; CORE-RESTORE, 2026-12-05, the owner's "fix the known red tests too").
 *
 * wouldCreateCircularReference() looked each ancestor up through the notDeleted scope, so its walk
 * ended at a soft-deleted record: a parent change that closed a loop through one was saved, and
 * restoring that record (an exact restore brings it back with its parent column as it was) left a
 * loop in the live tree. A row that is gone (archived) cannot come back, so the walk ends there.
 *
 * The probe: a < b < c (c's parent is b, b's is a), all in one partition; b soft-deleted by a raw
 * update (no cascade: only the walk is under test).
 */
class HasHierarchyDeletedAncestorTest extends TestCase
{
    public const TABLE = 'hh_probe_nodes';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists(self::TABLE);
        Schema::create(self::TABLE, function (Blueprint $t) {
            $t->string('record_id', 36)->primary();
            $t->string('partition_id', 36)->nullable();
            $t->string('parent_id', 36)->nullable();
            $t->boolean('deleted')->default(false);
            $t->timestamps();
        });
        foreach ([['hh-a', null], ['hh-b', 'hh-a'], ['hh-c', 'hh-b'], ['hh-d', null]] as [$id, $parent]) {
            DB::table(self::TABLE)->insert(['record_id' => $id, 'partition_id' => 'hh-part', 'parent_id' => $parent,
                'deleted' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists(self::TABLE);
        parent::tearDown();
    }

    private static function node(string $id): HhProbeNode
    {
        return HhProbeNode::withoutGlobalScopes()->findOrFail($id);
    }

    #[Test]
    public function test_a_loop_through_a_soft_deleted_ancestor_is_refused(): void
    {
        DB::table(self::TABLE)->where('record_id', 'hh-b')->update(['deleted' => true]);

        // a under c: c -> b (deleted) -> a, a loop once b is restored
        $this->assertTrue(self::node('hh-a')->wouldCreateCircularReference('hh-c'), 'the walk stopped at the deleted b');

        $a = self::node('hh-a');
        $a->setAttribute('parent_id', 'hh-c');
        try {
            $a->save();
            $this->fail('a parent change closing a loop through a soft-deleted record was saved');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('circular reference', $e->getMessage());
        }
        $this->assertNull(DB::table(self::TABLE)->where('record_id', 'hh-a')->value('parent_id'), 'nothing written');

        // and the deleted record comes back without a loop
        DB::table(self::TABLE)->where('record_id', 'hh-b')->update(['deleted' => false]);
        $this->assertTrue(self::node('hh-a')->wouldCreateCircularReference('hh-c'));
    }

    #[Test]
    public function test_a_move_under_a_deleted_records_subtree_that_closes_no_loop_is_accepted(): void
    {
        DB::table(self::TABLE)->where('record_id', 'hh-b')->update(['deleted' => true]);

        // d under c: c -> b (deleted) -> a -> root; d is on no chain
        $this->assertFalse(self::node('hh-d')->wouldCreateCircularReference('hh-c'));
        $d = self::node('hh-d');
        $d->setAttribute('parent_id', 'hh-c');
        $this->assertTrue($d->save());
        $this->assertSame('hh-c', DB::table(self::TABLE)->where('record_id', 'hh-d')->value('parent_id'));
    }

    #[Test]
    public function test_a_gone_ancestor_ends_the_walk(): void
    {
        // b archived (no longer in its table): c's chain ends at c; a under c is no loop now
        DB::table(self::TABLE)->where('record_id', 'hh-b')->delete();
        $this->assertFalse(self::node('hh-a')->wouldCreateCircularReference('hh-c'));
    }

    #[Test]
    public function test_a_live_loop_and_a_self_parent_are_still_refused(): void
    {
        $this->assertTrue(self::node('hh-a')->wouldCreateCircularReference('hh-c'));
        $this->assertTrue(self::node('hh-a')->wouldCreateCircularReference('hh-a'));
        $this->assertFalse(self::node('hh-c')->wouldCreateCircularReference('hh-d'));
    }

    #[Test]
    public function test_the_walk_keeps_to_the_records_partition_for_deleted_rows_too(): void
    {
        // b deleted and moved to another partition: a's walk from c meets a row of another tenant and stops
        DB::table(self::TABLE)->where('record_id', 'hh-b')->update(['deleted' => true, 'partition_id' => 'hh-other']);
        $this->assertFalse(self::node('hh-a')->wouldCreateCircularReference('hh-c'));
    }
}

/** A probe node with HasHierarchy (Task and PrivateMessage are its hosts in the modules). */
class HhProbeNode extends BaseEntity
{
    use HasHierarchy;

    protected $table = HasHierarchyDeletedAncestorTest::TABLE;

    /** @var list<string> */
    protected $fillable = ['record_id', 'partition_id', 'parent_id'];

    protected function getParentColumn(): string
    {
        return 'parent_id';
    }
}
