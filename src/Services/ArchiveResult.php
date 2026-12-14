<?php

namespace NewSolari\Core\Services;

/**
 * Result object for archive operations.
 */
class ArchiveResult
{
    public function __construct(
        public readonly string $table,
        public readonly int $archived,
        public readonly int $failed,
        public readonly int $skipped,
        public readonly string $message,
    ) {}

    public function isSuccessful(): bool
    {
        return $this->failed === 0 && ! str_starts_with($this->message, 'Archive failed');
    }

    /**
     * @return array{table: string, archived: int, failed: int, skipped: int, message: string, success: bool}
     */
    public function toArray(): array
    {
        return [
            'table' => $this->table,
            'archived' => $this->archived,
            'failed' => $this->failed,
            'skipped' => $this->skipped,
            'message' => $this->message,
            'success' => $this->isSuccessful(),
        ];
    }
}
