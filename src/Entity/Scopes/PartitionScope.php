<?php

namespace NewSolari\Core\Entity\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Security\AllPartitionsForSystemUsers;

/**
 * Global scope for partition-based multi-tenant data isolation.
 *
 * This scope automatically filters queries by partition_id to ensure
 * data isolation between tenants. It resolves the partition context from:
 * 1. Laravel Context (for background jobs)
 * 2. The validated partition (PartitionContext::validated(): the request attribute that
 *    AuthenticationMiddleware, the websocket token or VerifyServiceToken established)
 * 3. Authenticated user's partition
 *
 * Never from a raw partition header: on an unauthenticated route nothing validates it, and the
 * scope used to apply it there, so the caller chose the partition every query of the request ran
 * in (and an authenticated request whose middleware sets no attribute, such as the identity
 * service's own, was scoped by the header instead of the user's partition). A public route that
 * needs a partition's records derives the partition from the record or token it resolves and
 * queries it explicitly (inPartition()).
 *
 * The rule that keeps this safe: an anonymous request (no authenticating middleware, no Context
 * partition) is NOT filtered, so a route without authentication must never return partitioned
 * records it found through this scope. It answers from configuration, from the caller's own
 * credential or token, or from a partition it derives from the link or record and queries
 * explicitly. The guard is UnauthenticatedRoutesTest (core's webos/tests/Feature/Security, which
 * covers every package route core serves, and the identity service's): it pins every route
 * without authentication with the reason it returns no partitioned data, so a new one fails
 * until reviewed. A behavioural probe of each route is not possible in general (each needs real
 * credentials, a signed link or a webhook signature to get past validation).
 *
 * @see DB-HIGH-002 - Missing Global Partition Scopes
 *
 * @implements Scope<Model>
 */
class PartitionScope implements Scope
{
    public const SCOPE_NAME = 'partition';

    /**
     * Apply the partition scope to the query.
     *
     * Records are included if:
     * 1. partition_id matches the current partition context
     * 2. partition_id is NULL (system-wide records accessible to all partitions)
     *
     * System users are scoped like everyone, to the partition they work in: the request's
     * validated partition (the one they selected), else their home partition. Only on a route
     * that declares cross-partition administration (`partition.all`,
     * Security\AllPartitionsForSystemUsers: identity's user, partition, group, permission and
     * system administration) is a system user's query unfiltered. They bypassed this scope on
     * every route until 2026-11-30, so every list, search and export of every module, and every
     * read by id, spanned all partitions for them.
     */
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();
        if ($user instanceof IdentityUserContract && $user->isSystemUser()
            && AllPartitionsForSystemUsers::declaredBy(request())) {
            return;
        }

        $partitionId = $this->resolvePartitionId();

        if ($partitionId === null) {
            if ($user) {
                // SECURITY: Authenticated user with no resolved partition_id
                // must NOT see data from any partition. Apply impossible condition.
                Log::warning('PartitionScope: No partition context for authenticated user, denying all data', [
                    'model' => get_class($model),
                    'table' => $model->getTable(),
                    'user_id' => $user->getAuthIdentifier(),
                ]);

                $builder->whereRaw('1 = 0');

                return;
            }

            // Unauthenticated work (login, registration, public links, webhooks, console and
            // queue work without a Context partition) has no validated partition: unfiltered,
            // whatever partition header it sends — the header no longer chooses one. Such a
            // route derives a partition from the record or token it resolves and queries it
            // explicitly (inPartition()).
            Log::debug('PartitionScope: No validated partition for unauthenticated request', [
                'model' => get_class($model),
                'table' => $model->getTable(),
            ]);

            return;
        }

        $table = $model->getTable();

        // Include records that match the partition OR have NULL partition_id (system-wide)
        $builder->where(function ($query) use ($table, $partitionId) {
            $query->where($table.'.partition_id', $partitionId)
                  ->orWhereNull($table.'.partition_id');
        });
    }

    /**
     * Resolve the partition ID from available contexts.
     */
    protected function resolvePartitionId(): ?string
    {
        // 1. Check Laravel Context (for background jobs and queued work)
        if (Context::has('partition_id')) {
            $contextPartitionId = Context::get('partition_id');

            return is_string($contextPartitionId) && $contextPartitionId !== '' ? $contextPartitionId : null;
        }

        // 2. The validated partition only (set by middleware). The partition headers are not a
        // source: PartitionContext::current() would hand back the raw header wherever no
        // middleware validated one — every unauthenticated route.
        $validated = PartitionContext::validated(request());
        if ($validated !== null) {
            return $validated;
        }

        // 3. Fall back to authenticated user's partition (through the contract: a property read
        // is null on any implementer that is not the Eloquent model)
        $user = Auth::user();
        if ($user instanceof IdentityUserContract) {
            return $user->getPartitionId();
        }

        return null;
    }

    // No extend() macros: forPartition / withoutPartitionScope are BelongsToPartition scopes
    // (scopeForPartition, scopeWithoutPartitionScope), which analysis sees; allPartitions had no
    // caller (withoutPartitionScope() is the same query).
}
