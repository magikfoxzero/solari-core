<?php

namespace NewSolari\Core\Tests\Unit\Http;

use Illuminate\Http\Request;
use NewSolari\Core\Http\PartitionConflictException;
use NewSolari\Core\Http\PartitionContext;
use Tests\TestCase;

class PartitionContextTest extends TestCase
{
    private function request(array $headers): Request
    {
        $request = Request::create('/api/x');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }

    public function test_one_partition_from_either_header(): void
    {
        $this->assertSame('p1', PartitionContext::fromHeaders($this->request(['X-Partition-ID' => 'p1'])));
        $this->assertSame('p1', PartitionContext::fromHeaders($this->request(['x-partition' => 'p1'])));
        $this->assertSame('p1', PartitionContext::fromHeaders($this->request(['X-Partition-ID' => 'p1', 'X-Partition' => 'p1'])));
        $this->assertSame('p1', PartitionContext::fromHeaders($this->request(['X-Partition-ID' => '', 'X-Partition' => 'p1'])));
        $this->assertNull(PartitionContext::fromHeaders($this->request([])));
    }

    public function test_headers_naming_different_partitions_conflict(): void
    {
        foreach ([
            ['X-Partition-ID' => 'p1', 'X-Partition' => 'p2'],
            ['X-Partition-ID' => ['p1', 'p2']], // one header sent twice
        ] as $headers) {
            try {
                PartitionContext::fromHeaders($this->request($headers));
                $this->fail('expected a conflict for '.json_encode($headers));
            } catch (PartitionConflictException $e) {
                $this->assertSame(['p1', 'p2'], $e->partitionIds);
            }
        }
    }

    public function test_current_prefers_the_validated_attribute(): void
    {
        $request = $this->request(['X-Partition-ID' => 'raw']);
        $this->assertSame('raw', PartitionContext::current($request), 'unguarded route: the header');

        $request->attributes->set('partition_id', 'validated');
        $this->assertSame('validated', PartitionContext::current($request));

        $this->assertNull(PartitionContext::current($this->request(['X-Partition-ID' => 'p1', 'X-Partition' => 'p2'])));
    }
}
