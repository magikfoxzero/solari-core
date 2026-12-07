<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Property/Support/PropertyRunsOutsideTestTransaction.php';

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Contracts\HasDeletionEnds;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Core\Entity\TableColumns;
use NewSolari\Core\Tests\Property\Support\PropertyRunsOutsideTestTransaction;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A record a deletion took that joins two records - an edge, as an investigation's connection joins
 * two nodes - comes back only next to two live ends (HasDeletionEnds; the owner's acceptance of
 * 2026-12-06, INVEST-2's INVS-13 finding; CORE-RESTORE; coverage/core.md CORE-51). The same rule
 * as a relationship row's (CORE-47): an end deleted on its own after the deletion gets the edge
 * handed over (DeletionLedger::handOver()) and brings it back with its own restore; an end that is
 * gone (archived) leaves it deleted for good, its entry forgotten. A record that names no ends is
 * restored as before.
 *
 * Probe tables of their own (no foreign keys: an end can be gone), in a migrated database without a
 * transaction around the test (the DDL), SQLite and MySQL alike.
 */
class DeletionEndsTest extends TestCase
{
    use PropertyRunsOutsideTestTransaction;

    public const NODES = 'dle_probe_nodes';

    public const EDGES = 'dle_probe_edges';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropTables();
        TableColumns::forget();
        Schema::create(self::NODES, function (Blueprint $t) {
            $t->string('record_id', 36)->primary();
            $t->boolean('deleted')->default(false);
            $t->string('deleted_by', 36)->nullable();
            $t->timestamps();
        });
        Schema::create(self::EDGES, function (Blueprint $t) {
            $t->string('record_id', 36)->primary();
            $t->string('from_id', 36);
            $t->string('to_id', 36);
            $t->boolean('deleted')->default(false);
            $t->string('deleted_by', 36)->nullable();
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        DleProbeNode::$edgeClass = DleProbeEdge::class;
        $this->dropTables();
        TableColumns::forget();
        parent::tearDown();
    }

    private function dropTables(): void
    {
        Schema::dropIfExists(self::EDGES);
        Schema::dropIfExists(self::NODES);
    }

    /** @param  class-string<DleProbeEdge|DleProbePlainEdge>  $edge */
    private function world(string $edge = DleProbeEdge::class): void
    {
        DleProbeNode::$edgeClass = $edge;
        foreach (['a', 'b'] as $id) {
            DleProbeNode::create(['record_id' => $id]);
        }
        $edge::create(['record_id' => 'ab', 'from_id' => 'a', 'to_id' => 'b']);
    }

    private static function deleted(string $table, string $id): ?bool
    {
        $value = DB::table($table)->where('record_id', $id)->value('deleted');

        return $value === null ? null : (bool) $value;
    }

    private static function node(string $id): DleProbeNode
    {
        return DleProbeNode::withoutGlobalScopes()->findOrFail($id);
    }

    #[Test]
    public function test_an_edge_waits_for_its_other_end_deleted_after_and_comes_back_with_it(): void
    {
        $this->world();
        self::node('a')->delete();                    // takes the edge
        self::node('b')->delete();                    // on its own, after
        $this->assertTrue(self::node('a')->restore());

        $this->assertTrue(self::deleted(self::EDGES, 'ab'), 'its other end is deleted: not restored');
        $this->assertSame([self::NODES, 'b'], DeletionLedger::takerOf(DB::connection(), self::EDGES, 'ab'), 'handed over to that end');

        $this->assertTrue(self::node('b')->restore());
        $this->assertFalse(self::deleted(self::EDGES, 'ab'), 'back with it');
        $this->assertNull(DeletionLedger::takerOf(DB::connection(), self::EDGES, 'ab'));
    }

    #[Test]
    public function test_an_edge_whose_ends_are_both_live_comes_back_with_its_taker(): void
    {
        $this->world();
        self::node('b')->delete();                    // takes the edge (incoming)
        $this->assertTrue(self::node('b')->restore());
        $this->assertFalse(self::deleted(self::EDGES, 'ab'));
    }

    #[Test]
    public function test_an_edge_whose_other_end_is_gone_stays_deleted(): void
    {
        $this->world();
        self::node('a')->delete();
        self::node('b')->delete();
        DB::table(self::NODES)->where('record_id', 'b')->delete();   // b archived: gone for good
        $this->assertTrue(self::node('a')->restore());

        $this->assertTrue(self::deleted(self::EDGES, 'ab'), 'never back');
        $this->assertNull(DeletionLedger::takerOf(DB::connection(), self::EDGES, 'ab'), 'no deletion holds it now');
    }

    #[Test]
    public function test_an_edge_that_names_no_ends_is_restored_as_before(): void
    {
        $this->world(DleProbePlainEdge::class);
        self::node('a')->delete();
        self::node('b')->delete();
        $this->assertTrue(self::node('a')->restore());
        $this->assertFalse(self::deleted(self::EDGES, 'ab'), 'without HasDeletionEnds the ledger cannot tell: restored with its taker');
    }

    #[Test]
    public function test_the_public_hand_over_moves_a_deleted_rows_entry_to_another_record(): void
    {
        $this->world();
        self::node('a')->delete();
        $edge = DleProbeEdge::withoutGlobalScopes()->findOrFail('ab');
        DeletionLedger::handOver($edge, self::NODES, 'b');
        $this->assertSame([self::NODES, 'b'], DeletionLedger::takerOf(DB::connection(), self::EDGES, 'ab'));

        $this->assertTrue(self::node('a')->restore());
        $this->assertTrue(self::deleted(self::EDGES, 'ab'), 'a\'s restore no longer brings it back');
    }

    #[Test]
    public function test_the_public_hand_over_writes_an_entry_for_a_deleted_row_that_has_none(): void
    {
        $this->world();
        $edge = DleProbeEdge::findOrFail('ab');
        // deleted by a raw update (no model event): the ledger has no entry for it at all
        DB::table(self::EDGES)->where('record_id', 'ab')->update(['deleted' => true]);
        $this->assertSame(0, DB::table('deletion_ledger')->where('member_table', self::EDGES)->count());
        self::node('b')->delete();

        DeletionLedger::handOver($edge, self::NODES, 'b');
        $this->assertSame([self::NODES, 'b'], DeletionLedger::takerOf(DB::connection(), self::EDGES, 'ab'));
        $this->assertTrue(self::node('b')->restore());
        $this->assertFalse(self::deleted(self::EDGES, 'ab'), 'back with the record it was handed to');
    }
}

/** A probe node: its deletion takes the edges at either end. */
class DleProbeNode extends BaseEntity
{
    /** @var list<string> */
    protected static array $cascadeOnDelete = ['outEdges', 'inEdges'];

    protected $table = DeletionEndsTest::NODES;

    /** @var list<string> */
    protected $fillable = ['record_id'];

    /** @var class-string<DleProbeEdge|DleProbePlainEdge> the edge model the cascade loads */
    public static string $edgeClass = DleProbeEdge::class;

    /** @return HasMany<DleProbeEdge|DleProbePlainEdge, $this> */
    public function outEdges(): HasMany
    {
        return $this->hasMany(self::$edgeClass, 'from_id', 'record_id');
    }

    /** @return HasMany<DleProbeEdge|DleProbePlainEdge, $this> */
    public function inEdges(): HasMany
    {
        return $this->hasMany(self::$edgeClass, 'to_id', 'record_id');
    }
}

/** A probe edge that names its two nodes. */
class DleProbeEdge extends BaseEntity implements HasDeletionEnds
{
    protected $table = DeletionEndsTest::EDGES;

    /** @var list<string> */
    protected $fillable = ['record_id', 'from_id', 'to_id'];

    public function deletionEnds(): array
    {
        $from = $this->getAttribute('from_id');
        $to = $this->getAttribute('to_id');

        return [[DeletionEndsTest::NODES, is_string($from) ? $from : null], [DeletionEndsTest::NODES, is_string($to) ? $to : null]];
    }
}

/** The same edge without HasDeletionEnds (a record whose ends the ledger cannot know). */
class DleProbePlainEdge extends BaseEntity
{
    protected $table = DeletionEndsTest::EDGES;

    /** @var list<string> */
    protected $fillable = ['record_id', 'from_id', 'to_id'];
}
