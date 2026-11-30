<?php

namespace NewSolari\Core\Security;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use NewSolari\Core\Http\PartitionConflictException;
use NewSolari\Core\Http\PartitionContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware for service-to-service authentication.
 * Validates a shared secret token passed as a Bearer token.
 * This is simpler than JWT user auth and works for internal service calls.
 *
 * Used by multiple modules that expose service-to-service endpoints.
 * Supports optional service name parameter for per-service token lookup:
 *   - service.token          → checks services.service_token
 *   - service.token:ai       → checks services.ai.service_token, falls back to default
 *   - service.token:notifications → checks services.notification_center.token, falls back to default
 */
class VerifyServiceToken
{
    /**
     * Map of service names to their config keys for per-service tokens.
     *
     * @var array<string, string>
     */
    protected static array $serviceConfigKeys = [
        'ai' => 'services.ai.service_token',
        'notifications' => 'services.notification_center.service_token',
        'websocket' => 'websocket.service_token',
    ];

    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $service = null): Response
    {
        $token = $request->bearerToken();
        $expectedToken = $this->resolveExpectedToken($service);

        if (!$token || !$expectedToken || !hash_equals($expectedToken, $token)) {
            return response()->json([
                'value' => false,
                'result' => 'Invalid service token',
                'code' => 401,
            ], 401);
        }

        // The calling service is authenticated and trusted to name the partition it acts in
        // (friends' Http*Service send X-Partition-ID): establish it as the request's validated
        // partition, which is the only one PartitionScope applies (it no longer reads headers).
        try {
            $partitionId = PartitionContext::fromHeaders($request);
        } catch (PartitionConflictException) {
            return response()->json([
                'value' => false,
                'result' => 'Conflicting partition headers: X-Partition-ID and X-Partition must name the same partition',
                'code' => 400,
            ], 400);
        }
        if ($partitionId !== null && PartitionContext::validated($request) === null) {
            $request->attributes->set(PartitionContext::ATTRIBUTE, $partitionId);
        }

        return $next($request);
    }

    /**
     * Resolve the expected token for the given service.
     * Per-service config takes priority, then global service_token.
     */
    protected function resolveExpectedToken(?string $service): ?string
    {
        // Check per-service config first (env() values: a string, or null when unset; anything
        // else is no token)
        if ($service && isset(static::$serviceConfigKeys[$service])) {
            $serviceToken = config(static::$serviceConfigKeys[$service]);
            if (is_string($serviceToken) && $serviceToken !== '') {
                return $serviceToken;
            }
        }

        $fallback = config('services.service_token');
        if (! is_string($fallback) || $fallback === '') {
            Log::critical('VerifyServiceToken: No service_token configured — all service-to-service requests will be rejected');

            return null;
        }

        return $fallback;
    }
}
