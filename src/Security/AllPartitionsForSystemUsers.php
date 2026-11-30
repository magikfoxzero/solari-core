<?php

namespace NewSolari\Core\Security;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `partition.all`: on the routes that carry it, a system user's queries span every
 * partition (PartitionScope adds no partition filter for them). Everywhere else a system user works
 * in one partition at a time, like everyone: the request's validated partition (the one they
 * selected, X-Partition-ID), else their home partition (PartitionScope::resolvePartitionId()).
 *
 * Until 2026-11-30 PartitionScope skipped system users on every route, so their lists, searches
 * and exports of every module, and every read by id, spanned all partitions; cross-partition
 * visibility is now declared by the route instead. Only explicit administration carries it:
 * identity's user, partition, group, permission, soft-ban, registry-settings and system
 * administration and the caller's own identity (/auth/me), in
 * modules/identity/backend/routes/api.php. AllPartitionsRoutesTest (core's
 * webos/tests/Feature/Security) pins that list, so a new route with it fails until reviewed.
 *
 * It changes nothing for anyone else: a user who is not a system user is scoped to their own
 * partition on these routes too.
 */
final class AllPartitionsForSystemUsers
{
    public const ALIAS = 'partition.all';

    /** Request attribute this middleware sets; PartitionScope reads it. */
    public const ATTRIBUTE = 'partition_scope_all_partitions';

    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::ATTRIBUTE, true);

        return $next($request);
    }

    /** Whether the request's route declares cross-partition visibility for system users. */
    public static function declaredBy(Request $request): bool
    {
        return $request->attributes->get(self::ATTRIBUTE) === true;
    }
}
