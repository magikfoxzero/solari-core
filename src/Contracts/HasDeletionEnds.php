<?php

namespace NewSolari\Core\Contracts;

/**
 * A soft-deleting record that joins other records - an edge, as an investigation's connection
 * joins two nodes - and must not be live while one of them is not (CORE-RESTORE, 2026-12-06;
 * coverage/core.md CORE-51; INVEST-2's INVS-13 finding).
 *
 * When a deletion took the record (core's DeletionLedger) and is restored, the record comes back
 * only if every end it names is live: an end that is deleted (on its own, after that deletion) gets
 * the record handed over and brings it back with its own restore; an end that is gone (archived)
 * leaves it deleted for good. The rule of a relationship row's two ends (CORE-47), for a module's
 * own edges.
 */
interface HasDeletionEnds
{
    /**
     * The records this one joins, as [table, record_id] (a null id names none).
     *
     * @return list<array{string, string|null}>
     */
    public function deletionEnds(): array;
}
