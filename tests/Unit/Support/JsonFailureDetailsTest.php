<?php

namespace NewSolari\Core\Tests\Unit\Support;

use NewSolari\Core\Support\Json;
use NewSolari\Core\Support\MalformedDataException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What a Json failure says (the message an Input origin sends back in `errors`, and the log line
 * of the others): the parser's own error for text that is not JSON, the JSON type found for a
 * scalar; json_decode()'s default nesting limit (depth 512); and an empty container keeps its
 * shape behind leading whitespace (" []" is no object, "\n{}" no list).
 */
class JsonFailureDetailsTest extends TestCase
{
    private static function failure(callable $decode): MalformedDataException
    {
        try {
            $decode();
        } catch (MalformedDataException $e) {
            return $e;
        }
        self::fail('decoded');
    }

    #[Test]
    public function test_text_that_is_not_json_names_the_parser_error(): void
    {
        $e = self::failure(fn () => Json::decodeArray('{"a":'));
        $this->assertSame('The value must be valid JSON, invalid JSON (Syntax error) given.', $e->getMessage());

        $e = self::failure(fn () => Json::decodeObject("\"\xC3\x28\""));
        $this->assertSame('The value must be valid JSON, invalid JSON (Malformed UTF-8 characters, possibly incorrectly encoded) given.', $e->getMessage());
    }

    #[Test]
    public function test_a_scalar_names_its_json_type(): void
    {
        $found = ['null' => 'JSON null', '5' => 'JSON int', '1.5' => 'JSON float', '"x"' => 'JSON string', 'true' => 'JSON bool'];
        foreach ($found as $json => $what) {
            $e = self::failure(fn () => Json::decodeArray($json));
            $this->assertSame("The value must be a JSON object or array, {$what} given.", $e->getMessage(), $json);
        }
    }

    /** json_decode()'s default depth, 512: arrays nested 511 deep decode, 512 deep do not. */
    #[Test]
    public function test_nesting_is_limited_as_json_decode_limits_it_by_default(): void
    {
        $value = Json::decodeArray(str_repeat('[', 511).str_repeat(']', 511));
        for ($depth = 1; $depth < 511; $depth++) {
            $this->assertCount(1, $value);
            $value = $value[0];
        }
        $this->assertSame([], $value);

        $e = self::failure(fn () => Json::decodeArray(str_repeat('[', 512).str_repeat(']', 512)));
        $this->assertSame('The value must be valid JSON, invalid JSON (Maximum stack depth exceeded) given.', $e->getMessage());
    }

    #[Test]
    public function test_whitespace_before_an_empty_container_does_not_hide_its_shape(): void
    {
        foreach ([' []', "\n[]", "\t\r\n []"] as $json) {
            $this->assertSame('a JSON object', self::failure(fn () => Json::decodeObject($json))->expected, json_encode($json));
            $this->assertSame([], Json::decodeList($json));
        }
        foreach ([' {}', "\n{}", "\r\n\t {}"] as $json) {
            $this->assertSame('a JSON array', self::failure(fn () => Json::decodeList($json))->expected, json_encode($json));
            $this->assertSame([], Json::decodeObject($json));
        }
    }
}
