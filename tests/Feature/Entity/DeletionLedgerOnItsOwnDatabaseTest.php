<?php

namespace NewSolari\Core\Tests\Feature\Entity;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Contracts\HasDeletionEnds;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Core\Entity\TableColumns;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * DeletionLedger's own rules (CORE-47, CORE-51), on probe records of a SQLite file database of its own
 * (SqliteWriteWindow: the probe tables, and the ledger's table only when a test wants it), so it runs the
 * same in the SQLite and the MySQL suite (W8A CORE-MUT, 2026-12-21: DeletionLedger's deleting, restoring,
 * taken, bringBack and forget* became method-restricted security mutation targets):
 *
 * - a restore in progress is known by its record's table AND id: a child of another table that happens
 *   to share the record's id, or whose table and id run together into the record's, still brings back
 *   what its own deletion took;
 * - a restore from inside its own restore (a listener) restores the record only: what its deletion took
 *   comes back after the outer restore's own work, not inside the listener;
 * - a deletion that fails leaves no deletion in progress behind: the next deletion is a top-level one;
 * - without the ledger's table deletions and restores work as before (the record alone comes back) and
 *   forget() / forgetAll() do nothing;
 * - a taken record that is gone, or live again (not through restore()), has its entry forgotten, and the
 *   ones after it still come back;
 * - a taken edge (HasDeletionEnds) whose other end is gone is forgotten, one whose other end was deleted
 *   on its own is handed over to that end, and the ones after each still come back.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class DeletionLedgerOnItsOwnDatabaseTest extends TestCase
{
    protected function tearDown(): void
    {
        DlkOnce::$onRestored = null;
        DlkFail::$failNext = false;
        TableColumns::forget();
        parent::tearDown();
    }

    private function world(bool $ledger = true): void
    {
        $core = dirname((string) (new \ReflectionClass(DeletionLedger::class))->getFileName(), 3);
        $this->openSqliteWindow('dl', migrate: $ledger ? [$core.'/database/migrations/2026_12_06_000700_create_deletion_ledger_table.php'] : false);
        TableColumns::forget();
        $schema = Schema::connection('dl_a');
        $tables = ['dlk_a' => [], 'dlk_ab' => ['a_id'], 'dlk_ac' => ['a_id'], 'dlk_g' => ['ab_id', 'ac_id'],
            'dlk_nodes' => [], 'dlk_edges' => ['from_id', 'to_id'], 'dlk_once' => [], 'dlk_fail' => []];
        foreach ($tables as $name => $keys) {
            $schema->create($name, function (Blueprint $t) use ($keys): void {
                $t->string('record_id', 36)->primary();
                foreach ($keys as $key) {
                    $t->string($key, 36)->nullable();
                }
                $t->boolean('deleted')->default(false);
                $t->string('deleted_by', 36)->nullable();
                $t->timestamps();
            });
        }
    }

    private static function deleted(string $table, string $id): ?bool
    {
        $value = DB::table($table)->where('record_id', $id)->value('deleted');

        return $value === null ? null : (bool) $value;
    }

    /** @return list<string> the members of the entries taken by $table:$id, in the order taken */
    private static function takenIds(string $table, string $id): array
    {
        return DB::table(DeletionLedger::TABLE)->where('taken_by_table', $table)->where('taken_by_id', $id)
            ->orderBy('id')->pluck('member_id')->all();
    }

    #[Test]
    public function test_a_restore_tells_a_record_from_one_of_another_table_with_the_same_or_a_run_together_key(): void
    {
        $this->world();
        // dlk_a:'b1' and dlk_ab:'1' run together as 'dlk_ab1'; dlk_ac:'b1' has dlk_a:'b1''s id
        DlkTop::create(['record_id' => 'b1']);
        DlkAb::create(['record_id' => '1', 'a_id' => 'b1']);
        DlkAc::create(['record_id' => 'b1', 'a_id' => 'b1']);
        DlkG::create(['record_id' => 'g1', 'ab_id' => '1']);
        DlkG::create(['record_id' => 'g2', 'ac_id' => 'b1']);

        DlkTop::withoutGlobalScopes()->findOrFail('b1')->delete();
        $this->assertSame([true, true, true, true, true], [self::deleted('dlk_a', 'b1'), self::deleted('dlk_ab', '1'),
            self::deleted('dlk_ac', 'b1'), self::deleted('dlk_g', 'g1'), self::deleted('dlk_g', 'g2')]);

        $this->assertTrue(DlkTop::withoutGlobalScopes()->findOrFail('b1')->restore());

        // each child brings back what its own deletion took (g1 by dlk_ab:1, g2 by dlk_ac:b1)
        $this->assertSame([false, false, false, false, false], [self::deleted('dlk_a', 'b1'), self::deleted('dlk_ab', '1'),
            self::deleted('dlk_ac', 'b1'), self::deleted('dlk_g', 'g1'), self::deleted('dlk_g', 'g2')]);
        $this->assertSame(0, DB::table(DeletionLedger::TABLE)->count());
    }

    #[Test]
    public function test_a_restore_from_inside_its_own_restore_restores_the_record_only(): void
    {
        $this->world();
        DlkOnce::create(['record_id' => 'o1']);
        DlkG::create(['record_id' => 'og', 'ab_id' => 'o1']);
        DlkOnce::withoutGlobalScopes()->findOrFail('o1')->delete();
        $inside = null;
        DlkOnce::$onRestored = static function (DlkOnce $once) use (&$inside): void {
            $once->restore();                              // again, from its own 'restored' listener
            $inside = self::deleted('dlk_g', 'og');
        };

        $this->assertTrue(DlkOnce::withoutGlobalScopes()->findOrFail('o1')->restore());

        $this->assertTrue($inside, 'the inner restore brought back the record only: its child was still deleted');
        $this->assertFalse(self::deleted('dlk_g', 'og'), 'the outer restore brought the child back');
    }

    #[Test]
    public function test_a_deletion_that_fails_leaves_no_deletion_in_progress_behind(): void
    {
        $this->world();
        DlkFail::create(['record_id' => 'f1']);
        DlkTop::create(['record_id' => 't1']);
        DlkFail::$failNext = true;
        try {
            DlkFail::withoutGlobalScopes()->findOrFail('f1')->delete();
            $this->fail('the deleting listener did not refuse');
        } catch (\RuntimeException $e) {
            $this->assertSame('refused', $e->getMessage());
        }

        DlkTop::withoutGlobalScopes()->findOrFail('t1')->delete();

        $entry = DB::table(DeletionLedger::TABLE)->where('member_table', 'dlk_a')->where('member_id', 't1')->first();
        $this->assertNotNull($entry);
        $this->assertSame([null, null], [$entry->taken_by_table, $entry->taken_by_id], 'a top-level deletion: taken by no one');
        $this->assertSame([false, 0], [self::deleted('dlk_fail', 'f1'), DB::table(DeletionLedger::TABLE)->where('member_table', 'dlk_fail')->count()]);
    }

    #[Test]
    public function test_without_the_ledger_table_a_restore_brings_back_the_record_alone_and_forgetting_does_nothing(): void
    {
        $this->world(ledger: false);
        DlkTop::create(['record_id' => 'n1']);
        DlkAb::create(['record_id' => 'c1', 'a_id' => 'n1']);

        DlkTop::withoutGlobalScopes()->findOrFail('n1')->delete();
        $this->assertSame([true, true], [self::deleted('dlk_a', 'n1'), self::deleted('dlk_ab', 'c1')]);
        $this->assertTrue(DlkTop::withoutGlobalScopes()->findOrFail('n1')->restore());
        DeletionLedger::forget(DB::connection(), 'dlk_ab', ['c1']);
        DeletionLedger::forgetAll(DB::connection(), 'dlk_a', 'n1');

        $this->assertSame([false, true], [self::deleted('dlk_a', 'n1'), self::deleted('dlk_ab', 'c1')], 'nothing was recorded: the record alone');
        $this->assertFalse(Schema::hasTable(DeletionLedger::TABLE));
    }

    #[Test]
    public function test_a_taken_record_gone_or_live_again_is_forgotten_and_the_next_still_comes_back(): void
    {
        $this->world();
        DlkTop::create(['record_id' => 'p5']);
        foreach (['k1', 'k2', 'k3'] as $id) {
            DlkAb::create(['record_id' => $id, 'a_id' => 'p5']);
        }
        DlkTop::withoutGlobalScopes()->findOrFail('p5')->delete();
        [$gone, $revived, $last] = self::takenIds('dlk_a', 'p5');
        DB::table('dlk_ab')->where('record_id', $gone)->delete();                         // archived meanwhile
        DB::table('dlk_ab')->where('record_id', $revived)->update(['deleted' => false]);   // live again, not by restore()

        $this->assertTrue(DlkTop::withoutGlobalScopes()->findOrFail('p5')->restore());

        $this->assertFalse(self::deleted('dlk_ab', $last), 'the one after them comes back');
        $this->assertSame([], DB::table(DeletionLedger::TABLE)->pluck('member_id')->all(), 'their entries are forgotten');
    }

    #[Test]
    public function test_a_taken_edge_whose_end_is_gone_or_deleted_is_forgotten_or_handed_over_and_the_next_still_comes_back(): void
    {
        $this->world();
        foreach (['a', 'b', 'c', 'd'] as $id) {
            DlkNode::create(['record_id' => $id]);
        }
        foreach (['b', 'c', 'd'] as $to) {
            DlkEdge::create(['record_id' => 'a'.$to, 'from_id' => 'a', 'to_id' => $to]);
        }
        DlkNode::withoutGlobalScopes()->findOrFail('a')->delete();
        [$first, $second, $third] = self::takenIds('dlk_nodes', 'a');
        $end = static fn (string $edge): string => (string) DB::table('dlk_edges')->where('record_id', $edge)->value('to_id');
        DB::table('dlk_nodes')->where('record_id', $end($first))->delete();          // gone (archived)
        DlkNode::withoutGlobalScopes()->findOrFail($end($second))->delete();          // deleted on its own, after

        $this->assertTrue(DlkNode::withoutGlobalScopes()->findOrFail('a')->restore());

        $this->assertSame([true, true, false], [self::deleted('dlk_edges', $first), self::deleted('dlk_edges', $second),
            self::deleted('dlk_edges', $third)]);
        $this->assertNull(DeletionLedger::takerOf(DB::connection(), 'dlk_edges', $first), 'an end gone: no deletion holds it');
        $this->assertSame(['dlk_nodes', $end($second)], DeletionLedger::takerOf(DB::connection(), 'dlk_edges', $second),
            'handed over to the end deleted on its own');
    }
}

/** A probe record whose deletion takes children of two tables. */
class DlkTop extends BaseEntity
{
    /** @var list<string> */
    protected static array $cascadeOnDelete = ['abs', 'acs'];

    protected $table = 'dlk_a';

    /** @var list<string> */
    protected $fillable = ['record_id'];

    /** @return HasMany<DlkAb, $this> */
    public function abs(): HasMany
    {
        return $this->hasMany(DlkAb::class, 'a_id', 'record_id');
    }

    /** @return HasMany<DlkAc, $this> */
    public function acs(): HasMany
    {
        return $this->hasMany(DlkAc::class, 'a_id', 'record_id');
    }
}

/** A child of DlkTop whose own deletion takes grandchildren. */
class DlkAb extends BaseEntity
{
    /** @var list<string> */
    protected static array $cascadeOnDelete = ['gs'];

    protected $table = 'dlk_ab';

    /** @var list<string> */
    protected $fillable = ['record_id', 'a_id'];

    /** @return HasMany<DlkG, $this> */
    public function gs(): HasMany
    {
        return $this->hasMany(DlkG::class, 'ab_id', 'record_id');
    }
}

/** DlkTop's other child table. */
class DlkAc extends BaseEntity
{
    /** @var list<string> */
    protected static array $cascadeOnDelete = ['gs'];

    protected $table = 'dlk_ac';

    /** @var list<string> */
    protected $fillable = ['record_id', 'a_id'];

    /** @return HasMany<DlkG, $this> */
    public function gs(): HasMany
    {
        return $this->hasMany(DlkG::class, 'ac_id', 'record_id');
    }
}

/** A grandchild (of DlkAb, DlkAc), or DlkOnce's child. */
class DlkG extends BaseEntity
{
    protected $table = 'dlk_g';

    /** @var list<string> */
    protected $fillable = ['record_id', 'ab_id', 'ac_id'];
}

/** A probe record with a 'restored' listener a test sets once (it is cleared before it runs). */
class DlkOnce extends BaseEntity
{
    /** @var list<string> */
    protected static array $cascadeOnDelete = ['gs'];

    protected $table = 'dlk_once';

    /** @var list<string> */
    protected $fillable = ['record_id'];

    public static ?\Closure $onRestored = null;

    protected static function booted(): void
    {
        static::restored(static function (self $once): void {
            $listener = self::$onRestored;
            self::$onRestored = null;
            if ($listener !== null) {
                $listener($once);
            }
        });
    }

    /** @return HasMany<DlkG, $this> */
    public function gs(): HasMany
    {
        return $this->hasMany(DlkG::class, 'ab_id', 'record_id');
    }
}

/** A probe record whose next deletion a test can make its 'deleting' listener refuse (an exception). */
class DlkFail extends BaseEntity
{
    protected $table = 'dlk_fail';

    /** @var list<string> */
    protected $fillable = ['record_id'];

    public static bool $failNext = false;

    protected static function booted(): void
    {
        static::deleting(static function (): void {
            if (self::$failNext) {
                self::$failNext = false;

                throw new \RuntimeException('refused');
            }
        });
    }
}

/** A probe node: its deletion takes the edges it starts. */
class DlkNode extends BaseEntity
{
    /** @var list<string> */
    protected static array $cascadeOnDelete = ['edges'];

    protected $table = 'dlk_nodes';

    /** @var list<string> */
    protected $fillable = ['record_id'];

    /** @return HasMany<DlkEdge, $this> */
    public function edges(): HasMany
    {
        return $this->hasMany(DlkEdge::class, 'from_id', 'record_id');
    }
}

/** A probe edge that names its two nodes (HasDeletionEnds). */
class DlkEdge extends BaseEntity implements HasDeletionEnds
{
    protected $table = 'dlk_edges';

    /** @var list<string> */
    protected $fillable = ['record_id', 'from_id', 'to_id'];

    public function deletionEnds(): array
    {
        $from = $this->getAttribute('from_id');
        $to = $this->getAttribute('to_id');

        return [['dlk_nodes', is_string($from) ? $from : null], ['dlk_nodes', is_string($to) ? $to : null]];
    }
}
