<?php

namespace NewSolari\Core\Security;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TestAuthenticationMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Security: Only process in testing environment
        // Do NOT use runningInConsole() as it's true for artisan commands in production
        // APP_ENV must be explicitly set to 'testing' for test authentication
        if (! app()->environment('testing')) {
            return $next($request);
        }

        // Additional safety check: require explicit opt-in via config
        if (! config('app.allow_test_authentication', false)) {
            return $next($request);
        }

        // Check for user ID in headers (safe alternative to serialization)
        $testUserId = $request->header('X-Test-User-Id');
        // The headers' one partition; none when they disagree (AuthenticationMiddleware then
        // refuses the request with 400, as it does in production).
        $headerPartitions = \NewSolari\Core\Http\PartitionContext::headerValues($request);
        $partitionId = count($headerPartitions) === 1 ? $headerPartitions[0] : null;

        if (is_string($testUserId) && $testUserId !== '') {
            // Look up the user by ID without partition scope
            // This is necessary because the X-Partition-ID header might specify a different
            // partition than the user belongs to (e.g., system user accessing other partitions)
            $userModel = \NewSolari\Core\Support\IdentityModels::user();
            $user = $userModel::withoutGlobalScope('partition')->find($testUserId);

            if ($user instanceof \Illuminate\Contracts\Auth\Authenticatable) {
                // Store the user object directly in the request attributes
                $request->attributes->set('authenticated_user', $user);

                // Set the user in Laravel's Auth system so Auth::id() works
                \Illuminate\Support\Facades\Auth::setUser($user);

                // Set partition ID if provided - in both attributes (for global scopes) and input
                if ($partitionId) {
                    // Set in attributes for PartitionScope to read
                    $request->attributes->set('partition_id', $partitionId);

                    // Note: Do NOT merge into $request->input() — production middleware uses
                    // $request->attributes only. Merging would make tests pass with a
                    // different security model than production.
                }
            }
        }

        return $next($request);
    }
}
