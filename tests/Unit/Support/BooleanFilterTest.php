<?php

namespace NewSolari\Core\Tests\Unit\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use NewSolari\Core\Support\BooleanFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * BooleanFilter, the one reading of a boolean list filter (coverage/core.md CORE-66; FILT-6's rule,
 * made one helper by CORE-7, 2026-12-07): 1 / true / on / yes and 0 / false / off / no in any letter
 * case are the boolean, any other scalar matches nothing (`1 = 0` on the query), null and a
 * non-scalar are no filter. The modules' own filters that use it are tested through HTTP by their
 * FILT-6 feature tests (login-banners, news, private-messages, prompts, broadcast-messages, bottles).
 */
class BooleanFilterTest extends TestCase
{
    /** @return array<string, array{mixed, ?bool, bool}> value, the boolean it names, whether it matches nothing */
    public static function values(): array
    {
        return [
            'true' => ['true', true, false],
            'TRUE' => ['TRUE', true, false],
            'on' => ['on', true, false],
            'Yes' => ['Yes', true, false],
            '"1"' => ['1', true, false],
            'int 1' => [1, true, false],
            'bool true' => [true, true, false],
            'false' => ['false', false, false],
            'OFF' => ['OFF', false, false],
            'no' => ['no', false, false],
            '"0"' => ['0', false, false],
            'int 0' => [0, false, false],
            'bool false' => [false, false, false],
            // filter_var() reads '' as false; a request never sends it (ConvertEmptyStringsToNull: null)
            'empty text' => ['', false, false],
            'maybe' => ['maybe', null, true],
            '"2"' => ['2', null, true],
            'int 2' => [2, null, true],
            'yess' => ['yess', null, true],
            'float 0.5' => [0.5, null, true],
            'null' => [null, null, false],
            'a list' => [['1'], null, false],
            'a map' => [['a' => 'true'], null, false],
        ];
    }

    #[Test]
    #[DataProvider('values')]
    public function test_a_value_is_read_by_the_one_rule(mixed $value, ?bool $names, bool $matchesNothing): void
    {
        $this->assertSame($names, BooleanFilter::parse($value));
        $this->assertSame($matchesNothing, BooleanFilter::matchesNothing($value));

        $query = self::query();
        $this->assertSame($names, BooleanFilter::wanted($query, $value), 'wanted() names the boolean to filter by');
        $this->assertSame(
            $matchesNothing ? [['type' => 'raw', 'sql' => '1 = 0', 'boolean' => 'and']] : [],
            $query->getQuery()->wheres,
            $matchesNothing ? 'a value that names no boolean makes the query match nothing' : 'anything else adds no condition'
        );
    }

    /** @return Builder<Model> */
    private static function query(): Builder
    {
        $model = new class extends Model
        {
            protected $table = 'boolean_filter_probe';
        };

        return $model->newQuery();
    }
}
