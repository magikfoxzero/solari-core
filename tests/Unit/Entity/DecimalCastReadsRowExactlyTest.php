<?php

namespace NewSolari\Core\Tests\Unit\Entity;

require_once __DIR__.'/../../Property/Support/PropertyRunsOutsideTestTransaction.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\TableColumns;
use NewSolari\Core\Tests\Property\Support\PropertyRunsOutsideTestTransaction;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A decimal cast reads a stored value exactly (coverage/core.md CORE-65; wave 6's CORE-6 follow-up,
 * CORE-7 2026-12-07). SQLite stores a DECIMAL column as a REAL and PDO hands it back as a float;
 * Eloquent's decimal cast printed that float with PHP's 14 significant digits, so on SQLite
 * 9999999999999.99 (the largest decimal(15,2)) read as 10000000000000.00, 4661236844194.17 as
 * 4661236844194.20, and a change between two amounts that print alike in 14 digits was not saved
 * (not dirty). BaseEntity::newFromBuilder() keeps such a float as its shortest decimal. MySQL
 * returns DECIMAL as text: the same tests pass there before and after (run both:
 * `docker/bin/solari test-backend core --db=mysql`).
 *
 * A probe table of its own, in a migrated database without a transaction around the test (the DDL).
 */
class DecimalCastReadsRowExactlyTest extends TestCase
{
    use PropertyRunsOutsideTestTransaction;

    public const TABLE = 'core_decimal_cast_probe';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists(self::TABLE);
        TableColumns::forget();
        Schema::create(self::TABLE, function (Blueprint $t) {
            $t->string('record_id', 36)->primary();
            $t->decimal('amount', 15, 2)->nullable();
            $t->decimal('rate', 10, 8)->nullable();
            $t->boolean('deleted')->default(false);
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists(self::TABLE);
        TableColumns::forget();
        parent::tearDown();
    }

    /** @var array<string, array{string, string}> column, value as written (at the column's scale) */
    private const VALUES = [
        'decimal(15,2) largest' => ['amount', '9999999999999.99'],
        'its negative' => ['amount', '-9999999999999.99'],
        '13 digits and cents' => ['amount', '4661236844194.17'],
        '12 digits and cents' => ['amount', '123456789012.35'],
        'a whole amount' => ['amount', '100.00'],
        'a cent' => ['amount', '0.01'],
        'decimal(10,8)' => ['rate', '12.34567891'],
        'decimal(10,8) smallest step' => ['rate', '0.00000001'],
    ];

    /** One test over every value: each test of this class migrates a fresh database (the DDL). */
    #[Test]
    public function test_a_stored_decimal_reads_back_as_written(): void
    {
        foreach (self::VALUES as $case => [$column, $value]) {
            DecimalCastProbe::create(['record_id' => 'row-1', $column => $value]);

            $row = DecimalCastProbe::findOrFail('row-1');
            $this->assertSame($value, $row->getAttribute($column), "{$case}: the attribute");
            $this->assertSame($value, $row->toArray()[$column], "{$case}: the JSON");
            $this->assertSame([$value], DecimalCastProbe::query()->pluck($column)->all(), "{$case}: pluck()");
            $this->assertSame($value, $row->fresh()?->getAttribute($column), "{$case}: fresh()");

            DB::table(self::TABLE)->delete();
        }
    }

    #[Test]
    public function test_a_change_that_prints_alike_in_14_digits_is_saved(): void
    {
        DecimalCastProbe::create(['record_id' => 'row-1', 'amount' => '4661236844194.17']);

        $row = DecimalCastProbe::findOrFail('row-1');
        $this->assertFalse($row->isDirty('amount'), 'read as stored: not dirty');
        $row->amount = '4661236844194.20';
        $this->assertTrue($row->isDirty('amount'), 'a change of three cents is a change');
        $row->save();

        $this->assertSame('4661236844194.20', DecimalCastProbe::findOrFail('row-1')->amount);
    }
}

/**
 * @property string|null $amount
 * @property string|null $rate
 */
class DecimalCastProbe extends BaseEntity
{
    protected $table = DecimalCastReadsRowExactlyTest::TABLE;

    /** @var list<string> */
    protected $fillable = ['record_id', 'amount', 'rate'];

    /** @var array<string, string> */
    protected $casts = ['amount' => 'decimal:2', 'rate' => 'decimal:8'];
}
