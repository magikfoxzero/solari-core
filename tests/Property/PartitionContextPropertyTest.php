<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Eris\Generator;
use Eris\Generators;
use Illuminate\Http\Request;
use NewSolari\Core\Http\PartitionConflictException;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * PartitionContext over generated header sets: X-Partition-ID and X-Partition in any case (and
 * with '_' for '-', which Symfony and CGI treat as the same name), repeated, with empty,
 * whitespace, differently-cased and comma-joined values, mixed with look-alike headers.
 *
 * Model: V = the distinct non-empty values (exact strings) of the two partition headers.
 *  - fromHeaders() throws PartitionConflictException when V has more than one value, returns
 *    the one value when it has one, null when none — never a value outside V;
 *  - current() returns the validated attribute when it is a non-empty string, else what
 *    fromHeaders() would (null instead of throwing);
 *  - look-alike headers change nothing.
 */
class PartitionContextPropertyTest extends PropertyTestCase
{
    private const PARTITION_NAMES = ['X-Partition-ID', 'x-partition-id', 'X-PARTITION-ID', 'X-Partition-Id',
        'X_Partition_ID', 'X-Partition', 'x-partition', 'X-PARTITION', 'X_PARTITION'];

    private const LOOKALIKES = ['X-Partition-IDs', 'X-Partitions', 'Partition-ID', 'X-Partition-ID-',
        'X-Partition-ID ', 'X-Partition2', 'X-Partition-Name', 'X-Forwarded-Partition', 'Partition'];

    private const VALUES = ['', ' ', '  ', "\t", 'p1', 'p1 ', ' p1', 'P1', 'p2', 'p1,p2', 'p1, p1', '0', 'null',
        '00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000002', 'é', '日本'];

    #[Test]
    public function from_headers_returns_the_one_value_named_or_refuses(): void
    {
        $this->property(500)->forAll(self::headerSet())->then(function (array $headers): void {
            $values = self::model($headers);
            try {
                $got = PartitionContext::fromHeaders(self::request($headers));
            } catch (PartitionConflictException $e) {
                $this->assertGreaterThan(1, count($values), 'conflict for one value: '.self::show($headers));
                $named = $e->partitionIds;
                sort($named);
                $this->assertSame($values, $named, 'the exception names other values for '.self::show($headers));

                return;
            }
            $this->assertLessThanOrEqual(1, count($values), 'no conflict for '.self::show($values).' from '.self::show($headers));
            $this->assertSame($values[0] ?? null, $got, 'headers '.self::show($headers));
        });
    }

    #[Test]
    public function current_prefers_the_validated_attribute_and_never_invents_a_value(): void
    {
        $attribute = Generators::elements([null, '', 'p1', 'p9', 'P1', 5, ['p1'], true]);
        $this->property(500)->forAll(self::headerSet(), $attribute)->then(function (array $headers, mixed $attr): void {
            $request = self::request($headers);
            if ($attr !== null) {
                $request->attributes->set(PartitionContext::ATTRIBUTE, $attr);
            }
            $values = self::model($headers);
            $expected = is_string($attr) && $attr !== '' ? $attr : (count($values) === 1 ? $values[0] : null);
            $this->assertSame($expected, PartitionContext::current($request), 'attribute '.self::show($attr).', headers '.self::show($headers));
        });
    }

    #[Test]
    public function look_alike_headers_change_nothing(): void
    {
        $lookalikes = Generators::seq(Generators::tuple(Generators::elements(self::LOOKALIKES), Generators::elements(self::VALUES)));
        $this->property(300)->forAll(self::headerSet(), $lookalikes)->then(function (array $headers, array $noise): void {
            $this->assertSame(self::outcome($headers), self::outcome([...$headers, ...$noise]), 'noise '.self::show($noise).' on '.self::show($headers));
            $this->assertSame(PartitionContext::headerValues(self::request($headers)), PartitionContext::headerValues(self::request([...$noise, ...$headers])));
        });
    }

    private static function headerSet(): Generator
    {
        return Generators::seq(Generators::tuple(
            Generators::elements(self::PARTITION_NAMES),
            Generators::frequency([4, Generators::elements(['p1', 'p2', '', 'p1'])], [3, Generators::elements(self::VALUES)]),
        ));
    }

    /** @param list<array{0: string, 1: string}> $headers */
    private static function request(array $headers): Request
    {
        $request = Request::create('/api/probe', 'GET');
        foreach ($headers as [$name, $value]) {
            $request->headers->set($name, $value, false); // append: a repeated header
        }

        return $request;
    }

    /** @return list<string> the distinct non-empty partition values, from the headers as sent */
    private static function model(array $headers): array
    {
        $values = [];
        foreach ($headers as [$name, $value]) {
            $canonical = strtolower(str_replace('_', '-', $name));
            if (($canonical === 'x-partition-id' || $canonical === 'x-partition') && $value !== '' && ! in_array($value, $values, true)) {
                $values[] = $value;
            }
        }
        sort($values);

        return $values;
    }

    private static function outcome(array $headers): string
    {
        try {
            return 'value '.var_export(PartitionContext::fromHeaders(self::request($headers)), true);
        } catch (PartitionConflictException) {
            return 'conflict';
        }
    }
}
