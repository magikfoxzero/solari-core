<?php

namespace NewSolari\Core\Support;

use JsonException;

/**
 * json_decode() with its two failure modes made explicit: text that is not JSON, and JSON of the
 * wrong shape, both a MalformedDataException with the status the data's origin calls for (422 for
 * a client's body, 502 for an upstream response, 500 for our own stored data). json_decode()
 * itself returns `mixed` and null for both invalid JSON and `null`; reading its result unchecked
 * ends in a TypeError or an "Undefined array key" warning, a 500 whoever is at fault.
 *
 * Read the decoded array with ArrayShape (typed reads that fail the same way).
 */
final class Json
{
    /**
     * A JSON object whose keys are all non-numeric: the shape of a record (`{"id": "a", "n": 1}`).
     * PHP turns a numeric key ("2024") into an int, so an object keyed by numbers is not a record:
     * decode such a map with decodeArray().
     *
     * @return array<string, mixed>
     *
     * @throws MalformedDataException
     */
    public static function decodeObject(string $json, DataOrigin $origin = DataOrigin::Internal): array
    {
        $value = self::decodeArray($json, $origin);
        if (($value !== [] && array_is_list($value)) || ($value === [] && self::startsWith($json, '['))) {
            throw new MalformedDataException($origin, '', 'a JSON object', 'a JSON array');
        }
        $record = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new MalformedDataException($origin, (string) $key, 'a non-numeric object key', 'a numeric key');
            }
            $record[$key] = $item;
        }

        return $record;
    }

    /**
     * A JSON array (`[1, "a", {...}]`).
     *
     * @return list<mixed>
     *
     * @throws MalformedDataException
     */
    public static function decodeList(string $json, DataOrigin $origin = DataOrigin::Internal): array
    {
        $value = self::decodeArray($json, $origin);
        if (! array_is_list($value) || ($value === [] && self::startsWith($json, '{'))) {
            throw new MalformedDataException($origin, '', 'a JSON array', 'a JSON object');
        }

        return $value;
    }

    /**
     * A JSON object or array, keys as PHP gives them (numeric object keys become ints).
     *
     * @return array<array-key, mixed>
     *
     * @throws MalformedDataException
     */
    public static function decodeArray(string $json, DataOrigin $origin = DataOrigin::Internal): array
    {
        try {
            $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new MalformedDataException($origin, '', 'valid JSON', 'invalid JSON ('.$e->getMessage().')', $e);
        }
        if (! is_array($value)) {
            throw new MalformedDataException($origin, '', 'a JSON object or array', 'JSON '.get_debug_type($value));
        }

        return $value;
    }

    private static function startsWith(string $json, string $char): bool
    {
        return str_starts_with(ltrim($json, " \t\n\r"), $char);
    }
}
