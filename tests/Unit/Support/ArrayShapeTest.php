<?php

namespace NewSolari\Core\Tests\Unit\Support;

use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\MalformedDataException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ArrayShape: exact typed reads (no coercion), dot paths like Arr::get(), nullable variants, and
 * a MalformedDataException that names the full path and carries the data's origin.
 */
class ArrayShapeTest extends TestCase
{
    private const DATA = [
        'id' => 'a1',
        'n' => 5,
        'ratio' => 0.5,
        'on' => true,
        'none' => null,
        'numeric' => '5',
        'user' => ['name' => 'Ada', 'age' => 36, 'roles' => ['admin', 'qa']],
        'items' => [['id' => 'i1'], ['id' => 'i2']],
        'mixed_list' => ['a', 1],
        'map' => [3 => 'x'],
        'dotted.key' => 'literal',
    ];

    #[Test]
    public function reads_return_the_value_of_the_right_type(): void
    {
        $d = self::DATA;
        $this->assertSame('a1', ArrayShape::string($d, 'id'));
        $this->assertSame(5, ArrayShape::int($d, 'n'));
        $this->assertSame(5.0, ArrayShape::number($d, 'n'));
        $this->assertSame(0.5, ArrayShape::number($d, 'ratio'));
        $this->assertTrue(ArrayShape::bool($d, 'on'));
        $this->assertSame(['name' => 'Ada', 'age' => 36, 'roles' => ['admin', 'qa']], ArrayShape::object($d, 'user'));
        $this->assertSame([3 => 'x'], ArrayShape::array($d, 'map'));
        $this->assertSame(['a', 1], ArrayShape::list($d, 'mixed_list'));
        $this->assertSame(['admin', 'qa'], ArrayShape::stringList($d, 'user.roles'));
        $this->assertSame([['id' => 'i1'], ['id' => 'i2']], ArrayShape::objectList($d, 'items'));
    }

    #[Test]
    public function dot_paths_reach_nested_values_and_a_literal_key_wins(): void
    {
        $d = self::DATA;
        $this->assertSame('Ada', ArrayShape::string($d, 'user.name'));
        $this->assertSame(36, ArrayShape::int($d, 'user.age'));
        $this->assertSame('i2', ArrayShape::string($d, 'items.1.id'));
        $this->assertSame('literal', ArrayShape::string($d, 'dotted.key'));
        $this->assertSame('x', ArrayShape::string([3 => 'x'], 3));
    }

    #[Test]
    public function nullable_reads_give_null_for_missing_and_null(): void
    {
        $d = self::DATA;
        $this->assertNull(ArrayShape::stringOrNull($d, 'none'));
        $this->assertNull(ArrayShape::stringOrNull($d, 'absent'));
        $this->assertNull(ArrayShape::intOrNull($d, 'user.absent'));
        $this->assertNull(ArrayShape::numberOrNull($d, 'none'));
        $this->assertNull(ArrayShape::boolOrNull($d, 'none'));
        $this->assertNull(ArrayShape::objectOrNull($d, 'none'));
        $this->assertSame('a1', ArrayShape::stringOrNull($d, 'id'));
        $this->assertSame(5, ArrayShape::intOrNull($d, 'n'));
    }

    #[Test]
    public function there_is_no_coercion(): void
    {
        $d = self::DATA;
        $this->assertThrowsMalformed(fn () => ArrayShape::int($d, 'numeric'), 'numeric', 'an integer', 'string');
        $this->assertThrowsMalformed(fn () => ArrayShape::string($d, 'n'), 'n', 'a string', 'int');
        $this->assertThrowsMalformed(fn () => ArrayShape::bool(['b' => 1], 'b'), 'b', 'a boolean', 'int');
        $this->assertThrowsMalformed(fn () => ArrayShape::int($d, 'ratio'), 'ratio', 'an integer', 'float');
        $this->assertThrowsMalformed(fn () => ArrayShape::number($d, 'numeric'), 'numeric', 'a number', 'string');
    }

    /** numeric(): a database row's number, which MySQL gives as text ("12.50") and SQLite not. */
    #[Test]
    public function numeric_reads_take_a_number_or_its_text(): void
    {
        $row = ['price' => '12.50', 'qty' => 3, 'rate' => 0.25, 'sci' => '1e3', 'none' => null, 'word' => 'twelve', 'blank' => '', 'flag' => true];
        $this->assertSame(12.5, ArrayShape::numeric($row, 'price'));
        $this->assertSame(3.0, ArrayShape::numeric($row, 'qty'));
        $this->assertSame(0.25, ArrayShape::numeric($row, 'rate'));
        $this->assertSame(1000.0, ArrayShape::numeric($row, 'sci'));
        $this->assertSame(12.5, ArrayShape::numericOrNull($row, 'price'));
        $this->assertNull(ArrayShape::numericOrNull($row, 'none'));
        $this->assertNull(ArrayShape::numericOrNull($row, 'absent'));

        $this->assertThrowsMalformed(fn () => ArrayShape::numeric($row, 'word'), 'word', 'a number or numeric text', 'string');
        $this->assertThrowsMalformed(fn () => ArrayShape::numeric($row, 'blank'), 'blank', 'a number or numeric text', 'string');
        $this->assertThrowsMalformed(fn () => ArrayShape::numeric($row, 'flag'), 'flag', 'a number or numeric text', 'bool');
        $this->assertThrowsMalformed(fn () => ArrayShape::numeric($row, 'none'), 'none', 'a number or numeric text', 'null');
        $this->assertThrowsMalformed(fn () => ArrayShape::numericOrNull($row, 'word'), 'word', 'a number, numeric text or null', 'string');

        // number() stays exact
        $this->assertThrowsMalformed(fn () => ArrayShape::number($row, 'price'), 'price', 'a number', 'string');
    }

    #[Test]
    public function a_missing_or_null_value_fails_a_required_read(): void
    {
        $d = self::DATA;
        $this->assertThrowsMalformed(fn () => ArrayShape::string($d, 'absent'), 'absent', 'a string', 'nothing');
        $this->assertThrowsMalformed(fn () => ArrayShape::string($d, 'none'), 'none', 'a string', 'null');
        $this->assertThrowsMalformed(fn () => ArrayShape::string($d, 'user.name.first'), 'user.name.first', 'a string', 'nothing');
        $this->assertThrowsMalformed(fn () => ArrayShape::int($d, 'items.5.id'), 'items.5.id', 'an integer', 'nothing');
    }

    #[Test]
    public function containers_are_checked_with_the_element_path(): void
    {
        $d = self::DATA;
        $this->assertThrowsMalformed(fn () => ArrayShape::object($d, 'mixed_list'), 'mixed_list', 'an object', 'array');
        $this->assertThrowsMalformed(fn () => ArrayShape::object($d, 'map'), 'map', 'an object', 'array');
        $this->assertThrowsMalformed(fn () => ArrayShape::list($d, 'map'), 'map', 'a list', 'array');
        $this->assertThrowsMalformed(fn () => ArrayShape::list($d, 'id'), 'id', 'a list', 'string');
        $this->assertThrowsMalformed(fn () => ArrayShape::stringList($d, 'mixed_list'), 'mixed_list.1', 'a string', 'int');
        $this->assertThrowsMalformed(fn () => ArrayShape::objectList(['items' => [['id' => 1], 'x']], 'items'), 'items.1', 'an object', 'string');
        $this->assertThrowsMalformed(fn () => ArrayShape::objectOrNull($d, 'id'), 'id', 'an object or null', 'string');
        $this->assertSame([], ArrayShape::object(['o' => []], 'o'), 'an empty array is an empty record');
    }

    #[Test]
    public function an_array_in_hand_is_a_record_only_with_string_keys(): void
    {
        $this->assertSame(['q' => 'x', 'page' => '2'], ArrayShape::asObject(['q' => 'x', 'page' => '2'], DataOrigin::Input));
        $this->assertSame([], ArrayShape::asObject([]));
        try {
            ArrayShape::asObject(['x', 'y'], DataOrigin::Input, 'filters');
            $this->fail('a list accepted as a record');
        } catch (MalformedDataException $e) {
            $this->assertSame([DataOrigin::Input, 'filters', 422], [$e->origin, $e->path, $e->status()]);
        }
    }

    #[Test]
    public function the_exception_carries_the_origin(): void
    {
        foreach (DataOrigin::cases() as $origin) {
            try {
                ArrayShape::string(['a' => 1], 'a', $origin);
                $this->fail('accepted an int');
            } catch (MalformedDataException $e) {
                $this->assertSame($origin, $e->origin);
                $this->assertSame($origin->status(), $e->status());
                $this->assertSame('a must be a string, int given.', $e->getMessage());
            }
        }
    }

    private function assertThrowsMalformed(callable $read, string $path, string $expected, string $actual): void
    {
        try {
            $read();
            $this->fail("read of $path succeeded");
        } catch (MalformedDataException $e) {
            $this->assertSame($path, $e->path);
            $this->assertSame($expected, $e->expected);
            $this->assertSame("$path must be $expected, $actual given.", $e->getMessage());
        }
    }
}
