<?php

namespace NewSolari\Core\Services;

/**
 * Result object for GDPR purge operations.
 *
 * $remaining (C-GDPR round 2, 2026-12-22): a user's purge that is incomplete because rows naming the user remain in
 * tables it does not reach (archive.gdpr.elsewhere, another module's to purge): those tables and their rows; the
 * purge then answers success false.
 */
class GdprPurgeResult
{
    /**
     * @param  array<string, int>  $remaining  table => rows that still name the user
     */
    public function __construct(
        public readonly bool $success,
        public readonly int $mainDeleted,
        public readonly int $archiveDeleted,
        public readonly int $cascadeDeleted,
        public readonly string $message,
        public readonly array $remaining = [],
    ) {}

    public function getTotalDeleted(): int
    {
        return $this->mainDeleted + $this->archiveDeleted + $this->cascadeDeleted;
    }

    /**
     * @return array{success: bool, main_deleted: int, archive_deleted: int, cascade_deleted: int, total_deleted: int, message: string}
     */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'main_deleted' => $this->mainDeleted,
            'archive_deleted' => $this->archiveDeleted,
            'cascade_deleted' => $this->cascadeDeleted,
            'total_deleted' => $this->getTotalDeleted(),
            'message' => $this->message,
        ];
    }
}
