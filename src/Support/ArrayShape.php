<?php

namespace NewSolari\Core\Support;

/**
 * Typed reads from an array of unknown shape — decoded JSON (Json), a JSON column, an upstream
 * response, a config subtree — that fail as a MalformedDataException with the status the data's
 * origin calls for (DataOrigin: 422 input, 502 upstream, 500 internal), never as a TypeError.
 *
 * Laravel's Arr::string()/integer()/boolean()/float()/array() check the type too, but throw
 * InvalidArgumentException (a 500 whatever the origin), have no nullable variants (a present null
 * fails), and Arr::float() refuses an int (JSON `5` decodes to int). Use them for our own data
 * when a 500 is right and the value is never null; use these for the rest.
 *
 * Keys work as in Arr::get(): the key as given if the array has it, else dot notation into nested
 * arrays (`items.0.id`); the exception names the full path. The checks are exact, no coercion:
 * "5" is not an int and 1 is not a bool - except numeric() / numericOrNull(), which take a
 * number's text too, for database rows (a DECIMAL column is text on MySQL). Form or query input
 * is strings: validate it and read it with $request->integer() / ->boolean() / ->string() instead.
 *
 * Usage:
 *   $body = Json::decodeObject($response->body(), DataOrigin::Upstream);
 *   $id = ArrayShape::string($body, 'data.id', DataOrigin::Upstream);
 *   $count = ArrayShape::intOrNull($body, 'meta.count', DataOrigin::Upstream) ?? 0;
 */
final class ArrayShape
{
    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws MalformedDataException
     */
    public static function string(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): string
    {
        [$found, $value] = self::lookup($data, $key);
        if (is_string($value)) {
            return $value;
        }
        throw self::wrong($origin, $key, 'a string', $found, $value);
    }

    /**
     * Null when the key is missing or null.
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws MalformedDataException
     */
    public static function stringOrNull(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): ?string
    {
        [$found, $value] = self::lookup($data, $key);
        if ($value === null || is_string($value)) {
            return $value;
        }
        throw self::wrong($origin, $key, 'a string or null', $found, $value);
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws MalformedDataException
     */
    public static function int(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): int
    {
        [$found, $value] = self::lookup($data, $key);
        if (is_int($value)) {
            return $value;
        }
        throw self::wrong($origin, $key, 'an integer', $found, $value);
    }

    /**
     * Null when the key is missing or null.
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws MalformedDataException
     */
    public static function intOrNull(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): ?int
    {
        [$found, $value] = self::lookup($data, $key);
        if ($value === null || is_int($value)) {
            return $value;
        }
        throw self::wrong($origin, $key, 'an integer or null', $found, $value);
    }

    /**
     * An int or a float, as a float (JSON has one number type: `5` decodes to int, `5.5` to float).
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws MalformedDataException
     */
    public static function number(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): float
    {
        [$found, $value] = self::lookup($data, $key);
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        throw self::wrong($origin, $key, 'a number', $found, $value);
    }

    /**
     * Null when the key is missing or null.
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws MalformedDataException
     */
    public static function numberOrNull(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): ?float
    {
        [$found, $value] = self::lookup($data, $key);
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        throw self::wrong($origin, $key, 'a number or null', $found, $value);
    }

    /**
     * A number that may arrive as its text, as a float: an int, a float or a numeric string
     * (is_numeric: "12.50", " 7", "1e3"). For a database row's numeric columns - a raw
     * DB::table() row or a DECIMAL attribute is text on MySQL ("12.50") and a number on SQLite -
     * and for other data whose source writes numbers as strings. Not for JSON or request input,
     * where a string is not a number: use number() (exact) there, or validate the input.
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws MalformedDataException
     */
    public static function numeric(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): float
    {
        [$found, $value] = self::lookup($data, $key);
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (float) $value;
        }
        throw self::wrong($origin, $key, 'a number or numeric text', $found, $value);
    }

    /**
     * numeric(), null when the key is missing or null (a NULL column).
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws MalformedDataException
     */
    public static function numericOrNull(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): ?float
    {
        [$found, $value] = self::lookup($data, $key);
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (float) $value;
        }
        throw self::wrong($origin, $key, 'a number, numeric text or null', $found, $value);
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws MalformedDataException
     */
    public static function bool(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): bool
    {
        [$found, $value] = self::lookup($data, $key);
        if (is_bool($value)) {
            return $value;
        }
        throw self::wrong($origin, $key, 'a boolean', $found, $value);
    }

    /**
     * Null when the key is missing or null.
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws MalformedDataException
     */
    public static function boolOrNull(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): ?bool
    {
        [$found, $value] = self::lookup($data, $key);
        if ($value === null || is_bool($value)) {
            return $value;
        }
        throw self::wrong($origin, $key, 'a boolean or null', $found, $value);
    }

    /**
     * Any array, keys as they are (a list or a map).
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     *
     * @throws MalformedDataException
     */
    public static function array(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): array
    {
        [$found, $value] = self::lookup($data, $key);
        if (is_array($value)) {
            return $value;
        }
        throw self::wrong($origin, $key, 'an array', $found, $value);
    }

    /**
     * A record: an array whose keys are all strings (a decoded JSON object; `[]` counts).
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws MalformedDataException
     */
    public static function object(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): array
    {
        [$found, $value] = self::lookup($data, $key);
        $record = is_array($value) ? self::record($value) : null;
        if ($record !== null) {
            return $record;
        }
        throw self::wrong($origin, $key, 'an object', $found, $value);
    }

    /**
     * Null when the key is missing or null.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>|null
     *
     * @throws MalformedDataException
     */
    public static function objectOrNull(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): ?array
    {
        [$found, $value] = self::lookup($data, $key);
        if ($value === null) {
            return null;
        }
        $record = is_array($value) ? self::record($value) : null;
        if ($record !== null) {
            return $record;
        }
        throw self::wrong($origin, $key, 'an object or null', $found, $value);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<mixed>
     *
     * @throws MalformedDataException
     */
    public static function list(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): array
    {
        [$found, $value] = self::lookup($data, $key);
        if (is_array($value) && array_is_list($value)) {
            return $value;
        }
        throw self::wrong($origin, $key, 'a list', $found, $value);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     *
     * @throws MalformedDataException
     */
    public static function stringList(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): array
    {
        $strings = [];
        foreach (self::list($data, $key, $origin) as $i => $item) {
            if (! is_string($item)) {
                throw self::wrong($origin, $key.'.'.$i, 'a string', true, $item);
            }
            $strings[] = $item;
        }

        return $strings;
    }

    /**
     * A list of records.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<array<string, mixed>>
     *
     * @throws MalformedDataException
     */
    public static function objectList(array $data, string|int $key, DataOrigin $origin = DataOrigin::Internal): array
    {
        $records = [];
        foreach (self::list($data, $key, $origin) as $i => $item) {
            $record = is_array($item) ? self::record($item) : null;
            if ($record === null) {
                throw self::wrong($origin, $key.'.'.$i, 'an object', true, $item);
            }
            $records[] = $record;
        }

        return $records;
    }

    /**
     * An array already in hand as a record (every key a string), e.g. `$request->except([...])`
     * (typed `array`: a JSON list body gives int keys) before it goes where array<string, mixed>
     * is needed. $path names it in the exception.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<string, mixed>
     *
     * @throws MalformedDataException
     */
    public static function asObject(array $value, DataOrigin $origin = DataOrigin::Internal, string $path = ''): array
    {
        $record = self::record($value);
        if ($record !== null) {
            return $record;
        }
        throw new MalformedDataException($origin, $path, 'an object', 'a list or numeric keys');
    }

    /**
     * [whether the key exists, its value]: the key itself, else its dot-notation path.
     *
     * @param  array<array-key, mixed>  $data
     * @return array{bool, mixed}
     */
    private static function lookup(array $data, string|int $key): array
    {
        if (array_key_exists($key, $data)) {
            return [true, $data[$key]];
        }
        if (is_int($key) || ! str_contains($key, '.')) {
            return [false, null];
        }
        $current = $data;
        foreach (explode('.', $key) as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return [false, null];
            }
            $current = $current[$segment];
        }

        return [true, $current];
    }

    /**
     * The array as a record, or null when a key is not a string.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<string, mixed>|null
     */
    private static function record(array $value): ?array
    {
        $record = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                return null;
            }
            $record[$key] = $item;
        }

        return $record;
    }

    private static function wrong(DataOrigin $origin, string|int $key, string $expected, bool $found, mixed $value): MalformedDataException
    {
        return new MalformedDataException($origin, (string) $key, $expected, $found ? get_debug_type($value) : 'nothing');
    }
}
