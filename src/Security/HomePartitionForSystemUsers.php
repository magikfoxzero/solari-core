<?php

namespace NewSolari\Core\Security;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Support\IdentityModels;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `partition.home`: on the routes that carry it a system user works in their HOME
 * partition, whichever partition they selected. The request's partition (PartitionContext's
 * validated attribute) becomes their home partition, so PartitionScope, the plugins' list queries
 * and every reader of PartitionContext::validated() agree with the module's own home-partition
 * reads and writes.
 *
 * For the modules whose data is the user's own and kept in their home partition, a decided rule of
 * each: bottles (one ocean per user: BottlesBaseController, "Partitions"), notification-center (a
 * user's notifications and counts), friends (the edges are the inviter's partition's),
 * private-messages (messages stay in the sender's partition) and iap (coins and premium, spent in
 * bottles). A system user works in one
 * partition at a time (PartitionScope); until 2026-11-30 PartitionScope skipped system users, so
 * these modules' explicit home-partition queries were the whole filter. Under the working-partition
 * rule a system user working in another partition got the intersection of the two: nothing.
 *
 * Nothing changes for anyone else: a user who is not a system user only ever works in their home
 * partition (AuthenticationMiddleware refuses any other). The partition is the authenticated user's
 * own, never a client value, and it is looked up: a system user whose home partition is
 * soft-deleted or missing gets 404 'Partition not found'; a deactivated one stays open to them. It must run after
 * the authenticating middleware (list it after auth.api); without an authenticated user it does
 * nothing.
 */
final class HomePartitionForSystemUsers
{
    public const ALIAS = 'partition.home';

    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->attributes->get('authenticated_user');
        if (! $user instanceof IdentityUserContract) {
            $user = Auth::hasUser() ? Auth::user() : null;
        }

        if ($user instanceof IdentityUserContract && $user->isSystemUser()) {
            // Looked up, as AuthenticationMiddleware looks up a selected partition: a soft-deleted
            // or missing home partition is none to work in. It was set without a lookup, so a system
            // user worked in a deleted partition. A deactivated one stays open to system users, as
            // everywhere (they manage partitions).
            //
            // The answer is the app's for a partition that is gone: 404 'Partition not found', what
            // these modules' own actions answer (bottles' BottlesBaseController::requireUserPartition(),
            // pinned by its PartitionGoneTest) and what the record layer answers for anything outside
            // an existing partition (the controller trait's 'Item not found'). Not 403: nothing is
            // forbidden, the partition is not there. Not AuthenticationMiddleware's 401 for a regular
            // user whose home is gone either: that user's whole session is the partition's, while a
            // system user is authenticated, and a 401 sends the SPA into a token refresh that cannot help.
            $home = $user->getPartitionId();
            if ($home === null || $home === '' || IdentityModels::partition()::find($home) === null) {
                Log::warning('partition.home refused: the system user\'s home partition is deleted or missing', [
                    'user_id' => $user->getRecordId(),
                    'partition_id' => $home,
                    'path' => $request->path(),
                ]);

                return response()->json([
                    'value' => false,
                    'result' => 'Partition not found',
                    'code' => 404,
                ], 404);
            }
            $request->attributes->set(PartitionContext::ATTRIBUTE, $home);
        }

        return $next($request);
    }
}
