<?php

namespace NewSolari\Core\Tests\Unit\Support;

use NewSolari\Core\Support\ArrayShape;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The nullable number reads take what their required forms take (an int or a float, and for
 * numericOrNull() a number's text too), as a float; array() returns the whole array.
 */
class ArrayShapeNullableNumbersTest extends TestCase
{
    private const ROW = ['n' => 5, 'big' => -12, 'r' => 0.5, 'price' => '12.50', 'none' => null];

    #[Test]
    public function test_number_or_null_takes_an_int_or_a_float(): void
    {
        $this->assertSame(5.0, ArrayShape::numberOrNull(self::ROW, 'n'));
        $this->assertSame(-12.0, ArrayShape::numberOrNull(self::ROW, 'big'));
        $this->assertSame(0.5, ArrayShape::numberOrNull(self::ROW, 'r'));
        $this->assertNull(ArrayShape::numberOrNull(self::ROW, 'none'));
    }

    #[Test]
    public function test_numeric_or_null_takes_an_int_a_float_or_a_numbers_text(): void
    {
        $this->assertSame(5.0, ArrayShape::numericOrNull(self::ROW, 'n'));
        $this->assertSame(-12.0, ArrayShape::numericOrNull(self::ROW, 'big'));
        $this->assertSame(0.5, ArrayShape::numericOrNull(self::ROW, 'r'));
        $this->assertSame(12.5, ArrayShape::numericOrNull(self::ROW, 'price'));
        $this->assertNull(ArrayShape::numericOrNull(self::ROW, 'none'));
    }

    #[Test]
    public function test_array_returns_every_item(): void
    {
        $data = ['map' => ['a' => 1, 'b' => [2], 3 => 'c'], 'list' => [1, 2, 3]];
        $this->assertSame(['a' => 1, 'b' => [2], 3 => 'c'], ArrayShape::array($data, 'map'));
        $this->assertSame([1, 2, 3], ArrayShape::array($data, 'list'));
    }
}
