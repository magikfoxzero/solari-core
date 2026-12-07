<?php

namespace NewSolari\Core\Security;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\PartitionConflictException;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\IdentityModels;
use NewSolari\Core\Support\Json;
use NewSolari\Core\Support\MalformedDataException;
use Closure;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class AuthenticationMiddleware implements \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests
{
    /**
     * Failed bearer-token validations per client IP, within TOKEN_FAILURE_WINDOW seconds, after
     * which further failures are answered 429 instead of 401. See rejectBearerToken().
     */
    private const TOKEN_FAILURE_LIMIT = 100;

    private const TOKEN_FAILURE_WINDOW = 300;

    /**
     * Why validateBearerToken() refused a token, for the ones that count toward the limit: the
     * token is not one our issuer signed (malformed, wrong algorithm, bad signature, unknown
     * key). A correctly signed token that is expired, revoked, before the session cut-off or
     * for a missing user never counts — that is the normal life of a session, and the SPA's
     * remedy (refresh on 401, never on 429) must keep working.
     */
    private const COUNTED_TOKEN_FAILURES = ['format', 'signature', 'invalid'];

    /**
     * Request attribute naming the credential that authenticated the request: 'jwt' or
     * 'ws_token'. A controller that accepts more than one (the websocket service's
     * BroadcastAuthController) must know which one it was — a request carrying a WS token AND an
     * unchecked Authorization header used to be treated as JWT-authenticated.
     *
     * There is no other credential. The header-credential login (X-API-Key = username,
     * X-Secret-Key = password on any request, behind SECURITY_HEADER_CREDENTIALS_ENABLED) was
     * removed on 2026-11-29: off by default, enabled in no environment, and a password on every
     * request is a poor pattern; those headers now authenticate nothing.
     */
    public const AUTH_METHOD_ATTRIBUTE = 'authenticated_via';

    /** Request attribute with the verified claims of the JWT that authenticated the request. */
    public const CLAIMS_ATTRIBUTE = 'authenticated_token_claims';

    /**
     * The refusal's stable code while the account must change its password
     * (identity_users.password_change_required): the 403 body carries `password_change_required:
     * true`, which the SPA reads to show the change form (as it reads `reauth_required`).
     */
    public const PASSWORD_CHANGE_REQUIRED = 'password_change_required';

    /** Why the last validateBearerToken() call returned null (a key of the reasons above). */
    private ?string $tokenFailure = null;

    /**
     * Claims of the token the last successful validateBearerToken() call accepted.
     *
     * @var array<string, mixed>|null
     */
    private ?array $validatedClaims = null;

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Check if this is a public route that doesn't require authentication
        if ($this->isPublicRoute($request)) {
            return $next($request);
        }

        // One partition per request, refused before any branch below — or any controller — reads
        // a partition header. This middleware validated X-Partition first while controllers read
        // X-Partition-ID, so a user's own partition in one and another tenant's in the other
        // passed the access check and wrote into the other tenant. See PartitionContext.
        try {
            $headerPartitionId = PartitionContext::fromHeaders($request);
        } catch (PartitionConflictException $e) {
            Log::warning('Authentication refused: the request names more than one partition', [
                'partition_ids' => $e->partitionIds,
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);

            return $this->fail('Conflicting partition headers: X-Partition-ID and X-Partition must name the same partition', 400);
        }

        // FE-CRIT-002: Validate WS token for broadcasting/auth endpoint within middleware
        if ($request->is('api/broadcasting/auth') && $request->header('X-WS-Token')) {
            $response = $this->authenticateWsToken($request, $next, (string) $request->header('X-WS-Token'));
            if ($response !== null) {
                return $response;
            }
            // Invalid/expired WS token — fall through to normal JWT auth or reject
        }

        // Check if user was already authenticated via TestAuthenticationMiddleware
        // This only happens in testing environment with proper configuration (an attribute that
        // is not an identity user authenticates nothing: the checks below run)
        $authenticatedUser = $request->attributes->get('authenticated_user');
        if ($authenticatedUser instanceof IdentityUserContract) {
            // User is already authenticated via test helper
            $partitionId = PartitionContext::validated($request) ?? $headerPartitionId;

            // If partition_id is not set in request, use the user's default partition
            // BUT only for non-system users. System admins must explicitly choose a partition context.
            $home = $authenticatedUser->getPartitionId();
            if (($partitionId === null || $partitionId === '') && $home !== null && $home !== '' && ! $authenticatedUser->isSystemUser()) {
                $request->attributes->set(PartitionContext::ATTRIBUTE, $home);
            }

            // the must-change-password refusal holds here too, so feature tests see what
            // production does (the other authorize() rules are not applied on this path)
            if ($refusal = $this->refuseUntilPasswordChanged($request, $authenticatedUser)) {
                return $refusal;
            }

            return $next($request);
        }

        // Check for rate limiting on authentication endpoints (atomic check + increment)
        if ($this->isAuthenticationEndpoint($request)) {
            if ($this->checkAndIncrementRateLimit($request)) {
                return $this->fail('Authentication failed: Too many attempts. Please try again later.', 429)
                    ->header('Retry-After', '60');
            }
        }

        // FE-CRIT-001: Check for JWT token in Bearer header first, then httpOnly cookie.
        // Bearer takes priority because Android WebView can retain stale httpOnly cookies
        // after logout/re-login, even when withCredentials=false is set. The Bearer token
        // is always the intentionally-provided token from the client.
        // Security note: On web, no Bearer header is sent (tokens live in httpOnly cookies).
        // CSRF protection is unaffected — it checks cookie presence, not auth method.
        $cookieName = Config::string('jwt.cookie.name', 'solari_access_token');
        $jwtToken = $request->bearerToken() ?? $request->cookie($cookieName);

        if (! empty($jwtToken) && is_string($jwtToken)) {
            return $this->authenticateBearer($request, $next, $jwtToken, $headerPartitionId);
        }

        // Increment failed attempt counter for rate limiting
        if ($this->isAuthenticationEndpoint($request)) {
            $this->incrementAuthAttempts($request);
        }

        return $this->fail('Authentication failed: Invalid credentials', 401);
    }

    /**
     * JWT (bearer header or httpOnly cookie).
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    private function authenticateBearer(Request $request, Closure $next, string $jwtToken, ?string $headerPartitionId): Response
    {
        // Check if this is a passkey registration endpoint that accepts limited-purpose tokens
        $allowPurposeTokens = $this->isPasskeyRegistrationEndpoint($request);

        // validateBearerToken() resets tokenFailure and validatedClaims first
        $user = $this->validateBearerToken($jwtToken, $allowPurposeTokens);

        if (! $user) {
            return $this->rejectBearerToken($request);
        }

        $request->attributes->set(self::AUTH_METHOD_ATTRIBUTE, 'jwt');
        if ($this->validatedClaims !== null) {
            $request->attributes->set(self::CLAIMS_ATTRIBUTE, (object) $this->validatedClaims);
        }

        return $this->authorize($request, $next, $user, $headerPartitionId);
    }

    /**
     * Refuse a bearer token, counting it toward the per-IP limit when it was not signed by our
     * issuer (COUNTED_TOKEN_FAILURES).
     *
     * The limit used to be dead code: validateBearerToken() swallows every exception and
     * returns null, so the catch that incremented the counter never ran. It was also checked
     * BEFORE validation and refused every token from an IP over the limit — valid ones too —
     * which, revived as written, would let one client lock out everyone sharing its IP (a NAT,
     * or every user at once behind a proxy that is not in TRUSTED_PROXIES). So the token is
     * validated first: a valid token is never refused, and only the IP's failing requests get
     * 429 once it is over the limit.
     */
    private function rejectBearerToken(Request $request): Response
    {
        if (in_array($this->tokenFailure, self::COUNTED_TOKEN_FAILURES, true)) {
            $attempts = $this->incrementTokenValidationAttempts($request);

            if ($attempts > self::TOKEN_FAILURE_LIMIT) {
                Log::warning('Token validation rate limit exceeded', [
                    'ip' => $request->ip(),
                    'attempts' => $attempts,
                    'path' => $request->path(),
                ]);

                return $this->fail('Authentication failed: Too many invalid token attempts. Please try again later.', 429)
                    ->header('Retry-After', '60');
            }
        }

        return $this->fail('Authentication failed: Invalid token', 401);
    }

    /**
     * The checks every JWT-authenticated request gets once its user is known: active account,
     * the one partition it works in, and partition ids in the query string or body.
     *
     * Protected for the identity service's own middleware (App\Http\Middleware\
     * AuthenticationMiddleware), which validates the token its way and then applies exactly these
     * rules: it had none of them, and production's auth vhost reaches its copy of the identity
     * routes (verification/smt m10 / m11).
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    protected function authorize(Request $request, Closure $next, IdentityUserContract $user, ?string $headerPartitionId): Response
    {
        // Check if user is active
        if (! $user->isActive()) {
            return $this->fail('Authentication failed: Account is inactive', 403);
        }

        // If partition_id is not provided in header, use the user's default partition
        // BUT only for non-system users. System admins must explicitly choose a partition context.
        // A header that is present is a partition id, whatever its value: empty() and `if
        // ($partitionId)` took '0' for "none", so a system user's X-Partition-ID: 0 skipped the
        // lookup below while PartitionContext::current() returned the unvalidated '0' (m4).
        $partitionId = $headerPartitionId;
        if (($partitionId === null || $partitionId === '') && $user->getPartitionId() && ! $user->isSystemUser()) {
            $partitionId = $user->getPartitionId();
        }

        if ($partitionId !== null && $partitionId !== '') {
            $partition = IdentityModels::partition()::find($partitionId);

            if (! $partition) {
                Log::warning('Authentication attempt with invalid partition', [
                    'user_id' => $user->getRecordId(),
                    'invalid_partition_id' => $partitionId,
                    'path' => $request->path(),
                    'ip' => $request->ip(),
                ]);

                return $this->fail('Authentication failed: Invalid partition specified', 401);
            }

            // Check if user has access to this partition (system users have access to all partitions)
            if (! $user->isSystemUser() && $user->getPartitionId() !== $partitionId) {
                Log::warning('Authentication attempt without partition access', [
                    'user_id' => $user->getRecordId(),
                    'partition_id' => $partitionId,
                    'user_partition' => $user->getPartitionId(),
                    'path' => $request->path(),
                    'ip' => $request->ip(),
                ]);

                return $this->fail('Authentication failed: No access to specified partition', 403);
            }

            // A deactivated partition is closed to its users. System users keep access: they
            // manage (and reactivate) partitions.
            if (! $user->isSystemUser() && $this->isDeactivated($partition)) {
                Log::warning('Authentication refused: partition is deactivated', [
                    'user_id' => $user->getRecordId(),
                    'partition_id' => $partitionId,
                    'path' => $request->path(),
                ]);

                return $this->fail('Authentication failed: Partition is inactive', 403);
            }

            // Set the partition in the request using attributes (not merge)
            // to prevent POST body manipulation attacks
            $request->attributes->set(PartitionContext::ATTRIBUTE, $partitionId);
        } elseif ($user->isSystemUser() && ! $this->endsOwnSessionsOnly($request) && ! $this->homePartitionExists($user)) {
            // A system user who selected no partition works in their home partition (PartitionScope,
            // MiniAppBase::getDataQuery() and the plugins fall back to it), looked up here as a
            // selected one is: soft-deleted or missing, it is none to work in. The fallbacks did no
            // lookup, so the user kept working in a deleted partition. 404 'Partition not found', the
            // app's answer for a partition that is gone (partition.home, bottles); a deactivated home
            // stays open to system users, and selecting a partition that exists still works.
            // Logging out always works (OWN_SESSION_ROUTES).
            Log::warning('Authentication refused: the system user\'s home partition is deleted or missing', [
                'user_id' => $user->getRecordId(),
                'partition_id' => $user->getPartitionId(),
                'path' => $request->path(),
            ]);

            return $this->fail('Partition not found', 404);
        }

        if ($refusal = $this->checkRequestPartitionInputs($request, $user, $partitionId)) {
            return $refusal;
        }

        // A password an admin set, or a home move: nothing but the change until it is made
        if ($refusal = $this->refuseUntilPasswordChanged($request, $user)) {
            return $refusal;
        }

        // Hydrate Auth facade so Auth::user() works throughout the request lifecycle
        // (e.g. in PartitionScope's safety-net check for JWT-authenticated requests). The user
        // model is IdentityUser, an Authenticatable; a user the guard cannot hold is refused
        // rather than let through with Auth::user() empty (PartitionScope reads an empty guard
        // as an unauthenticated request).
        if (! $user instanceof \Illuminate\Contracts\Auth\Authenticatable) {
            Log::error('Authentication refused: the user model is not Authenticatable', ['class' => get_class($user)]);

            return $this->fail('Authentication failed: Invalid user', 401);
        }

        // Attach user to request using attributes (not merge)
        // to prevent POST body manipulation attacks
        $request->attributes->set('authenticated_user', $user);

        Auth::setUser($user);

        return $next($request);
    }

    /**
     * SECURITY: a partition_id in the query string or the body must be the request's partition
     * (non-system users). This prevents privilege escalation via parameter injection. Both are
     * checked: $request->input() prefers the body, so checking it alone let a query string name
     * another partition unchecked.
     */
    private function checkRequestPartitionInputs(Request $request, IdentityUserContract $user, ?string $partitionId): ?JsonResponse
    {
        if ($user->isSystemUser()) {
            return null;
        }

        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $inputs = [
            'query' => $request->query->all()['partition_id'] ?? null,
            'body' => $body['partition_id'] ?? null,
        ];

        foreach ($inputs as $source => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            // Differs from the header partition: reject (context confusion attack)
            if ($partitionId !== null && $partitionId !== '' && $value !== $partitionId) {
                Log::warning('Partition ID mismatch between header and request '.$source, [
                    'user_id' => $user->getRecordId(),
                    'header_partition' => $partitionId,
                    $source.'_partition' => $value,
                    'path' => $request->path(),
                    'ip' => $request->ip(),
                ]);

                return $this->fail('Partition ID mismatch between header and request '.$source, 400);
            }

            // No header partition: the parameter must be the user's own partition
            if (($partitionId === null || $partitionId === '') && $user->getPartitionId() !== $value) {
                Log::warning('Attempted partition access via request '.$source.' denied', [
                    'user_id' => $user->getRecordId(),
                    'requested_partition_id' => $value,
                    'user_partition' => $user->getPartitionId(),
                    'path' => $request->path(),
                    'ip' => $request->ip(),
                ]);

                return $this->fail('Access denied: No permission to access specified partition', 403);
            }
        }

        return null;
    }

    /**
     * Short-lived WS token (FE-CRIT-002), minted by the websocket service's
     * WebSocketTokenController: cache "ws_token:<token>" => {user_id, partition_id, created_at}.
     * Returns null to fall through to JWT auth when the token or its user is unknown (expired
     * token, deleted user). Applies the JWT branch's user checks: active account, home
     * partition and its activity, and the session cut-off; a token without a partition is
     * refused for every user. The user is authenticated as on the JWT branch (Auth::setUser()).
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    private function authenticateWsToken(Request $request, Closure $next, string $wsToken): ?Response
    {
        // a record of another shape (another release's, another app's) is an unknown token
        $tokenData = Cache::get("ws_token:{$wsToken}");
        if (! is_array($tokenData) || ! is_string($tokenData['user_id'] ?? null) || $tokenData['user_id'] === '') {
            return null;
        }

        // Minted by a JWT that has since been revoked — by itself (logout, refresh rotation) or
        // its whole session (sid): the ws token died with it. Treated like an unknown token (fall
        // through to JWT auth, which needs a JWT of its own). This branch authenticated such a
        // token from the bare record, and the controller then trusted the identity it set.
        if (TokenRevocation::isTokenRevoked(['jti' => $tokenData['jti'] ?? null, 'sid' => $tokenData['sid'] ?? null])) {
            Log::info('WS token auth: the minting session is revoked', ['user_id' => $tokenData['user_id']]);

            return null;
        }

        // Soft-deleted users are excluded by the model's soft-delete scope.
        $user = IdentityModels::user()::withoutGlobalScope('partition')->where('record_id', $tokenData['user_id'])->first();
        if (! $user instanceof IdentityUserContract) {
            return null;
        }

        if (! $user->isActive()) {
            Log::warning('WS token auth: account is inactive', ['user_id' => $user->getRecordId()]);

            return $this->fail('Authentication failed: Account is inactive', 403);
        }

        // Of a session that began before the user's cut-off (password change/reset, recovery,
        // deactivation, "log out everywhere"): that session has ended. The session start is the
        // minting JWT's (session_started_at, its original_iat) — so a ws token minted by a session
        // that began AT a cut-off (re-issued after a password change) is valid even in the
        // change's second — else the mint time. A record without either counts as before.
        $sessionStart = $tokenData['session_started_at'] ?? null;
        $mintedAt = $tokenData['created_at'] ?? $tokenData['iat'] ?? null;
        if (TokenRevocation::isBeforeCutoff(['original_iat' => $sessionStart, 'iat' => $mintedAt], self::storedCutoff($user))) {
            Log::info('WS token auth: token predates the session cut-off', ['user_id' => $user->getRecordId()]);

            return $this->fail('Authentication failed: Session ended', 401);
        }

        $wsPartitionId = $tokenData['partition_id'] ?? null;
        $wsPartitionId = is_string($wsPartitionId) && $wsPartitionId !== '' ? $wsPartitionId : null;

        if (! $user->isSystemUser()) {
            // Validate partition access (parity with JWT auth path). A regular user's token is
            // minted for their home partition (WebSocketTokenController: PartitionContext::current()),
            // so one without a partition is refused too: with no partition attribute,
            // PartitionContext::current() would fall back to the request's unvalidated headers (m4).
            if ($wsPartitionId === null || $user->getPartitionId() !== $wsPartitionId) {
                Log::warning('WS token auth: partition access revoked', [
                    'user_id' => $user->getRecordId(),
                    'partition_id' => $wsPartitionId,
                ]);

                return $this->fail('Authentication failed: Partition access revoked', 403);
            }

            $home = IdentityModels::partition()::find($wsPartitionId);
            if (! $home) {
                return $this->fail('Authentication failed: Invalid partition specified', 401);
            }
            if ($this->isDeactivated($home)) {
                Log::warning('WS token auth: partition is deactivated', [
                    'user_id' => $user->getRecordId(),
                    'partition_id' => $wsPartitionId,
                ]);

                return $this->fail('Authentication failed: Partition is inactive', 403);
            }
        } elseif ($wsPartitionId === null) {
            // A token carries the partition its user worked in at mint time (a system user's
            // selected one, else their home: WebSocketTokenController). A system user's token
            // without one ran with no partition and, without an Auth user, unscoped
            // (verification/smt m10): refused.
            Log::warning('WS token auth: a system user\'s token without a partition', ['user_id' => $user->getRecordId()]);

            return $this->fail('Authentication failed: Token has no partition', 403);
        }

        // As on the JWT branch: an account that must change its password subscribes to nothing
        if ($refusal = $this->refuseUntilPasswordChanged($request, $user)) {
            return $refusal;
        }

        // Authenticated as on the JWT branch (authorize()): PartitionScope reads Auth::user(), and
        // an empty guard is an unauthenticated request to it. A user the guard cannot hold is refused.
        if (! $user instanceof \Illuminate\Contracts\Auth\Authenticatable) {
            Log::error('WS token auth: the user model is not Authenticatable', ['class' => get_class($user)]);

            return $this->fail('Authentication failed: Invalid user', 401);
        }

        $request->attributes->set('authenticated_user', $user);
        $request->attributes->set('partition_id', $wsPartitionId);
        $request->attributes->set(self::AUTH_METHOD_ATTRIBUTE, 'ws_token');
        Auth::setUser($user);

        return $next($request);
    }

    /**
     * The user's session cut-off as stored (identity_users.tokens_valid_after: a datetime the
     * model casts, or the column's text / epoch), for TokenRevocation::isBeforeCutoff(). Not on
     * IdentityUserContract (only the Eloquent user has the column); anything else - no such
     * column, another type - cuts nothing off, as `$user->tokens_valid_after ?? null` read it.
     */
    private static function storedCutoff(IdentityUserContract $user): \DateTimeInterface|int|string|null
    {
        $cutoff = $user instanceof \Illuminate\Database\Eloquent\Model ? $user->getAttribute('tokens_valid_after') : null;

        return $cutoff instanceof \DateTimeInterface || is_int($cutoff) || is_string($cutoff) ? $cutoff : null;
    }

    /**
     * The routes that only end the caller's own sessions and read no partition data: logging out
     * must always work, so a system user whose home partition is gone is not refused on them
     * (authorize()). Exact paths, POST only. /api/auth/logout is not behind auth.api today (its
     * controller checks the token itself, so an expired one can still be revoked); it is listed so
     * that stays true if it ever is. There is no other user-facing token revocation route.
     */
    private const OWN_SESSION_ROUTES = ['api/auth/logout', 'api/auth/logout-everywhere'];

    private function endsOwnSessionsOnly(Request $request): bool
    {
        return $request->isMethod('POST') && in_array($request->path(), self::OWN_SESSION_ROUTES, true);
    }

    /**
     * What a user whose password must be changed may still do: read their own account (the SPA
     * shows the change form from it) and end their own sessions - besides the change itself (the
     * password route with the caller's own id, isPasswordChangeRoute()). Exact method and path.
     */
    private const PASSWORD_CHANGE_ROUTES = [
        'GET api/auth/me',
        'POST api/auth/logout',
        'POST api/auth/logout-everywhere',
    ];

    /**
     * Must change password: while the user's identity_users.password_change_required is set (an
     * admin set their password, or their home partition was moved), every route but the change and
     * PASSWORD_CHANGE_ROUTES refuses, 403 with PASSWORD_CHANGE_REQUIRED. Every app authenticates
     * here, and the flag is read from the user's row like is_active and the session cut-off, so no
     * token - issued before the flag was set or while it is - gets past it. Cleared by the account's
     * own change or a reset (IdentityController). verification/tla/iam InvMustChange.
     */
    protected function refuseUntilPasswordChanged(Request $request, IdentityUserContract $user): ?JsonResponse
    {
        if (! self::mustChangePassword($user) || $this->isPasswordChangeRoute($request, $user)) {
            return null;
        }

        Log::info('Request refused: the account must change its password first', [
            'user_id' => $user->getRecordId(),
            'path' => $request->path(),
        ]);

        return response()->json([
            'value' => false,
            'result' => 'Password change required: please change your password to continue',
            'code' => 403,
            self::PASSWORD_CHANGE_REQUIRED => true,
        ], 403);
    }

    /**
     * The flag as stored (the identity model casts it to bool; the raw column reads 1). Not on
     * IdentityUserContract (only the Eloquent user has the column), like storedCutoff(); any other
     * user object has no flag.
     */
    private static function mustChangePassword(IdentityUserContract $user): bool
    {
        $flag = $user instanceof \Illuminate\Database\Eloquent\Model ? $user->getAttribute('password_change_required') : null;

        return $flag === true || $flag === 1 || $flag === '1';
    }

    /**
     * A route a user whose password must be changed may use: PASSWORD_CHANGE_ROUTES, or the change
     * itself - POST api/users/{id}/password with the caller's own id. Another user's id is an
     * admin setting someone else's password, refused like every other route.
     */
    private function isPasswordChangeRoute(Request $request, IdentityUserContract $user): bool
    {
        $path = $request->path();
        if (in_array($request->getMethod().' '.$path, self::PASSWORD_CHANGE_ROUTES, true)) {
            return true;
        }

        return $request->isMethod('POST') && $path === 'api/users/'.$user->getRecordId().'/password';
    }

    /** The user's home partition is one find() returns: set, not soft-deleted, not missing. */
    private function homePartitionExists(IdentityUserContract $user): bool
    {
        $home = $user->getPartitionId();

        return $home !== null && $home !== '' && IdentityModels::partition()::find($home) !== null;
    }

    /**
     * A partition whose is_active is explicitly false. (Null — no such column — is not.)
     */
    private function isDeactivated(object $partition): bool
    {
        $active = $partition->is_active ?? null;

        return $active !== null && ! $active;
    }

    private function fail(string $message, int $code): JsonResponse
    {
        return response()->json([
            'value' => false,
            'result' => $message,
            'code' => $code,
        ], $code);
    }

    /**
     * Check if the request is for a public route that doesn't require authentication.
     */
    private function isPublicRoute(Request $request): bool
    {
        $publicRoutes = Config::array('auth.public_routes', [
            '/api/system/status',
            '/api/system/health',
            '/api/auth/login',
            '/api/auth/refresh',
        ]);

        foreach ($publicRoutes as $route) {
            // route patterns are strings; anything else in the list names no route
            if (is_string($route) && $request->is(ltrim($route, '/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the request is for an authentication endpoint.
     */
    private function isAuthenticationEndpoint(Request $request): bool
    {
        $authEndpoints = [
            '/api/auth/login',
            '/api/auth/refresh',
        ];

        foreach ($authEndpoints as $endpoint) {
            if ($request->is($endpoint)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if rate limit exceeded and increment counter atomically.
     * Returns true if rate limit exceeded, false otherwise.
     *
     * @return bool True if rate limit exceeded
     */
    private function checkAndIncrementRateLimit(Request $request): bool
    {
        $rateLimitKey = 'auth_attempts_'.$request->ip();
        $maxAttempts = 5;

        // Set TTL atomically on first creation, then increment
        // Using Cache::add (no-op if key exists) avoids the race where
        // Cache::put after increment resets concurrent increments to 1
        Cache::add($rateLimitKey, 0, 60);
        $attempts = Cache::increment($rateLimitKey);

        if ($attempts > $maxAttempts) {
            Log::warning('Rate limit exceeded for authentication', [
                'ip' => $request->ip(),
                'attempts' => $attempts,
                'path' => $request->path(),
                'timestamp' => now()->toDateTimeString(),
            ]);

            return true;
        }

        return false;
    }

    /**
     * Log failed authentication attempt (for auditing without incrementing counter).
     */
    private function logFailedAuthAttempt(Request $request): void
    {
        $rateLimitKey = 'auth_attempts_'.$request->ip();
        $attempts = Cache::get($rateLimitKey, 0);

        Log::warning('Failed authentication attempt', [
            'ip' => $request->ip(),
            'attempts' => $attempts,
            'path' => $request->path(),
            'timestamp' => now()->toDateTimeString(),
        ]);
    }

    /**
     * @deprecated Use checkAndIncrementRateLimit() instead
     * Increment the authentication attempt counter for rate limiting.
     */
    private function incrementAuthAttempts(Request $request): void
    {
        // For backward compatibility, just log - rate limiting is now handled atomically
        $this->logFailedAuthAttempt($request);
    }

    /**
     * Count one failed token validation for the client IP; returns the count in the window.
     */
    private function incrementTokenValidationAttempts(Request $request): int
    {
        $rateLimitKey = 'token_validation_'.$request->ip();

        // Ensure key exists with TTL, then atomically increment
        Cache::add($rateLimitKey, 0, self::TOKEN_FAILURE_WINDOW);
        $attempts = (int) Cache::increment($rateLimitKey);

        Log::warning('Token validation attempt failed', [
            'ip' => $request->ip(),
            'reason' => $this->tokenFailure,
            'attempts' => $attempts,
            'max_attempts' => self::TOKEN_FAILURE_LIMIT,
            'path' => $request->path(),
        ]);

        return $attempts;
    }

    /**
     * Check if the request is for a passkey registration endpoint.
     * These endpoints accept limited-purpose tokens (recovery, passkey_registration).
     */
    private function isPasskeyRegistrationEndpoint(Request $request): bool
    {
        $passkeyRegistrationPaths = [
            'api/passkeys/register/options',
            'api/passkeys/register/verify',
        ];

        foreach ($passkeyRegistrationPaths as $path) {
            if ($request->is($path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate Bearer token (JWT) and return the authenticated user.
     * RS256-only — all tokens must be RS256 with a kid claim.
     * On null, $this->tokenFailure says why.
     *
     * @param  string  $token  The JWT token to validate
     * @param  bool  $allowPurposeTokens  Whether to allow tokens with a 'purpose' claim
     */
    protected function validateBearerToken(string $token, bool $allowPurposeTokens = false): ?IdentityUserContract
    {
        $this->tokenFailure = null;
        $this->validatedClaims = null;

        try {
            // Check if this is a valid JWT token format (must have at least header.payload.signature)
            if (substr_count($token, '.') !== 2) {
                $this->tokenFailure = 'format';

                return null;
            }

            // Decode the JWT header to verify RS256 + kid
            $header = $this->decodeJwtHeader($token);
            if (! $header) {
                Log::warning('JWT header could not be decoded');
                $this->tokenFailure = 'format';

                return null;
            }

            $alg = $header['alg'] ?? null;
            $kid = $header['kid'] ?? null;

            if ($alg !== 'RS256' || $kid === null) {
                Log::warning('JWT rejected: RS256 with kid required', [
                    'alg' => $alg,
                    'has_kid' => $kid !== null,
                ]);
                $this->tokenFailure = 'format';

                return null;
            }

            return $this->validateOidcToken($token, $allowPurposeTokens);

        } catch (ExpiredException $e) {
            Log::info('JWT token expired');
            $this->tokenFailure = 'expired';

            // Do NOT clean up push subscriptions here. Token expiry is a normal event
            // in the JWT refresh lifecycle — the frontend will refresh via /auth/refresh.
            // Push cleanup is handled by:
            // 1. Explicit logout (IdentityController::logout)
            // 2. Refresh rejection when session truly expires (max_refresh_age exceeded)
            // 3. Scheduled push:cleanup command for crash/uninstall scenarios

            return null;
        } catch (BeforeValidException $e) {
            // nbf/iat ahead of this server's clock: clock skew, not forgery.
            Log::info('JWT not yet valid');
            $this->tokenFailure = 'not_yet_valid';

            return null;
        } catch (SignatureInvalidException $e) {
            Log::warning('JWT signature invalid');
            $this->tokenFailure = 'signature';

            return null;
        } catch (\UnexpectedValueException|\DomainException $e) {
            // Malformed segments, unknown kid, unsupported algorithm.
            Log::warning('JWT rejected', ['error' => $e->getMessage()]);
            $this->tokenFailure = 'invalid';

            return null;
        } catch (\Throwable $e) {
            Log::error('JWT validation failed', ['error' => $e->getMessage()]);
            $this->tokenFailure = 'error';

            return null;
        }
    }

    /**
     * Decode the JWT header without verifying the signature.
     * Used only for algorithm routing — actual validation happens in the specific path.
     *
     * @return array<string, mixed>|null
     */
    private function decodeJwtHeader(string $token): ?array
    {
        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            return null;
        }

        $headerJson = base64_decode(strtr($segments[0], '-_', '+/'), true);
        if ($headerJson === false) {
            return null;
        }

        // a JWT header is a JSON object; anything else is no JWT (the caller refuses the token)
        try {
            return Json::decodeObject($headerJson, DataOrigin::Input);
        } catch (MalformedDataException) {
            return null;
        }
    }

    /**
     * Validate an RS256 token.
     * In microservice mode (identity endpoint configured): validate via JWKS.
     * In monorepo mode: validate via local public key file.
     */
    private function validateOidcToken(string $token, bool $allowPurposeTokens): ?IdentityUserContract
    {
        $endpoint = config('services.identity.endpoint');

        if ($endpoint) {
            // Microservice mode — validate via JWKS (three-tier cache: Redis → disk → HTTP)
            $keys = $this->getJwksKeys();
            if (empty($keys)) {
                Log::error('OIDC: Failed to obtain JWKS keys');
                $this->tokenFailure = 'keys';

                return null;
            }
        } else {
            // Monorepo mode — validate via local public key
            $publicKeyPath = config('jwt.oidc.public_key_path');
            if (! is_string($publicKeyPath) || $publicKeyPath === '' || ! file_exists($publicKeyPath)) {
                Log::error('OIDC public key not found. Generate with: openssl genpkey -algorithm RSA ...', [
                    'path' => $publicKeyPath,
                ]);
                $this->tokenFailure = 'keys';

                return null;
            }
            $publicKey = file_get_contents($publicKeyPath);
            if ($publicKey === false || $publicKey === '') {
                // present but unreadable: no key to verify with, the same refusal as a missing one
                Log::error('OIDC public key could not be read', ['path' => $publicKeyPath]);
                $this->tokenFailure = 'keys';

                return null;
            }
            $keys = new Key($publicKey, 'RS256');
        }

        // Decode and validate the token using the JWKS key set
        // firebase/php-jwt will match the token's kid to the correct key
        // the claims by name (numeric claim names are no token we issue: refused, as
        // validateBearerToken() refuses every exception)
        $decoded = JWT::decode($token, $keys);
        $payload = ArrayShape::asObject(get_object_vars($decoded), DataOrigin::Input, 'token');

        // Verify issuer claim matches configured OIDC issuer
        $expectedIssuer = config('jwt.oidc.issuer');
        if (! isset($payload['iss']) || $payload['iss'] !== $expectedIssuer) {
            Log::warning('OIDC: Issuer mismatch', [
                'expected' => $expectedIssuer,
                'actual' => $payload['iss'] ?? 'missing',
            ]);
            $this->tokenFailure = 'issuer';

            return null;
        }

        // Verify audience (mandatory for OIDC tokens)
        if (!isset($payload['aud']) || $payload['aud'] !== 'solari') {
            Log::warning('OIDC JWT audience missing or mismatched', ['aud' => $payload['aud'] ?? 'missing']);
            $this->tokenFailure = 'audience';

            return null;
        }

        return $this->processValidatedPayload($payload, $allowPurposeTokens);
    }

    /**
     * Process a validated JWT payload.
     * Checks required claims, purpose tokens, revocation, loads the user and applies the
     * user's session cut-off.
     *
     * @param  array<string, mixed>  $payload
     */
    private function processValidatedPayload(array $payload, bool $allowPurposeTokens): ?IdentityUserContract
    {
        // Verify required claims exist
        if (! isset($payload['sub']) || ! isset($payload['exp'])) {
            Log::warning('JWT missing required claims', ['has_sub' => isset($payload['sub']), 'has_exp' => isset($payload['exp'])]);
            $this->tokenFailure = 'claims';

            return null;
        }

        // SECURITY: Reject tokens with a 'purpose' claim for general API access
        // These are limited-purpose tokens (e.g., recovery, passkey_registration) that
        // should only be accepted by specific endpoints (like passkey registration)
        if (isset($payload['purpose'])) {
            // Allow purpose tokens only for specific endpoints (e.g., passkey registration)
            if (! $allowPurposeTokens) {
                Log::warning('JWT with limited purpose rejected for general API access', [
                    'purpose' => $payload['purpose'],
                    'jti' => $payload['jti'] ?? 'unknown',
                ]);
                $this->tokenFailure = 'purpose';

                return null;
            }

            // Validate the purpose is one we accept
            $allowedPurposes = ['recovery', 'passkey_registration'];
            if (! in_array($payload['purpose'], $allowedPurposes, true)) {
                Log::warning('JWT with unknown purpose rejected', [
                    'purpose' => $payload['purpose'],
                    'jti' => $payload['jti'] ?? 'unknown',
                ]);
                $this->tokenFailure = 'purpose';

                return null;
            }

            Log::debug('Limited purpose token accepted for passkey registration', [
                'purpose' => $payload['purpose'],
                'jti' => $payload['jti'] ?? 'unknown',
            ]);
        } elseif (! is_string($payload['sid'] ?? null) || $payload['sid'] === '') {
            // A session token carries its session id (sid): logout, re-authentication and the
            // session's revocation are per sid. One without it is from before session ids existed
            // and is refused (limited-purpose tokens are no session and carry none).
            Log::info('JWT without a session id (sid) refused', ['jti' => $payload['jti'] ?? 'unknown']);
            $this->tokenFailure = 'claims';

            return null;
        }

        // Revoked (logout, rotation, explicit revoke): the token itself (jti) or its whole session
        // (sid — logout; a refresh that raced the logout issued a token of the ended session).
        // TokenRevocation's store is shared by every app; the old Cache::has('jwt_blacklist_<jti>')
        // read this app's own prefixed cache, so a token the identity service revoked kept working
        // everywhere else.
        if (TokenRevocation::isTokenRevoked($payload)) {
            Log::info('JWT token is revoked', ['jti' => $payload['jti']]);
            $this->tokenFailure = 'revoked';

            return null;
        }

        // The user is the token's subject (record ids are unique across all partitions). A
        // 'user_id' claim used to win over 'sub' ("legacy tokens"): no issuer writes one
        // (OidcTokenService::issueAccessToken) and none was ever released, and a claim nothing
        // issues must not pick the user.
        $userId = $payload['sub'];
        if (! is_string($userId) || $userId === '') {
            Log::warning('JWT missing user identifier (user_id or sub)');
            $this->tokenFailure = 'claims';

            return null;
        }

        // Bypass partition scope since auth happens before partition context is established
        $user = IdentityModels::user()::withoutGlobalScope('partition')
            ->where('record_id', $userId)
            ->first();

        if (! $user instanceof IdentityUserContract) {
            $this->tokenFailure = 'user';

            return null;
        }

        // Verify partition access if specified in token (defense-in-depth — outer middleware also checks)
        if (isset($payload['partition_id']) && ! $user->isSystemUser()) {
            if ($user->getPartitionId() !== $payload['partition_id']) {
                $this->tokenFailure = 'user';

                return null;
            }
        }

        // Session cut-off: identity sets identity_users.tokens_valid_after on password
        // change/reset, recovery, deactivation and "log out everywhere"; every token of a session
        // that began before it (original_iat, carried across refreshes) is dead. Null — not set,
        // or the column not there yet — cuts nothing off.
        if (TokenRevocation::isBeforeCutoff($payload, self::storedCutoff($user))) {
            Log::info('JWT predates the user\'s session cut-off', [
                'user_id' => $user->getRecordId(),
                'jti' => $payload['jti'] ?? 'unknown',
            ]);
            $this->tokenFailure = 'cutoff';

            return null;
        }

        $this->validatedClaims = $payload;

        return $user;
    }

    /**
     * Fetch JWKS keys with three-tier caching: Redis → disk → HTTP.
     *
     * @return array<string, Key> Associative array of kid → Key objects
     */
    private function getJwksKeys(): array
    {
        $cacheTtl = Config::integer('jwt.oidc.jwks_cache_ttl', 3600);

        // Tier 1: Redis cache
        $jwksData = Cache::get('oidc_jwks_keys');
        if ($jwksData && is_array($jwksData)) {
            try {
                return JWK::parseKeySet($jwksData, 'RS256');
            } catch (\Exception $e) {
                Log::warning('OIDC: Redis-cached JWKS invalid, falling through', ['error' => $e->getMessage()]);
            }
        }

        // Tier 2: Disk cache with HMAC integrity verification
        $jwksData = $this->loadJwksFromDisk();
        if ($jwksData) {
            try {
                $keys = JWK::parseKeySet($jwksData, 'RS256');
                // Re-populate Redis cache
                Cache::put('oidc_jwks_keys', $jwksData, $cacheTtl);

                return $keys;
            } catch (\Exception $e) {
                Log::warning('OIDC: Disk-cached JWKS invalid, falling through', ['error' => $e->getMessage()]);
            }
        }

        // Tier 3: HTTP fetch from JWKS endpoint
        $jwksData = $this->fetchJwksFromEndpoint();
        if ($jwksData) {
            try {
                $keys = JWK::parseKeySet($jwksData, 'RS256');
                // Populate both caches
                Cache::put('oidc_jwks_keys', $jwksData, $cacheTtl);
                $this->saveJwksToDisk($jwksData);

                return $keys;
            } catch (\Exception $e) {
                Log::error('OIDC: Fetched JWKS invalid', ['error' => $e->getMessage()]);
            }
        }

        return [];
    }

    /**
     * Load JWKS from disk cache with HMAC integrity verification.
     *
     * @return array<string, mixed>|null
     */
    private function loadJwksFromDisk(): ?array
    {
        $path = storage_path('framework/cache/jwks.json');
        if (! file_exists($path)) {
            return null;
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        // {data: <JWKS JSON text>, hmac: <hex>} as saveJwksToDisk() writes it; any other shape is
        // no cache (fetched again)
        $envelope = json_decode($raw, true);
        $data = is_array($envelope) ? ($envelope['data'] ?? null) : null;
        $hmac = is_array($envelope) ? ($envelope['hmac'] ?? null) : null;
        if (! is_string($data) || ! is_string($hmac)) {
            Log::warning('OIDC: Disk JWKS cache missing required fields');

            return null;
        }

        // Verify HMAC integrity using APP_KEY
        $appKey = config('app.key');
        if (! is_string($appKey) || $appKey === '') {
            Log::warning('OIDC: Cannot verify disk JWKS — APP_KEY not set');

            return null;
        }

        $expectedHmac = hash_hmac('sha256', $data, $appKey);
        if (! hash_equals($expectedHmac, $hmac)) {
            Log::warning('OIDC: Disk JWKS cache HMAC verification failed (possible tampering)');
            @unlink($path);

            return null;
        }

        try {
            return Json::decodeObject($data, DataOrigin::Internal);
        } catch (MalformedDataException) {
            return null;
        }
    }

    /**
     * Save JWKS to disk cache with HMAC integrity protection.
     *
     * @param  array<string, mixed>  $jwksData
     */
    private function saveJwksToDisk(array $jwksData): void
    {
        $appKey = config('app.key');
        if (! is_string($appKey) || $appKey === '') {
            return;
        }

        $dataJson = json_encode($jwksData);
        if ($dataJson === false) {
            return; // not encodable: no disk cache, the keys are fetched again next time
        }
        $hmac = hash_hmac('sha256', $dataJson, $appKey);

        $envelope = json_encode([
            'data' => $dataJson,
            'hmac' => $hmac,
            'cached_at' => now()->toIso8601String(),
        ]);

        $dir = storage_path('framework/cache');
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        file_put_contents(storage_path('framework/cache/jwks.json'), $envelope, LOCK_EX);
    }

    /**
     * Fetch JWKS from the identity service's well-known endpoint.
     *
     * @return array<string, mixed>|null
     */
    private function fetchJwksFromEndpoint(): ?array
    {
        $jwksUri = config('jwt.oidc.jwks_uri');
        if (! is_string($jwksUri) || $jwksUri === '') {
            Log::error('OIDC: jwks_uri not configured');

            return null;
        }

        try {
            $response = Http::timeout(5)->get($jwksUri);

            if (! $response->successful()) {
                Log::error('OIDC: JWKS endpoint returned non-success status', [
                    'status' => $response->status(),
                    'uri' => $jwksUri,
                ]);

                return null;
            }

            // a JWK set: {keys: [...]}. Not one (an HTML error page, another shape): no keys
            // (MalformedDataException, logged below like any fetch failure)
            $jwksData = Json::decodeObject($response->body(), DataOrigin::Upstream);
            $keys = ArrayShape::list($jwksData, 'keys', DataOrigin::Upstream);

            Log::info('OIDC: JWKS keys fetched from endpoint', [
                'uri' => $jwksUri,
                'key_count' => count($keys),
            ]);

            return $jwksData;
        } catch (\Exception $e) {
            Log::error('OIDC: Failed to fetch JWKS from endpoint', [
                'uri' => $jwksUri,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
