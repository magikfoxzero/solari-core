<?php

namespace NewSolari\Core\Tests\Unit\Entity;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\Traits\HasHierarchy;
use Tests\TestCase;

/**
 * HasHierarchy's rules (MUT8-CORE, 2026-12-08: its mutation survivors; Task and PrivateMessage use it),
 * on probe models whose depth limit is a subclass's (3), as the trait invites ("override
 * getMaxHierarchyDepth() if needed"):
 *
 *  - the loop check refuses a parent once its walk up meets the depth limit of records, the parent
 *    included (a chain cut off there is too deep even when its top names a record out of reach);
 *    below the limit the move is allowed; a new record is never refused (it can close no loop),
 *    even under a loop already in the data, and a saved one always is (two moves that raced leave
 *    such a loop); a parent that is not a record id (a string) is refused;
 *  - ancestors: nearest first, up to the depth asked (else the model's limit); none for a root
 *    (null or '' parent); the walk ends at a soft-deleted ancestor (listed) and at one out of the
 *    record's partition; a record without a partition finds its ancestors in any; under a loop each
 *    ancestor is listed once; a record is no ancestor of one that does not exist;
 *  - a cascade delete deletes the record and its descendants down to the depth limit (the record at
 *    depth 0), children first, and counts them; deeper ones stay; who deleted is recorded where the
 *    table has deleted_by and a deleter is named ('' names none); an unsaved record cannot be
 *    cascade-deleted; a child relation the model does not define is no relation, and one that
 *    answers something other than a relation is refused (naming it) before anything is deleted.
 */
class HierarchyRulesTest extends TestCase
{
    use RefreshDatabase;

    public const TABLE = 'hierarchy_probe_nodes';

    public const PLAIN = 'hierarchy_probe_plain';

    private const P = 'p-hier';

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::TABLE => true, self::PLAIN => false] as $table => $deletedBy) {
            Schema::dropIfExists($table);
            Schema::create($table, function (Blueprint $t) use ($deletedBy) {
                $t->string('record_id', 36)->primary();
                $t->string('partition_id', 36)->nullable();
                $t->string('parent_id', 36)->nullable();
                $t->string('name')->nullable();
                $t->boolean('deleted')->default(false);
                if ($deletedBy) {
                    $t->string('deleted_by', 36)->nullable();
                }
                $t->timestamps();
            });
        }
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists(self::TABLE);
        Schema::dropIfExists(self::PLAIN);
        parent::tearDown();
    }

    public function test_a_parent_is_refused_once_the_walk_up_meets_the_depth_limit_of_records(): void
    {
        $this->chain(['a' => null, 'b' => 'a', 'c' => 'b']);
        $this->node('x', null);
        $x = $this->load('x');

        $this->assertFalse($x->wouldCreateCircularReference('b'), 'two records up to the root: below the limit');
        $this->assertTrue($x->wouldCreateCircularReference('c'), 'three records up to the root: the limit (3, the subclass\'s)');

        $x->setAttribute('parent_id', 'c');
        try {
            $x->save();
            $this->fail('a parent at the depth limit was saved');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Cannot set parent_id: would create a circular reference', $e->getMessage());
        }
    }

    public function test_a_chain_cut_off_at_the_depth_limit_is_too_deep_even_when_its_top_names_a_record_out_of_reach(): void
    {
        $this->node('z', null, 'p-elsewhere');
        $this->chain(['a' => 'z', 'b' => 'a', 'c' => 'b']);
        $x = $this->load($this->node('x', null));

        $this->assertTrue($x->wouldCreateCircularReference('c'), 'the walk met three records: cut off there');
        $this->assertFalse($x->wouldCreateCircularReference('b'), 'the walk ends at a record of another partition');
    }

    public function test_a_new_record_is_never_refused_even_under_a_loop_already_in_the_data(): void
    {
        $this->node('m', 'n');
        $this->node('n', 'm');
        $new = new ShallowHierarchyProbeNode;
        $new->forceFill(['partition_id' => self::P, 'parent_id' => 'm', 'name' => 'new']);

        $this->assertFalse($new->wouldCreateCircularReference('m'));
        $new->save();
        $this->assertSame('m', DB::table(self::TABLE)->where('name', 'new')->value('parent_id'));
    }

    public function test_a_parent_that_is_not_a_record_id_is_refused_and_nothing_is_saved(): void
    {
        $x = $this->load($this->node('x', null));
        $x->setAttribute('parent_id', 5);

        try {
            $x->save();
            $this->fail('a parent that is not a record id was saved');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('not a record id', $e->getMessage());
        }
        $this->assertNull(DB::table(self::TABLE)->where('record_id', 'x')->value('parent_id'));
    }

    public function test_a_saved_record_cannot_move_under_a_loop_already_in_the_data_whose_ancestors_are_listed_once(): void
    {
        // m and n name each other: two moves that raced (each check passed before the other saved)
        $this->node('m', 'n');
        $this->node('n', 'm');
        $x = HierarchyProbeNode::withoutGlobalScopes()->findOrFail($this->node('x', null));
        $y = HierarchyProbeNode::withoutGlobalScopes()->findOrFail($this->node('y', 'm'));

        $this->assertTrue($x->wouldCreateCircularReference('m'), 'its walk up meets a record twice, well below the limit (20)');
        $this->assertSame(['m', 'n'], $y->getAncestorIds(), 'the walk ends where the loop closes');
    }

    public function test_a_child_relation_that_is_not_a_relation_is_refused_before_anything_is_deleted(): void
    {
        $this->chain(['r' => null, 'c' => 'r']);

        try {
            NotARelationChildrenProbeNode::withoutGlobalScopes()->findOrFail('r')->safeDeleteWithChildren('u-del');
            $this->fail('a child relation that is not a relation was followed');
        } catch (\LogicException $e) {
            $this->assertStringContainsString(NotARelationChildrenProbeNode::class.'::notARelation()', $e->getMessage());
        }
        $this->assertSame(['c' => [0, null], 'r' => [0, null]], $this->deletions(self::TABLE));
    }

    public function test_ancestors_are_listed_nearest_first_up_to_the_depth_asked_and_none_for_a_root(): void
    {
        $this->chain(['a' => null, 'b' => 'a', 'c' => 'b', 'd' => 'c', 'f' => 'd']);
        $this->node('e', '');
        $d = HierarchyProbeNode::withoutGlobalScopes()->findOrFail('d');

        $this->assertSame(['c', 'b', 'a'], $d->getAncestorIds());
        $this->assertSame(['c', 'b'], $d->getAncestorIds(2), 'the depth asked');
        $this->assertSame(['d', 'c', 'b', 'a'], HierarchyProbeNode::withoutGlobalScopes()->findOrFail('f')->getAncestorIds(), 'the trait\'s limit (20)');
        $this->assertSame(['d', 'c', 'b'], $this->load('f')->getAncestorIds(), 'else the model\'s limit (3, the subclass\'s)');
        $this->assertSame(3, $d->getHierarchyDepth());
        $this->assertTrue($d->isDescendantOf('a'));
        $this->assertTrue(HierarchyProbeNode::withoutGlobalScopes()->findOrFail('a')->isAncestorOf('d'));
        $this->assertFalse(HierarchyProbeNode::withoutGlobalScopes()->findOrFail('a')->isAncestorOf('no-such-node'), 'of no record');
        $this->assertSame([], $this->load('a')->getAncestorIds(), 'a root (null parent)');
        $this->assertSame([], $this->load('e')->getAncestorIds(), "a root ('' parent)");
    }

    public function test_the_ancestor_walk_ends_at_a_soft_deleted_ancestor_and_spans_partitions_only_for_a_record_without_one(): void
    {
        $this->chain(['a' => null, 'b' => 'a', 'c' => 'b']);
        $this->node('d', 'c');
        $this->node('loose', 'c', null);
        $this->node('foreign', 'c', 'p-elsewhere');

        $this->assertSame(['c', 'b', 'a'], $this->load('loose')->getAncestorIds(), 'no partition: any partition');
        $this->assertSame(['c'], $this->load('foreign')->getAncestorIds(), 'another partition: the walk ends at its parent');

        DB::table(self::TABLE)->where('record_id', 'b')->update(['deleted' => true]);
        $this->assertSame(['c', 'b'], $this->load('d')->getAncestorIds(), 'a soft-deleted ancestor is listed and ends the walk');
    }

    public function test_a_cascade_delete_goes_down_to_the_depth_limit_children_first_and_counts_what_it_deleted(): void
    {
        // r (depth 0) - c1, c2 (1) - g1 under c1 (2) - gg1 under g1 (3: past the limit of 3 levels)
        $this->chain(['r' => null, 'c1' => 'r', 'c2' => 'r', 'g1' => 'c1', 'gg1' => 'g1']);

        $this->assertSame(4, $this->load('r')->safeDeleteWithChildren('u-del'));

        $this->assertSame(
            ['c1' => [1, 'u-del'], 'c2' => [1, 'u-del'], 'g1' => [1, 'u-del'], 'gg1' => [0, null], 'r' => [1, 'u-del']],
            $this->deletions(self::TABLE),
        );
    }

    public function test_the_deleter_is_recorded_only_when_named_and_where_the_table_has_the_column(): void
    {
        $this->chain(['r' => null, 'c' => 'r']);
        $this->assertSame(2, $this->load('r')->safeDeleteWithChildren(''));
        $this->assertSame(['c' => [1, null], 'r' => [1, null]], $this->deletions(self::TABLE), "'' names no one");

        DB::table(self::PLAIN)->insert(['record_id' => 'plain', 'partition_id' => self::P, 'parent_id' => null, 'deleted' => false,
            'created_at' => now(), 'updated_at' => now()]);
        $plain = PlainHierarchyProbeNode::withoutGlobalScopes()->findOrFail('plain');
        $this->assertSame(1, $plain->safeDeleteWithChildren('u-del'), 'no deleted_by column: deleted all the same');
        $this->assertTrue((bool) DB::table(self::PLAIN)->where('record_id', 'plain')->value('deleted'));
    }

    public function test_an_unsaved_record_cannot_be_cascade_deleted_and_a_child_relation_the_model_lacks_is_none(): void
    {
        try {
            (new ShallowHierarchyProbeNode)->safeDeleteWithChildren('u-del');
            $this->fail('an unsaved record was cascade-deleted');
        } catch (\LogicException $e) {
            $this->assertSame(ShallowHierarchyProbeNode::class.'::safeDeleteWithChildren() needs a saved record', $e->getMessage());
        }
        $this->assertSame(0, DB::table(self::TABLE)->count(), 'nothing written');

        $this->chain(['r' => null, 'c' => 'r']);
        $this->assertSame(1, UnrelatedChildrenProbeNode::withoutGlobalScopes()->findOrFail('r')->safeDeleteWithChildren('u-del'));
        $this->assertSame(['c' => [0, null], 'r' => [1, 'u-del']], $this->deletions(self::TABLE));
    }

    /** @param  array<string, string|null>  $parents  id => parent id, parents first */
    private function chain(array $parents): void
    {
        foreach ($parents as $id => $parent) {
            $this->node($id, $parent);
        }
    }

    private function node(string $id, ?string $parent, ?string $partition = self::P): string
    {
        DB::table(self::TABLE)->insert([
            'record_id' => $id, 'partition_id' => $partition, 'parent_id' => $parent, 'name' => 'Node '.$id,
            'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function load(string $id): ShallowHierarchyProbeNode
    {
        return ShallowHierarchyProbeNode::withoutGlobalScopes()->findOrFail($id);
    }

    /** @return array<string, array{0: int, 1: mixed}> id => [deleted, deleted_by], by id */
    private function deletions(string $table): array
    {
        $out = [];
        foreach (DB::table($table)->orderBy('record_id')->get() as $row) {
            $out[(string) $row->record_id] = [(int) $row->deleted, $row->deleted_by ?? null];
        }

        return $out;
    }
}

/** A node of the probe table: HasHierarchy with the trait's own limit (20). */
class HierarchyProbeNode extends BaseEntity
{
    use HasHierarchy;

    protected $table = HierarchyRulesTest::TABLE;

    protected function getParentColumn(): string
    {
        return 'parent_id';
    }

    protected function getChildRelation(): ?string
    {
        return 'children';
    }

    /** @return HasMany<static, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(static::class, 'parent_id', 'record_id');
    }
}

/** The same nodes, with a subclass's depth limit (3). */
class ShallowHierarchyProbeNode extends HierarchyProbeNode
{
    protected function getMaxHierarchyDepth(): int
    {
        return 3;
    }
}

/** Nodes of a table without deleted_by. */
class PlainHierarchyProbeNode extends ShallowHierarchyProbeNode
{
    protected $table = HierarchyRulesTest::PLAIN;
}

/** Nodes whose child relation names a method that answers something other than a relation. */
class NotARelationChildrenProbeNode extends ShallowHierarchyProbeNode
{
    protected function getChildRelation(): ?string
    {
        return 'notARelation';
    }

    public function notARelation(): string
    {
        return 'children';
    }
}

/** Nodes whose child relation names a method the model does not have. */
class UnrelatedChildrenProbeNode extends ShallowHierarchyProbeNode
{
    protected function getChildRelation(): ?string
    {
        return 'noSuchChildren';
    }
}
