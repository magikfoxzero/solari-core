<?php

namespace NewSolari\Core\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A GDPR purge (ArchiveService::gdprPurge(), gdprPurgeByUser()) is about to hard-delete the rows of
 * $table whose $column is $value, from the table and its archive table, inside the purge's
 * transaction (the rows are still there to read). A module whose rows stand for something outside
 * the database - the files module's stored bytes - removes that too: the purge removes everything
 * at once (privacy first; the owner's acceptance of 2026-12-06, CORE-RESTORE, coverage/core.md
 * CORE-52 and files.md FILES-12). A listener that throws fails the purge (rolled back).
 */
final class RecordsPurging
{
    use Dispatchable;

    public function __construct(
        public readonly string $table,
        public readonly string $column,
        public readonly string $value,
    ) {}
}
