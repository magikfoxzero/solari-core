<?php

namespace NewSolari\Core\Module\Middleware;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Contracts\PartitionAppServiceContract;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class CheckPartitionAppEnabled
{
    /**
     * The partition app service instance.
     */
    protected PartitionAppServiceContract $service;

    /**
     * Create a new middleware instance.
     */
    public function __construct(PartitionAppServiceContract $service)
    {
        $this->service = $service;
    }

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $pluginId = null): Response
    {
        // Skip check if no plugin_id provided
        // This allows system routes and partition management routes to pass through
        if (! $pluginId) {
            return $next($request);
        }

        // Validate plugin ID format to prevent injection attacks
        // Plugin IDs should be alphanumeric with dashes/underscores, max 50 chars
        if (! preg_match('/^[a-zA-Z0-9_-]{1,50}$/', $pluginId)) {
            Log::warning('Invalid plugin ID format', [
                'plugin_id' => substr($pluginId, 0, 100), // Truncate for logging
                'path' => $request->path(),
            ]);

            return response()->json([
                'value' => false,
                'result' => 'Invalid plugin identifier',
                'code' => 400,
            ], 400);
        }

        // Get partition ID from various sources
        $partitionId = $this->getPartitionId($request);

        // If no partition context, return error
        if (! $partitionId) {
            return response()->json([
                'value' => false,
                'result' => 'Partition context required',
                'code' => 400,
            ], 400);
        }

        // Check if app is enabled for this partition
        $isEnabled = $this->service->isEnabled($partitionId, $pluginId);

        if (! $isEnabled) {
            Log::warning('App access denied - disabled for partition', [
                'plugin_id' => $pluginId,
                'partition_id' => $partitionId,
                'user_id' => $this->user($request)?->getRecordId(),
                'path' => $request->path(),
                'method' => $request->method(),
            ]);

            return response()->json([
                'value' => false,
                'result' => 'App is not enabled for this partition',
                'code' => 403,
                'plugin_id' => $pluginId,
            ], 403);
        }

        // Check if app is admin-only
        $isAdminOnly = $this->service->isAdminOnly($partitionId, $pluginId);

        if ($isAdminOnly) {
            $user = $this->user($request);
            $isAdmin = $user !== null && ($user->isSystemUser() || $user->isPartitionAdmin($partitionId));

            if (! $isAdmin) {
                Log::warning('App access denied - admin only', [
                    'plugin_id' => $pluginId,
                    'partition_id' => $partitionId,
                    'user_id' => $user?->getRecordId(),
                    'path' => $request->path(),
                    'method' => $request->method(),
                ]);

                return response()->json([
                    'value' => false,
                    'result' => 'App is restricted to administrators',
                    'code' => 403,
                    'plugin_id' => $pluginId,
                ], 403);
            }
        }

        // App is enabled and user has access, continue with request
        return $next($request);
    }

    /**
     * Get partition ID from request.
     */
    protected function getPartitionId(Request $request): ?string
    {
        // 1. Trusted attributes (set by upstream middleware), else 2. the partition headers'
        // single value (never the POST body) — see PartitionContext
        $partitionId = \NewSolari\Core\Http\PartitionContext::current($request);

        // 3. Authenticated user's partition
        if (! $partitionId) {
            $partitionId = $this->user($request)?->getPartitionId();
        }

        return $partitionId;
    }

    /**
     * The authenticated user (the guard's, else the one AuthenticationMiddleware attached), read
     * through the contract: `$user->partition_id` / `->is_system_user` are null on any implementer
     * that is not the Eloquent model, and a null system flag or partition changes the decision.
     */
    private function user(Request $request): ?IdentityUserContract
    {
        $user = $request->user() ?? $request->attributes->get('authenticated_user');

        return $user instanceof IdentityUserContract ? $user : null;
    }
}
