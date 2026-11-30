<?php

namespace NewSolari\Core\Tests\Unit\Support;

use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\Json;
use NewSolari\Core\Support\MalformedDataException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Json: json_decode() with invalid JSON and the wrong shape as MalformedDataException (the
 * status of the data's origin), never a TypeError or a null mistaken for data.
 */
class JsonTest extends TestCase
{
    #[Test]
    public function an_object_decodes_to_a_record(): void
    {
        $this->assertSame(['id' => 'a', 'n' => 1, 'tags' => ['x']], Json::decodeObject('{"id":"a","n":1,"tags":["x"]}'));
        $this->assertSame([], Json::decodeObject(' {} '));
    }

    #[Test]
    public function a_list_decodes_to_a_list(): void
    {
        $this->assertSame([1, 'a', ['k' => true]], Json::decodeList('[1,"a",{"k":true}]'));
        $this->assertSame([], Json::decodeList("\n[]"));
    }

    #[Test]
    public function decode_array_takes_either_and_keeps_numeric_keys(): void
    {
        $this->assertSame([2024 => 5, 'x' => 1], Json::decodeArray('{"2024":5,"x":1}'));
        $this->assertSame([1, 2], Json::decodeArray('[1,2]'));
    }

    /** @return array<string, array{string, string, string}> */
    public static function wrongShapes(): array
    {
        return [
            'not JSON' => ['decodeObject', '{"a":', 'valid JSON'],
            'empty string' => ['decodeObject', '', 'valid JSON'],
            'invalid UTF-8' => ['decodeObject', "\"\xC3\x28\"", 'valid JSON'],
            'null' => ['decodeObject', 'null', 'a JSON object or array'],
            'a number' => ['decodeObject', '5', 'a JSON object or array'],
            'a string' => ['decodeList', '"x"', 'a JSON object or array'],
            'a list for an object' => ['decodeObject', '[1]', 'a JSON object'],
            'an empty list for an object' => ['decodeObject', '[]', 'a JSON object'],
            'an object for a list' => ['decodeList', '{"a":1}', 'a JSON array'],
            'an empty object for a list' => ['decodeList', '{}', 'a JSON array'],
            'a numeric key in a record' => ['decodeObject', '{"7":1}', 'a non-numeric object key'],
            'too deep' => ['decodeArray', str_repeat('[', 600).str_repeat(']', 600), 'valid JSON'],
        ];
    }

    #[Test]
    #[DataProvider('wrongShapes')]
    public function a_wrong_shape_is_a_malformed_data_exception(string $method, string $json, string $expected): void
    {
        foreach (DataOrigin::cases() as $origin) {
            try {
                Json::$method($json, $origin);
                $this->fail("$method accepted ".json_encode($json));
            } catch (MalformedDataException $e) {
                $this->assertSame($origin, $e->origin);
                $this->assertSame($expected, $e->expected);
                $this->assertSame($origin->status(), $e->status());
            }
        }
    }

    #[Test]
    public function the_origin_defaults_to_internal(): void
    {
        try {
            Json::decodeObject('nope');
            $this->fail('accepted');
        } catch (MalformedDataException $e) {
            $this->assertSame(DataOrigin::Internal, $e->origin);
            $this->assertInstanceOf(\JsonException::class, $e->getPrevious());
        }
    }
}
