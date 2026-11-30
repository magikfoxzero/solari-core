<?php

namespace NewSolari\Core\Http;

/**
 * A request named more than one partition (X-Partition-ID and X-Partition, or one of them
 * repeated, with different values). See PartitionContext.
 */
final class PartitionConflictException extends \RuntimeException
{
    /** @param list<string> $partitionIds */
    public function __construct(public readonly array $partitionIds)
    {
        parent::__construct('The request names more than one partition');
    }
}
