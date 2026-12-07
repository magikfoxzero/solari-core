<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Property/Support/PropertyRunsOutsideTestTransaction.php';

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\TableColumns;
use NewSolari\Core\Tests\Property\Support\PropertyRunsOutsideTestTransaction;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A cascade deletes every child, however many (RESTORE-RAW's finding, 2026-12-06; CORE-RESTORE;
 * coverage/core.md CORE-53). SoftDeleteCascade walked a relation with each(), which reads it in
 * pages of 1,000 by OFFSET; the relation leaves deleted rows out, so each page's deletes moved the
 * next rows down into the pages already read: past 1,000 live children some were never deleted (1,005
 * children left 5 live) and the deletion ledger never recorded them, so they stayed live after the
 * parent's deletion and its restore. Now it walks the relation by its key (eachById).
 *
 * Probe tables of their own, in a migrated database without a transaction around the test (the DDL).
 */
class SoftDeleteCascadeManyChildrenTest extends TestCase
{
    use PropertyRunsOutsideTestTransaction;

    public const PARENTS = 'sdcm_probe_parents';

    public const CHILDREN = 'sdcm_probe_children';

    private const MANY = 1005;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropTables();
        TableColumns::forget();
        Schema::create(self::PARENTS, function (Blueprint $t) {
            $t->string('record_id', 36)->primary();
            $t->boolean('deleted')->default(false);
            $t->string('deleted_by', 36)->nullable();
            $t->timestamps();
        });
        Schema::create(self::CHILDREN, function (Blueprint $t) {
            $t->string('record_id', 36)->primary();
            $t->string('parent_id', 36)->index();
            $t->boolean('deleted')->default(false);
            $t->string('deleted_by', 36)->nullable();
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        TableColumns::forget();
        parent::tearDown();
    }

    private function dropTables(): void
    {
        Schema::dropIfExists(self::CHILDREN);
        Schema::dropIfExists(self::PARENTS);
    }

    private static function live(): int
    {
        return DB::table(self::CHILDREN)->where('parent_id', 'p')->where('deleted', false)->count();
    }

    #[Test]
    public function test_a_cascade_deletes_and_records_every_child_past_a_thousand_and_the_restore_brings_them_all_back(): void
    {
        SdcmProbeParent::create(['record_id' => 'p']);
        $now = now();
        foreach (array_chunk(range(1, self::MANY), 200) as $chunk) {
            DB::table(self::CHILDREN)->insert(array_map(fn (int $i): array => [
                'record_id' => sprintf('c%05d', $i), 'parent_id' => 'p', 'deleted' => false,
                'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
        $this->assertSame(self::MANY, self::live());

        $this->assertTrue(SdcmProbeParent::findOrFail('p')->delete());

        $this->assertSame(0, self::live(), 'every child of the parent is deleted with it');
        $this->assertSame(self::MANY, DB::table('deletion_ledger')->where('member_table', self::CHILDREN)
            ->where('taken_by_table', self::PARENTS)->where('taken_by_id', 'p')->count(), 'and recorded as taken by it');

        $this->assertTrue(SdcmProbeParent::withoutGlobalScopes()->findOrFail('p')->restore());
        $this->assertSame(self::MANY, self::live(), 'its restore brings every one back');
    }
}

/** A probe parent whose deletion takes its children. */
class SdcmProbeParent extends BaseEntity
{
    /** @var list<string> */
    protected static array $cascadeOnDelete = ['children'];

    protected $table = SoftDeleteCascadeManyChildrenTest::PARENTS;

    /** @var list<string> */
    protected $fillable = ['record_id'];

    /** @return HasMany<SdcmProbeChild, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(SdcmProbeChild::class, 'parent_id', 'record_id');
    }
}

class SdcmProbeChild extends BaseEntity
{
    protected $table = SoftDeleteCascadeManyChildrenTest::CHILDREN;

    /** @var list<string> */
    protected $fillable = ['record_id', 'parent_id'];
}
