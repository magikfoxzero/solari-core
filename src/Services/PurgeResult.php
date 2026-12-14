<?php

namespace NewSolari\Core\Services;

/**
 * Result object for archive purge operations.
 */
class PurgeResult
{
    public function __construct(
        public readonly string $table,
        public readonly int $purged,
        public readonly int $failed,
        public readonly string $message,
    ) {}

    public function isSuccessful(): bool
    {
        return $this->failed === 0 && ! str_starts_with($this->message, 'Purge failed');
    }

    /**
     * @return array{table: string, purged: int, failed: int, message: string, success: bool}
     */
    public function toArray(): array
    {
        return [
            'table' => $this->table,
            'purged' => $this->purged,
            'failed' => $this->failed,
            'message' => $this->message,
            'success' => $this->isSuccessful(),
        ];
    }
}
