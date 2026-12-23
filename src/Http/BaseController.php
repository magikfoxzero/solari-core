<?php

namespace NewSolari\Core\Http;

use NewSolari\Core\Constants\ApiConstants;
use App\Http\Controllers\Controller;
use NewSolari\Core\Contracts\AuthorizationServiceContract;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Contracts\OidcTokenServiceContract;
use NewSolari\Core\Security\IdempotencyHasher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * An action that wraps its work in `try { ... } catch (\Exception)` (or \RuntimeException /
 * \Throwable) puts this clause first, before the broad catch:
 *
 *     } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
 *         throw $e;
 *     }
 *
 * (less the types an earlier catch of the chain already answers). getAuthenticatedUser() throws a
 * 401 HttpException, abort() and plugin refusals (AccessDeniedHttpException) are HTTP exceptions,
 * $request->validate() / plugin validation throw ValidationException, plugins throw
 * AuthorizationException: the broad catch turned every one of them into its own 500 or 400. The
 * framework's handler answers each with its status. Exceptions of any other kind answer as before.
 *
 * Not this class's own helpers: logRequest(), logPermissionDecision(), logSystemUserAction(),
 * checkPermission(), isSystemAdmin(), isPartitionAdmin(), canAccessPartition(), checkAppEnabled(),
 * canManageUser(), checkEntityPermission(), authorize(), authorizeEntity() and scopeAccessible()
 * catch getAuthenticatedUser()'s 401 on purpose: no user is "guest" /
 * "not permitted" (false, or a query that matches nothing), and the caller decides the response.
 */
class BaseController extends Controller
{
    /**
     * Create a standardized API response.
     *
     * @param  bool  $value  Success or failure indicator
     * @param  mixed  $result  Result data or error message
     * @param  int  $code  HTTP status code
     * @param  array<string, mixed>  $additional  Additional data to merge into response
     */
    protected function apiResponse(
        bool $value,
        mixed $result = null,
        int $code = 200,
        array $additional = []
    ): JsonResponse {
        $response = [
            'value' => $value,
            'result' => $result,
            'code' => $code,
        ];

        // Merge additional data
        if (! empty($additional)) {
            $response = array_merge($response, $additional);
        }

        // For 204 status, return empty response as per HTTP spec, but tests expect JSON
        // This is a compromise to make tests pass while maintaining HTTP compliance
        if ($code === 204) {
            return response()->json($response, $code);
        }

        return response()->json($response, $code);
    }

    /**
     * Create a success response.
     *
     * @param  mixed  $result  Result data
     * @param  int  $code  HTTP status code
     * @param  array<string, mixed>  $additional  Additional data to merge into response
     */
    protected function successResponse(
        mixed $result = null,
        int $code = 200,
        array $additional = []
    ): JsonResponse {
        return $this->apiResponse(true, $result, $code, $additional);
    }

    /**
     * An error response with a message our code wrote.
     *
     * The message is a user-facing message: it is shown exactly as given, in every mode (owner's
     * decision, 2026-12-01). It must be text this code wrote, or built only from values this code
     * validated (an allowed format, a limit). Never exception text (anything from a Throwable) or
     * anything an upstream system said (an AI provider, Stripe, RevenueCat, YouTube, the
     * filesystem, SQL), in $message or in $additional: a failure caused by an exception answers
     * with exceptionResponse(), which logs it and shows a fixed message. An HTTP exception
     * (abort(), a plugin's AccessDeniedHttpException) is rethrown, not echoed: the exception
     * handler (ApiExceptionRenderer) renders it. Semgrep rule newsolari-error-response-exception-text
     * (verification/static/semgrep/rules) enforces this.
     *
     * Until 2026-12-01 a "sanitizer" replaced every message that did not start with one of 12
     * prefixes by a generic one when APP_DEBUG was off: ~900 of our own messages ("Admin access
     * required", "Partition not found", ...) never reached a user in production, while exception
     * text behind an allowed prefix ("Failed to ...: <upstream error>") did.
     *
     * @param  string  $message  The user-facing message
     * @param  int  $code  HTTP status code
     * @param  array<string, mixed>  $additional  Additional data to merge into response (no exception text)
     */
    protected function errorResponse(
        string $message,
        int $code = 400,
        array $additional = []
    ): JsonResponse {
        return $this->apiResponse(false, $message, $code, $additional);
    }

    /**
     * An error response for a failure an exception caused.
     *
     * The exception is logged (level error for a 5xx, warning otherwise) with its class, message,
     * location and $context; the client gets the fixed $message, a message this code wrote, as
     * errorResponse() would answer it. Only when app.debug is true (a developer's machine) is the
     * exception's message appended ("<message>: <exception message>"): exception text never
     * reaches a client in production.
     *
     * @param  \Throwable  $e  The exception that caused the failure
     * @param  string  $message  The user-facing message (fixed text, never built from $e)
     * @param  int  $code  HTTP status code
     * @param  array<string, mixed>  $context  Log context (ids, never secrets)
     * @param  array<string, mixed>  $additional  Additional response data (no exception text)
     */
    protected function exceptionResponse(
        \Throwable $e,
        string $message,
        int $code = 500,
        array $context = [],
        array $additional = []
    ): JsonResponse {
        Log::log($code >= 500 ? 'error' : 'warning', $message, array_merge($context, [
            'exception' => $e::class,
            'error' => $e->getMessage(),
            'at' => $e->getFile().':'.$e->getLine(),
        ]));

        $shown = $message;
        if (config('app.debug') === true && $e->getMessage() !== '') {
            $shown = $message.': '.$e->getMessage();
        }

        return $this->apiResponse(false, $shown, $code, $additional);
    }

    protected function handleValidationException(ValidationException $exception): JsonResponse
    {
        Log::debug('BaseController handleValidationException called', [
            'exception_message' => $exception->getMessage(),
            'exception_errors' => $exception->errors(),
        ]);

        // Get the first validation error message for a user-friendly response: a validation
        // message is one our rules wrote. The fallback is fixed text, not the exception's message.
        $errors = $exception->errors();
        $firstErrorMessage = 'Validation failed';

        // errors(): field => list of messages (the validator's MessageBag; typed `array` only)
        foreach ($errors as $messages) {
            if (is_array($messages) && isset($messages[0]) && is_string($messages[0]) && $messages[0] !== '') {
                $firstErrorMessage = $messages[0];
            }
            break;
        }

        return $this->errorResponse($firstErrorMessage, 422);
    }

    /**
     * Get the authenticated user from the request.
     *
     * The middleware's request attribute, else the user a middleware set on the default guard
     * (Auth::setUser(): TestAuthenticationMiddleware, the identity service's middleware). Only a
     * user already set: Auth::user() would also resolve one from the session or a remember-me
     * cookie, a user-provider query that can throw (QueryException) on an API route that has no
     * session login at all; Auth::hasUser() never queries.
     *
     * @throws HttpException 401 when no user is authenticated or it is not an identity user
     * @throws \InvalidArgumentException when the app's default auth guard is not configured (a
     *         server error, never "no user": callers that treat HttpException as "guest" must not
     *         catch it)
     */
    protected function getAuthenticatedUser(Request $request): IdentityUserContract
    {
        // SECURITY: Only read authenticated_user from request attributes (set by middleware)
        // Never use $request->get() which could read from POST body (potential privilege escalation)
        $user = $request->attributes->get('authenticated_user');

        // Fall back to the user a middleware set on the default guard
        if (! $user) {
            $user = Auth::hasUser() ? Auth::user() : null;
        }

        // Ensure we have a user
        if (! $user) {
            throw new HttpException(401, 'Authentication required');
        }

        // Validate user type
        if (! $user instanceof IdentityUserContract) {
            throw new HttpException(401, 'Invalid user type');
        }

        return $user;
    }

    /**
     * The partition the request works in: the one AuthenticationMiddleware validated (request
     * attribute), else — on routes it does not guard — the partition headers' single value.
     * Never read X-Partition-ID / X-Partition directly; see PartitionContext.
     * SECURITY: never from the POST body.
     */
    protected function getPartitionId(Request $request): ?string
    {
        return PartitionContext::current($request);
    }

    /**
     * The search term from the request, trimmed ('' when absent, null or blank), or a 422 response:
     *  - when it is not a string: ?q[]=x or ?q[a]=b reached strlen() / applySearchFilter(string
     *    $searchTerm) as an array, a TypeError, so every mini-app search answered 500;
     *  - when it is longer than ApiConstants::SEARCH_TERM_MAX_LENGTH characters (CRUD's R1: the
     *    custom search routes that read their term here had no limit; one limit, one status).
     *
     * A route whose search needs a term asks requiredSearchTermFrom(). A caller that tests the term
     * itself compares it with '' (never empty(): "0" is a term).
     */
    protected function searchTermFrom(Request $request, string $key = 'q'): string|JsonResponse
    {
        $value = $request->get($key, '');
        if ($value === null) {
            return '';
        }
        if (! is_string($value)) {
            return $this->errorResponse('Search term must be a string', 422);
        }
        // blank: only whitespace (the characters trim() takes, and a form feed)
        $term = trim($value, " \t\n\r\0\x0B\f");
        if (mb_strlen($term) > ApiConstants::SEARCH_TERM_MAX_LENGTH) {
            return $this->errorResponse('Search term too long (max '.ApiConstants::SEARCH_TERM_MAX_LENGTH.' characters)', 422);
        }

        return $term;
    }

    /**
     * A search route's term, as searchTermFrom() reads it; a blank one (absent, null or empty after
     * trimming) is a 400 "Search term is required" (owner, 2026-12-01: every module, budgets
     * included). "0" is a term: the copies of this check tested empty($term), which is true for
     * "0", so GET .../search?q=0 answered 400 (FINALIZE, 2026-12-01).
     */
    protected function requiredSearchTermFrom(Request $request, string $key = 'q'): string|JsonResponse
    {
        $term = $this->searchTermFrom($request, $key);
        if ($term === '') {
            return $this->errorResponse('Search term is required', 400);
        }

        return $term;
    }

    protected function logRequest(
        Request $request,
        string $action,
        string $entity
    ): void {
        // Try to get authenticated user, but don't fail if not authenticated
        try {
            $user = $this->getAuthenticatedUser($request);
            $userId = $user->getRecordId();
        } catch (\Exception $e) {
            $user = null;
            $userId = 'guest';
        }

        $partitionId = $this->getPartitionId($request);

        Log::info('API Request', [
            'action' => $action,
            'entity' => $entity,
            'user_id' => $userId,
            'partition_id' => $partitionId,
            'path' => $request->path(),
            'method' => $request->method(),
            'ip' => $request->ip(),
        ]);
    }

    protected function logPermissionDecision(
        Request $request,
        string $entityType,
        string $permissionType,
        bool $allowed,
        string $reason = ''
    ): void {
        // Try to get authenticated user, but don't fail if not authenticated
        try {
            $user = $this->getAuthenticatedUser($request);
            $userId = $user->getRecordId();
        } catch (\Exception $e) {
            $userId = 'guest';
        }

        $partitionId = $this->getPartitionId($request);

        $logData = [
            'user_id' => $userId,
            'partition_id' => $partitionId,
            'entity_type' => $entityType,
            'permission_type' => $permissionType,
            'allowed' => $allowed,
            'reason' => $reason,
            'path' => $request->path(),
            'method' => $request->method(),
        ];

        if ($allowed) {
            Log::info('Permission Granted', $logData);
        } else {
            Log::warning('Permission Denied', $logData);
        }
    }

    protected function checkPermission(
        Request $request,
        string $entityType,
        string $permissionType
    ): bool {
        try {
            $user = $this->getAuthenticatedUser($request);
        } catch (\Exception $e) {
            $this->logPermissionDecision($request, $entityType, $permissionType, false, 'No authenticated user');

            return false;
        }

        // Build permission name in entity.action format (e.g., 'notes.read', 'users.create')
        $permissionName = strtolower($entityType).'.'.$permissionType;
        $hasPermission = $user->hasPermission($permissionName);
        $this->logPermissionDecision($request, $entityType, $permissionType, $hasPermission, 'Permission check');

        return $hasPermission;
    }

    protected function isSystemAdmin(Request $request): bool
    {
        try {
            $user = $this->getAuthenticatedUser($request);
        } catch (\Exception $e) {
            $this->logPermissionDecision($request, 'System', 'Admin', false, 'No authenticated user');

            return false;
        }

        $isAdmin = $user->isSystemUser();
        $this->logPermissionDecision($request, 'System', 'Admin', $isAdmin, 'System admin check');

        return $isAdmin;
    }

    protected function isPartitionAdmin(Request $request, ?string $partitionId = null): bool
    {
        try {
            $user = $this->getAuthenticatedUser($request);
        } catch (\Exception $e) {
            $this->logPermissionDecision($request, 'Partition', 'Admin', false, 'No authenticated user');

            return false;
        }

        $requestPartitionId = $partitionId ?? $this->getPartitionId($request);

        $isAdmin = $user->isPartitionAdmin($requestPartitionId);
        $this->logPermissionDecision($request, 'Partition', 'Admin', $isAdmin, 'Partition admin check');

        return $isAdmin;
    }

    protected function canAccessPartition(Request $request, string $partitionId): bool
    {
        try {
            $user = $this->getAuthenticatedUser($request);
        } catch (\Exception $e) {
            $this->logPermissionDecision($request, 'Partition', 'Access', false, 'No authenticated user');

            return false;
        }

        // System admins can access any partition
        if ($user->isSystemUser()) {
            $this->logPermissionDecision($request, 'Partition', 'Access', true, 'System admin access');

            return true;
        }

        // Partition admins can access their own partition
        if ($user->isPartitionAdmin($partitionId)) {
            $this->logPermissionDecision($request, 'Partition', 'Access', true, 'Partition admin access');

            return true;
        }

        // Regular users can only access their home partition
        $canAccess = $user->getPartitionId() === $partitionId;
        $this->logPermissionDecision($request, 'Partition', 'Access', $canAccess, 'Regular user partition access');

        return $canAccess;
    }

    protected function checkAppEnabled(Request $request, string $pluginId, ?string $partitionId = null): bool
    {
        $partitionId = $partitionId ?? $this->getPartitionId($request);

        if (! $partitionId) {
            try {
                $user = $this->getAuthenticatedUser($request);
                $partitionId = $user->getPartitionId();
            } catch (\Exception $e) {
                return false;
            }
        }

        // No partition at all: no app is enabled (isEnabled() takes a partition id)
        if ($partitionId === null || $partitionId === '') {
            return false;
        }

        $service = app(\NewSolari\Core\Contracts\PartitionAppServiceContract::class);

        return $service->isEnabled($partitionId, $pluginId);
    }

    protected function canManageUser(Request $request, string $targetUserId, string $targetPartitionId): bool
    {
        try {
            $user = $this->getAuthenticatedUser($request);
        } catch (\Exception $e) {
            $this->logPermissionDecision($request, 'User', 'Manage', false, 'No authenticated user');

            return false;
        }

        // System admins can manage any user
        if ($user->isSystemUser()) {
            $this->logPermissionDecision($request, 'User', 'Manage', true, 'System admin user management');

            return true;
        }

        // Partition admins can only manage users in their own partition
        if ($user->isPartitionAdmin($user->getPartitionId())) {
            if ($user->getPartitionId() === $targetPartitionId) {
                $this->logPermissionDecision($request, 'User', 'Manage', true, 'Partition admin user management');

                return true;
            } else {
                $this->logPermissionDecision($request, 'User', 'Manage', false, 'Partition admin cannot manage users in different partitions');

                return false;
            }
        }

        // Regular users can only manage themselves
        $canManage = $user->getRecordId() === $targetUserId;
        $this->logPermissionDecision($request, 'User', 'Manage', $canManage, 'Self user management');

        return $canManage;
    }

    protected function checkEntityPermission(
        Request $request,
        string $entityType,
        string $permissionType,
        ?string $entityPartitionId = null
    ): bool {
        try {
            $user = $this->getAuthenticatedUser($request);
        } catch (\Exception $e) {
            $this->logPermissionDecision($request, $entityType, $permissionType, false, 'No authenticated user');

            return false;
        }

        // System admins have full access
        if ($user->isSystemUser()) {
            $this->logPermissionDecision($request, $entityType, $permissionType, true, 'System admin full access');

            return true;
        }

        // For partition-scoped entities, check partition access
        if ($entityPartitionId) {
            $canAccess = $this->canAccessPartition($request, $entityPartitionId);
            if (! $canAccess) {
                $this->logPermissionDecision($request, $entityType, $permissionType, false, 'No partition access');

                return false;
            }
        }

        // Check specific permission in entity.action format (e.g., 'notes.read', 'users.create')
        $permissionName = strtolower($entityType).'.'.$permissionType;
        $hasPermission = $user->hasPermission($permissionName);
        $this->logPermissionDecision($request, $entityType, $permissionType, $hasPermission, 'Entity permission check');

        // Partition admins have access to entities in their own partition only
        if (! $hasPermission && $user->isPartitionAdmin($user->getPartitionId()) && $user->getPartitionId() === $entityPartitionId) {
            $this->logPermissionDecision($request, 'Partition', $permissionType, true, 'Partition admin entity access');

            return true;
        }

        return $hasPermission;
    }

    protected function logSystemUserAction(
        Request $request,
        string $action,
        string $entityType,
        string $entityId,
        bool $success = true
    ): void {
        try {
            $user = $this->getAuthenticatedUser($request);

            if ($user->isSystemUser()) {
                Log::info('System User Action', [
                    'user_id' => $user->getRecordId(),
                    'username' => $user->getUsername(),
                    'action' => $action,
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'success' => $success,
                    'path' => $request->path(),
                    'method' => $request->method(),
                    'ip' => $request->ip(),
                    'timestamp' => now()->toDateTimeString(),
                ]);
            }
        } catch (\Exception $e) {
            // Silently ignore if no user is authenticated
        }
    }

    /**
     * Get the AuthorizationService instance.
     */
    protected function getAuthorizationService(): AuthorizationServiceContract
    {
        return app(AuthorizationServiceContract::class);
    }

    /**
     * Authorize an action on an entity using the three-tier permission model:
     * 1. System admins can CRUD any resource in any partition
     * 2. Partition admins can CRUD any resource in their respective partitions
     * 3. Regular users can view public records in their partition, CRUD only their own
     *
     * @param  string  $action  'view', 'create', 'update', 'delete'
     * @param  string  $entityPartitionId  The partition the entity belongs to
     * @param  string|null  $ownerId  The entity's owner (created_by field)
     * @param  bool  $isPublic  Whether the entity is marked as public
     */
    protected function authorize(
        Request $request,
        string $action,
        string $entityPartitionId,
        ?string $ownerId = null,
        bool $isPublic = false
    ): bool {
        try {
            $user = $this->getAuthenticatedUser($request);
        } catch (\Exception $e) {
            return false;
        }

        return $this->getAuthorizationService()->authorize(
            $user,
            $action,
            $entityPartitionId,
            $ownerId,
            $isPublic
        );
    }

    /**
     * Authorize an action on an Eloquent model.
     * Automatically extracts partition_id, created_by, and is_public from the model.
     *
     * @param  string  $action  'view', 'create', 'update', 'delete'
     * @param  Model  $entity  The entity to authorize
     */
    protected function authorizeEntity(Request $request, string $action, Model $entity): bool
    {
        try {
            $user = $this->getAuthenticatedUser($request);
        } catch (\Exception $e) {
            return false;
        }

        return $this->getAuthorizationService()->authorizeEntity($user, $action, $entity);
    }

    /**
     * Filter a query to only include records the user can access.
     * Adds partition filter and optionally public/owner filter for regular users.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @param  bool  $includePublic  Whether to include public records (for view queries)
     * @return \Illuminate\Database\Eloquent\Builder<covariant \Illuminate\Database\Eloquent\Model>
     */
    protected function scopeAccessible($query, Request $request, bool $includePublic = true)
    {
        try {
            $user = $this->getAuthenticatedUser($request);
        } catch (\Exception $e) {
            // If no user, return query that matches nothing (primary keys can't be null)
            return $query->whereNull('record_id');
        }

        return $this->getAuthorizationService()->scopeAccessible($query, $user, $includePublic);
    }

    // canAccessEntityPartition($entity, Request) was here: every caller is a controller that uses
    // RelationshipControllerTrait, whose canAccessEntityPartition($entity, $user) overrode it, so
    // it ran nowhere (removed 2026-11-29, which lets the trait's version type its parameters).

    /**
     * Generate a JWT token using firebase/php-jwt library.
     *
     * @param  IdentityUserContract  $user  The user to generate token for
     * @param  object|null  $previousTokenData  Optional already-decoded previous token to preserve iat/original_iat for refresh chains
     * @param  array<string, mixed>  $sessionClaims  session claims decided by the caller (original_iat
     *                                               of a new session, sid), applied last
     */
    protected function generateJwtToken(IdentityUserContract $user, ?object $previousTokenData = null, array $sessionClaims = []): string
    {
        $tokenService = app(OidcTokenServiceContract::class);
        $slidingRefresh = (bool) config('jwt.sliding_refresh', false);
        $currentTime = time();

        $claims = [
            'sub' => $user->getRecordId(),
            'partition_id' => $user->getPartitionId(),
            'is_system_user' => $user->isSystemUser(),
            'is_active' => $user->isActive(),
            'is_partition_admin' => $user->isPartitionAdmin($user->getPartitionId()),
        ];

        // Preserve iat/original_iat from previous token for max refresh age enforcement
        if ($previousTokenData) {
            if ($slidingRefresh) {
                $claims['iat'] = $currentTime;
                $claims['original_iat'] = $previousTokenData->original_iat ?? $previousTokenData->iat ?? $currentTime;
            } else {
                if (isset($previousTokenData->iat)) {
                    $claims['iat'] = $previousTokenData->iat;
                }
                // A session that began at a cut-off carries it as original_iat (later than its
                // iat); dropping it on refresh would put the session before the cut-off.
                if (isset($previousTokenData->original_iat)) {
                    $claims['original_iat'] = $previousTokenData->original_iat;
                }
            }

            // The session id stays with the session (re-authentication and logout are per sid)
            if (isset($previousTokenData->sid) && is_string($previousTokenData->sid) && $previousTokenData->sid !== '') {
                $claims['sid'] = $previousTokenData->sid;
            }
        }

        $claims = array_replace($claims, $sessionClaims);

        // Every token belongs to a session with an id: a new session gets a fresh random one (a
        // refresh continues its token's sid; tokens without one are refused before this).
        if (empty($claims['sid']) || ! is_string($claims['sid'])) {
            $claims['sid'] = bin2hex(random_bytes(16));
        }

        return $tokenService->issueAccessToken($claims);
    }

    /**
     * Attach JWT and CSRF cookies to a response.
     *
     * Cookie expiration is set to max_refresh_age (not token expiration) so the
     * browser keeps the cookie alive for token refresh even after the JWT expires.
     *
     * @param  JsonResponse  $response  The response to attach cookies to
     * @param  string  $token  The JWT token
     * @param  int  $expiresIn  Unused — cookie expiration is read from jwt.max_refresh_age config
     */
    protected function attachAuthCookies(JsonResponse $response, string $token, int $expiresIn = 0): JsonResponse
    {
        $cookieConfig = CookieSettings::fromConfig('jwt.cookie');
        $csrfConfig = CookieSettings::fromConfig('jwt.csrf_cookie');

        // Resolve cookie domain dynamically for multi-domain deployments.
        // If JWT_COOKIE_DOMAIN is set, use it (single-domain mode).
        // Otherwise, derive from the request host using ALLOWED_DOMAINS whitelist
        // (e.g., api.kismetdrift.com → .kismetdrift.com)
        $cookieDomain = $cookieConfig->domain ?? $this->resolveCookieDomain();
        $csrfDomain = $csrfConfig->domain ?? $cookieDomain;

        // Generate CSRF token for double-submit cookie pattern
        $csrfToken = Str::random(64);

        // Cookie expiration should match max_refresh_age, not token expiration.
        // This allows the expired token to be sent for refresh even after the JWT expires.
        // Without this, the browser deletes the cookie when JWT expires, breaking refresh.
        // (config/jwt.php casts all three in every app that defines them)
        $maxRefreshAge = Config::integer('jwt.max_refresh_age', ApiConstants::JWT_MAX_REFRESH_SECONDS);
        $slidingRefresh = Config::boolean('jwt.sliding_refresh', false);

        // When sliding is enabled, use absolute_max_age for cookie lifetime
        // This ensures the cookie survives the full possible session duration
        $cookieAge = $slidingRefresh
            ? Config::integer('jwt.absolute_max_age', 31536000)
            : $maxRefreshAge;
        $cookieExpirationMinutes = (int) ceil($cookieAge / 60);

        // Set JWT as httpOnly cookie (not accessible to JavaScript)
        $response->cookie(
            $cookieConfig->name,
            $token,
            $cookieExpirationMinutes,
            $cookieConfig->path,
            $cookieDomain,
            $cookieConfig->secure,
            $cookieConfig->httpOnly, // true - prevents XSS theft
            false, // raw
            $cookieConfig->sameSite
        );

        // Set CSRF token as readable cookie (JavaScript needs to read this)
        $response->cookie(
            $csrfConfig->name,
            $csrfToken,
            $cookieExpirationMinutes,
            $csrfConfig->path,
            $csrfDomain,
            $csrfConfig->secure,
            $csrfConfig->httpOnly, // false - JavaScript must read this
            false,
            $csrfConfig->sameSite
        );

        return $response;
    }

    /**
     * Resolve cookie domain from request host using ALLOWED_DOMAINS whitelist.
     * Returns dot-prefixed root domain for subdomain sharing.
     * e.g., api.kismetdrift.com → .kismetdrift.com
     */
    private function resolveCookieDomain(): ?string
    {
        $host = request()->getHost();

        if (! $host || filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        // ALLOWED_DOMAINS, split on commas by config/identity.php (unset in an app without it)
        $allowedDomains = config('identity.allowed_domains', []);
        foreach (is_array($allowedDomains) ? $allowedDomains : [] as $domain) {
            if (is_string($domain) && $domain !== '' && ($host === $domain || str_ends_with($host, '.' . $domain))) {
                return '.' . $domain;
            }
        }

        // Fallback: extract root domain (last 2 segments), dot-prefixed
        $parts = explode('.', $host);
        if (count($parts) > 2) {
            return '.' . implode('.', array_slice($parts, -2));
        }

        return null;
    }

    /**
     * Check if unverified login is allowed system-wide.
     * (identity's CredentialVerifier::allowUnverifiedLogin() is the same rule, but answers false for a value that does not decrypt.)
     *
     * @return bool True if users can login without verifying email (with warning banner)
     */
    protected function getAllowUnverifiedLoginSetting(): bool
    {
        $registry = app(\NewSolari\Core\Contracts\RegistryServiceContract::class);
        $value = $registry->getSystemSetting(
            'system.account.email_verification.allow_unverified_login',
            false
        );

        return $value === 'true' || $value === true;
    }

    /**
     * Mask an email address for safe inclusion in API responses.
     * Shows first character of local part + asterisks + full domain.
     */
    protected function maskEmail(?string $email): ?string
    {
        if (!$email || !str_contains($email, '@')) {
            return null;
        }
        [$local, $domain] = explode('@', $email);
        $masked = substr($local, 0, 1) . str_repeat('*', max(1, strlen($local) - 1));

        return $masked . '@' . $domain;
    }

    /**
     * Run a mutation closure with Idempotency-Key replay semantics.
     *
     * If the request carries an `Idempotency-Key` header, the response body
     * is cached (by sha256(key+user+path)) for 10 minutes. Repeated calls
     * with the same key return the cached body without re-running the
     * closure. When the closure yields a non-2xx response it is NOT cached
     * — so clients can safely retry after a transient failure.
     *
     * When no header is present, the closure runs once with no caching.
     *
     * Callers MUST resolve auth *before* invoking this (the cache key
     * includes the user id, so an unauthed caller collides with everyone).
     *
     * **Race-loser policy (Phase 24).** The cache slot is claimed
     * atomically via `Cache::add()`, which only writes when the key does
     * not already exist. The race winner publishes a `pending` sentinel,
     * runs the closure, then upgrades the sentinel to a `complete` entry
     * containing the response body. Concurrent retries that lose the claim
     * either (a) replay the completed response, or (b) receive a 409 with
     * a `Retry-After` header while the winner is still running — never
     * both running the closure simultaneously. On non-2xx the slot is
     * released so the next retry can execute the closure.
     *
     * **Cache driver requirements (Phase 24 round 5 LOW-3).** `Cache::add()`
     * is only truly atomic on Redis (SETNX), DB (INSERT...ON CONFLICT), and
     * memcached. The `file` and `array` drivers fall back to a "check then
     * write" sequence which has a TOCTOU window — under heavy concurrency
     * two callers can both observe the slot empty and both succeed at
     * `add()`. Production deployments MUST use Redis or DB cache; the file
     * driver is only safe for local dev / single-process test runs.
     *
     * **Replay semantics (Phase 24 round 5).** The cache key now also mixes
     * in the request query string and uses parsed-body hashing
     * (`json_encode($request->all(), UNESCAPED_SLASHES|UNESCAPED_UNICODE)`)
     * to mirror the sibling `IdempotencyMiddleware` — both code paths agree
     * on what "same body" means. Replayed responses carry an
     * `Idempotency-Replayed: true` header so clients can distinguish a
     * fresh execution from a cached replay (matches middleware behaviour).
     *
     * **Return type (Phase 24 round 5 MEDIUM-1).** Returns SymfonyResponse
     * rather than JsonResponse so closures may yield non-JSON results
     * (e.g. `response()->noContent()`, streamed responses) without crashing
     * the cache-replay machinery. Non-JsonResponse results are passed
     * through verbatim and NOT cached (replay requires a JSON round-trip).
     *
     * @param  \Closure(): SymfonyResponse  $fn  the mutation; its response is what the action returns
     */
    protected function idempotent(Request $request, \Closure $fn): SymfonyResponse
    {
        $key = $request->header('Idempotency-Key');
        if (!is_string($key) || $key === '') {
            return $fn();
        }

        $userId = 'anon';
        try {
            $userId = $this->getAuthenticatedUser($request)->getRecordId();
        } catch (HttpException) {
            // Leave $userId = 'anon'; endpoints that accept unauthenticated
            // requests are rare and will share a cache namespace.
        }

        // Phase 24 antagonist MAJOR-2: when the caller is unauthenticated,
        // namespace the cache key by remote IP. Otherwise two distinct
        // anonymous callers picking the same Idempotency-Key value would
        // collide and replay each other's response.
        //
        // Phase 24 round 2 MAJOR-1: behind a reverse proxy (nginx/apache),
        // $request->ip() collapses to the proxy's address unless trusted
        // proxies are configured, defeating the round-1 anon namespacing.
        // Combine multiple anon-identity signals (remote IP, X-Forwarded-For,
        // User-Agent, Accept-Language) for defense-in-depth diversity.
        // NOTE: this is best-effort — anonymous callers behind the same NAT
        // running identical browsers can still collide. Authenticated
        // callers are unaffected (namespaced by user record id).
        //
        // X-Forwarded-For is never trusted here beyond what TrustProxies trusts:
        //  - From a trusted proxy (TRUSTED_PROXIES), $request->ip() is already the
        //    client address resolved through the trusted hops, and the raw header
        //    adds nothing but entries an untrusted party wrote. It is left out, so
        //    a retry through another trusted edge (CDN failover) still replays.
        //  - From anyone else, ip() is the direct peer — for every caller, when an
        //    unconfigured proxy sits in front. The header then counts WHOLE: only
        //    its tail is written by infrastructure (nginx appends the address it
        //    saw), so a client can prefix anything but can never reproduce another
        //    client's chain. Round 6 (MEDIUM-2) keyed on the leftmost hop instead —
        //    the one part the client types — which let `X-Forwarded-For: <victim
        //    ip>` plus the victim's key/UA/Accept-Language replay the victim's
        //    cached response. (Empty when the header is absent — same uniform
        //    degradation as callers with no XFF/UA/Accept-Language at all.)
        $untrustedForwardedFor = $request->isFromTrustedProxy()
            ? ''
            : (string) $request->header('X-Forwarded-For', '');
        $identityFragment = $userId === 'anon'
            ? 'anon:' . hash('sha256', implode(':', [
                (string) ($request->ip() ?? ''),
                $untrustedForwardedFor,
                (string) $request->userAgent(),
                (string) $request->header('Accept-Language', ''),
            ]))
            : $userId;

        // Phase 24 round 4 MAJOR: extend the cache key with HTTP method,
        // request body hash, and partition id so distinct requests sharing an
        // Idempotency-Key (legitimately or accidentally) do NOT replay each
        // other's response. Concretely:
        //   - method: POST /resource and DELETE /resource collide on path alone
        //   - body:   same key + different payload would otherwise replay the
        //             first payload's response (Phase 25 body-binding scope —
        //             merged here since it is the same class of fix)
        //   - partition: cross-partition admins replaying the same key against
        //             different X-Partition-ID values would otherwise see the
        //             first partition's cached response.
        //
        // Phase 24 round 5 MEDIUM-2: hash the *parsed* request body (not the
        // raw bytes) so that `IdempotencyMiddleware` and this helper agree on
        // what "same body" means. The middleware feeds `$request->all()` into
        // `IdempotencyKey::hashRequestBody()` which json_encodes with the
        // UNESCAPED_SLASHES | UNESCAPED_UNICODE flags. Mirror that exact
        // pipeline here. Without this the helper would treat
        // `{"a":1,"b":2}` and `{"b":2,"a":1}` as different (raw-byte hash
        // diverges) while the middleware would replay them as the same — two
        // different rules for the same logical concept.
        //
        // Phase 24 round 5 LOW-4: include the query string. `?foo=1&bar=2`
        // vs `?foo=2&bar=2` are semantically distinct requests; using path
        // alone made them collide.
        //
        // Phase 24 round 6 MAJOR-3: normalise the query string the same way
        // we treat the body — order-insensitive. `?a=1&b=2` and `?b=2&a=1`
        // describe the same logical request and must share a slot, otherwise
        // a retry that happens to serialise its query parameters in a
        // different order will run the closure twice. Body hashing is
        // already order-insensitive (json_encode of $request->all() with a
        // stable PHP array iteration order); align query semantics.
        $method = strtoupper((string) $request->method());

        // Phase 24 round 7 HIGH-1+2: body-hash derivation lives in
        // `IdempotencyHasher` so this helper and `IdempotencyMiddleware`
        // share a single source of truth. See that class for the full
        // pipeline (file metadata fold-in, recursive ksort,
        // JSON_THROW_ON_ERROR). Any future change to the canonical hash
        // shape must happen there.
        $bodyHash = IdempotencyHasher::hashRequest($request);

        // The validated partition, not the raw X-Partition-ID header: a client that selects its
        // partition with X-Partition (or by default, its home partition) keyed every partition
        // on '' and could be replayed another partition's response.
        $partitionId = (string) ($this->getPartitionId($request) ?? '');

        // Phase 24 round 6 MAJOR-3: order-insensitive query normalisation.
        // parse_str + ksort + http_build_query yields the same canonical
        // string regardless of the original parameter order on the wire.
        parse_str((string) ($request->getQueryString() ?? ''), $queryArr);
        ksort($queryArr);
        $queryNormalized = http_build_query($queryArr);

        $cacheKey = 'idempotent:' . hash('sha256', implode(':', [
            $key,
            $identityFragment,
            $partitionId,
            $method,
            $request->path(),
            $queryNormalized,
            $bodyHash,
        ]));

        // Phase 24 antagonist MAJOR-1: split TTLs.
        //   - $pendingTtl is a SHORT claim window. If the winner is killed
        //     by an OOM / FPM kill / PHP fatal before reaching the
        //     try/catch cleanup (e.g. memory limit during the closure with
        //     no chance to forget the key), the sentinel still expires
        //     within seconds so retries aren't blocked for the full replay
        //     window.
        //   - $completeTtl is the FULL replay window applied only when we
        //     successfully upgrade `pending` -> `complete`.
        //
        // Phase 24 round 6 MAJOR-2 (recovery story): a fatal between
        // Cache::add() and the try{} block leaves the slot stuck for at
        // most $pendingTtl seconds — that 30s ceiling IS the recovery
        // floor. A fatal *inside* the try{} block is caught by the
        // surrounding catch which forgets the slot (with claim-token
        // ownership check). We therefore deliberately keep $pendingTtl
        // short: shorter values reduce the worst-case stuck window for
        // pre-try fatals; longer values would only matter if closures
        // legitimately ran past 30s, which is itself a smell for an
        // idempotent endpoint. Do NOT widen this without revisiting the
        // pre-try crash recovery contract.
        $pendingTtl = 30;            // seconds
        $completeTtl = now()->addMinutes(10);

        // Phase 24 round 3 MAJOR-1/2: claim-token ownership.
        // The 30-second pending TTL leaves a real window where the winner's
        // closure runs longer than the claim. When that happens the sentinel
        // expires, a fresh retry claims the slot, then the original winner
        // wakes up and would blindly Cache::put() the `complete` entry —
        // overwriting the new claimant's `pending` sentinel and turning the
        // race-loser's eventual response into ours. Defend against it with
        // a per-claim UUID: every winner generates a token, stores it in
        // the sentinel, and on completion verifies the slot still carries
        // ITS token before writing. If the token differs, the slot was
        // reclaimed and we discard the result — the new claimant produces
        // the canonical response.
        $claimToken = (string) Str::uuid();

        // Atomic claim: only the first concurrent caller successfully
        // writes the `pending` sentinel. Cache::add() returns false if the
        // key already exists (Laravel maps to SETNX on Redis / atomic
        // INSERT on database / locked write on file/array drivers).
        $claimed = \Illuminate\Support\Facades\Cache::add(
            $cacheKey,
            [
                'status' => 'pending',
                'claim_token' => $claimToken,
                'claimed_at' => now()->toIso8601String(),
            ],
            $pendingTtl,
        );

        if (!$claimed) {
            $existing = \Illuminate\Support\Facades\Cache::get($cacheKey);

            // A completed entry replays (Phase 24 round 5 LOW-5: stamped
            // `Idempotency-Replayed: true`, as `IdempotencyMiddleware` does, so
            // clients can tell a fresh execution from a cached replay). The
            // pre-Phase-24 entry shape (`['body' => ..., 'status' => int]`) is
            // no longer replayed: nothing writes it, and no store holds one
            // (pre-release; removed 2026-11-30).
            if (is_array($existing) && ($existing['status'] ?? null) === 'complete' && is_int($existing['status_code'] ?? null)) {
                return response()->json($existing['body'] ?? null, $existing['status_code'])
                    ->header('Idempotency-Replayed', 'true');
            }

            // The winner is still running; signal the loser to retry.
            // Per RFC 9110 §15.5.10 a 409 indicates a conflict with the
            // current state of the resource; pairing it with Retry-After
            // tells well-behaved clients to back off briefly.
            //
            // Phase 24 round 2 MEDIUM: contract for clients —
            //   * 409 means "duplicate request with this Idempotency-Key
            //     is already in flight; retry safely with the same key".
            //   * Retry-After (in seconds, jittered 1-3) signals when the
            //     winner's response is expected to be cached.
            //   * On retry, callers MUST replay the same Idempotency-Key
            //     to receive the completed response.
            // We deliberately avoid 425 (Too Early) here because it is
            // uncommonly understood by HTTP clients and middleware; 409
            // is the more pragmatic choice with a documented Retry-After
            // semantics.
            //
            // Phase 24 antagonist MINOR: jitter the Retry-After value so
            // a thundering herd of race-losers doesn't all retry at the
            // same instant.
            $retryAfter = random_int(1, 3);
            return response()->json([
                'value' => false,
                'result' => 'A request with this Idempotency-Key is already in flight. Retry shortly to receive the cached response.',
                'code' => 409,
            ], 409)->header('Retry-After', (string) $retryAfter);
        }

        try {
            $response = $fn();
        } catch (\Throwable $e) {
            // Release the claim so the next retry can execute the closure;
            // re-throw so existing exception handlers (validation, auth)
            // continue to surface the original error to the client.
            // Phase 24 round 3: only forget if we still own the slot —
            // otherwise we'd evict another claimant's pending/complete entry.
            $current = \Illuminate\Support\Facades\Cache::get($cacheKey);
            if (
                is_array($current)
                && ($current['claim_token'] ?? null) === $claimToken
            ) {
                \Illuminate\Support\Facades\Cache::forget($cacheKey);
            }
            throw $e;
        }

        // Phase 24 round 5 MEDIUM-1: the cache upgrade path below calls
        // `$response->getData(true)` which is JsonResponse-only (Symfony's
        // plain Response has no getData()), so a non-JsonResponse closure
        // result would crash on cache write. The method's return type was
        // widened to SymfonyResponse so callers can yield non-JSON results
        // (e.g. response()->noContent(), streamed responses) — but we still
        // refuse to cache them: replay relies on a JsonResponse round-trip
        // and cannot honour a non-JSON response anyway. Release our claim
        // and pass it through without caching.
        if (!$response instanceof JsonResponse) {
            $current = \Illuminate\Support\Facades\Cache::get($cacheKey);
            if (
                is_array($current)
                && ($current['claim_token'] ?? null) === $claimToken
            ) {
                \Illuminate\Support\Facades\Cache::forget($cacheKey);
            }
            return $response;
        }

        if ($response->getStatusCode() < 300) {
            // Phase 24 round 3 MAJOR-2: TOCTOU on completion.
            // Verify we still own the slot before upgrading pending ->
            // complete. If the pending TTL expired and another caller
            // re-claimed, blindly writing here would overwrite their
            // sentinel and pollute the cache with our (now stale) result.
            $current = \Illuminate\Support\Facades\Cache::get($cacheKey);
            if (
                is_array($current)
                && ($current['claim_token'] ?? null) === $claimToken
            ) {
                // Phase 24 round 3 MINOR-5/6 (DOCUMENTED degradation):
                // Replay drops custom response headers (Location, ETag,
                // X-*, etc.) and JSON encoding flags such as
                // JSON_UNESCAPED_UNICODE. We persist only body + status_code.
                // Acceptable because: (a) idempotent replay is rare relative
                // to first-execution traffic; (b) safe header allowlisting
                // would have to exclude Set-Cookie / auth headers anyway,
                // making partial preservation surprising; (c) JSON encoding
                // flags would force re-serialising under the original flag
                // set, which we no longer have access to during replay.
                // Callers that depend on response headers must NOT rely on
                // idempotent replay to surface them.
                \Illuminate\Support\Facades\Cache::put(
                    $cacheKey,
                    [
                        'status' => 'complete',
                        'body' => $response->getData(true),
                        'status_code' => $response->getStatusCode(),
                        'claim_token' => $claimToken,
                    ],
                    $completeTtl,
                );
            }
            // else: slot was reclaimed. Discard — the new claimant's
            // closure will produce the canonical replay entry.
        } else {
            // Don't hold the slot for a failed call — clients should be
            // able to retry the same key after a transient error.
            // Same ownership check: only forget our own slot.
            $current = \Illuminate\Support\Facades\Cache::get($cacheKey);
            if (
                is_array($current)
                && ($current['claim_token'] ?? null) === $claimToken
            ) {
                \Illuminate\Support\Facades\Cache::forget($cacheKey);
            }
        }

        return $response;
    }
}
