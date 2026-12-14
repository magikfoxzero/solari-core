<?php

namespace NewSolari\Core\Tests\Feature\Security;

require_once __DIR__.'/../../Support/CapturesLogs.php';
require_once __DIR__.'/../../Support/ContractUser.php';

use Firebase\JWT\JWT;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Security\AuthenticationMiddleware;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * AuthenticationMiddleware's answers no test reached (MUT8-CORE, 2026-12-08: lines a coverage run
 * of core's suite left unrun):
 *
 *  - a public route (system status and health, login, refresh) passes to the next handler without
 *    a credential and without a user; the middleware never limits login or refresh attempts itself
 *    (they are public routes: the identity service limits them) - a protected route without a
 *    credential is refused;
 *  - a user the auth guard cannot hold (not Authenticatable) is refused, logged with its class,
 *    by authorize() (protected: the identity service's middleware passes it the users it found)
 *    and by the WS token branch (the identity user model bound to such a class);
 *  - a WS token whose user's home partition is gone (deleted) is refused;
 *  - in microservice mode, when no signing keys can be had (none cached, none on disk, no JWKS
 *    endpoint), a token is refused, logged as our failure and not counted against the client.
 */
class AuthenticationPublicRoutesAndUnusableIdentitiesTest extends TestCase
{
    use CapturesLogs;
    use RefreshDatabase;

    private const LIMIT_KEY = 'token_validation_127.0.0.1';

    private IdentityPartition $partition;

    private IdentityUser $alice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-unusual-a', 'name' => 'Unusual A', 'is_active' => true]);
        $this->alice = IdentityUser::create([
            'record_id' => 'user-unusual-alice', 'partition_id' => $this->partition->record_id, 'username' => 'unusualalice',
            'email' => 'unusualalice@test.com', 'password_hash' => 'AlicePassword123!', 'is_active' => true,
        ]);
        $this->captureLogs();
    }

    public function test_a_public_route_passes_without_a_credential_and_login_is_not_limited_here(): void
    {
        foreach ([['GET', '/api/system/status'], ['GET', '/api/system/health'], ['POST', '/api/auth/login'], ['POST', '/api/auth/refresh']] as [$method, $uri]) {
            [$response, $seen] = $this->through($method, $uri);
            $this->assertSame(200, $response->getStatusCode(), "$method $uri");
            $this->assertSame(['calls' => 1, 'user' => null, 'auth_user' => null, 'has_partition' => false, 'via' => null], $seen, "$method $uri");
        }
        for ($i = 1; $i <= 8; $i++) {
            [$response] = $this->through('POST', '/api/auth/login');
            $this->assertSame(200, $response->getStatusCode(), "login attempt $i");
        }
        $this->assertNull(Cache::get('auth_attempts_127.0.0.1'), 'nothing counted here');

        [$response, $seen] = $this->through('GET', '/api/modules/frontend-manifest');
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Authentication failed: Invalid credentials', $this->resultOf($response));
        $this->assertNull($seen);
    }

    public function test_authorize_refuses_a_user_the_guard_cannot_hold(): void
    {
        $middleware = new class extends AuthenticationMiddleware
        {
            public function authorizeFor(Request $request, \Closure $next, IdentityUserContract $user, ?string $headerPartitionId): Response
            {
                return $this->authorize($request, $next, $user, $headerPartitionId);
            }
        };
        $request = Request::create('/api/notes', 'GET');
        app()->instance('request', $request);
        Auth::forgetGuards();
        $calls = 0;

        $response = $middleware->authorizeFor($request, function () use (&$calls): Response {
            $calls++;

            return response()->json(['ok' => true]);
        }, new ContractUser('user-unusual-contract', $this->partition->record_id), null);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Authentication failed: Invalid user', $this->resultOf($response));
        $this->assertSame(0, $calls);
        $this->assertNull(Auth::user());
        $this->assertLoggedOnce('error', 'Authentication refused: the user model is not Authenticatable', ['class' => ContractUser::class]);
    }

    public function test_a_ws_token_whose_users_home_partition_is_gone_is_refused(): void
    {
        $ws = $this->wsRecord();
        DB::table('identity_partitions')->where('record_id', $this->partition->record_id)->update(['deleted' => true]);

        [$response, $seen] = $this->through('POST', '/api/broadcasting/auth', ['HTTP_X_WS_TOKEN' => $ws]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Authentication failed: Invalid partition specified', $this->resultOf($response));
        $this->assertNull($seen);
    }

    public function test_a_ws_token_user_the_guard_cannot_hold_is_refused(): void
    {
        $ws = $this->wsRecord();
        $this->app->instance('identity.user_model', ContractOnlyIdentityUser::class);

        [$response, $seen] = $this->through('POST', '/api/broadcasting/auth', ['HTTP_X_WS_TOKEN' => $ws]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Authentication failed: Invalid user', $this->resultOf($response));
        $this->assertNull($seen);
        $this->assertNull(Auth::user());
        $this->assertLoggedOnce('error', 'WS token auth: the user model is not Authenticatable', ['class' => ContractOnlyIdentityUser::class]);
    }

    public function test_without_signing_keys_a_token_is_refused_logged_as_ours_and_not_counted(): void
    {
        Http::preventStrayRequests();
        // microservice mode with no key anywhere: none cached, the disk cache unverifiable (no app
        // key: it is not even read, so never removed), no JWKS endpoint to fetch from. The
        // encrypter (session, cookies) keeps the key it was made with.
        $this->app->make('encrypter');
        config(['services.identity.endpoint' => 'http://identity.invalid', 'jwt.oidc.jwks_uri' => '', 'app.key' => '']);
        Cache::forget('oidc_jwks_keys');
        $now = time();
        $token = JWT::encode([
            'iss' => config('jwt.oidc.issuer'), 'aud' => 'solari', 'iat' => $now, 'nbf' => $now, 'exp' => $now + 600,
            'jti' => (string) Str::uuid(), 'sid' => 'sid-'.Str::random(12), 'sub' => $this->alice->record_id,
            'partition_id' => $this->alice->partition_id,
        ], (string) file_get_contents(base_path('tests/fixtures/oidc-test-private.pem')), 'RS256', 'test-key-1');

        [$response, $seen] = $this->through('GET', '/api/modules/frontend-manifest', ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Authentication failed: Invalid token', $this->resultOf($response));
        $this->assertNull($seen);
        $this->assertLoggedOnce('error', 'OIDC: Failed to obtain JWKS keys');
        $this->assertNull(Cache::get(self::LIMIT_KEY), 'our failure is not the client\'s');
    }

    /**
     * The middleware alone on $method $uri; returns the response and what the next handler saw
     * (null when it never ran).
     *
     * @param  array<string, string>  $server  HTTP_* variables
     * @return array{0: Response, 1: ?array{calls: int, user: ?string, auth_user: ?string, has_partition: bool, via: mixed}}
     */
    private function through(string $method, string $uri, array $server = []): array
    {
        $request = Request::create($uri, $method, [], [], [], $server);
        app()->instance('request', $request);
        Auth::forgetGuards();
        $seen = null;

        $response = (new AuthenticationMiddleware)->handle($request, function (Request $r) use (&$seen): Response {
            $user = $r->attributes->get('authenticated_user');
            $authUser = Auth::user();
            $seen = [
                'calls' => ($seen['calls'] ?? 0) + 1,
                'user' => $user instanceof IdentityUserContract ? $user->getRecordId() : null,
                'auth_user' => $authUser instanceof IdentityUserContract ? $authUser->getRecordId() : null,
                'has_partition' => $r->attributes->has(PartitionContext::ATTRIBUTE),
                'via' => $r->attributes->get(AuthenticationMiddleware::AUTH_METHOD_ATTRIBUTE),
            ];

            return response()->json(['ok' => true]);
        });

        return [$response, $seen];
    }

    private function resultOf(Response $response): mixed
    {
        $body = json_decode((string) $response->getContent(), true);

        return is_array($body) ? ($body['result'] ?? null) : null;
    }

    /** A WS token record of alice's, in her home partition. */
    private function wsRecord(): string
    {
        $token = 'ws-unusual-'.Str::random(20);
        Cache::put("ws_token:{$token}", [
            'user_id' => $this->alice->record_id,
            'partition_id' => $this->alice->partition_id,
            'created_at' => time(),
        ], 300);

        return $token;
    }
}

/**
 * An identity user model that is only the contract: an Eloquent model over identity_users that
 * the auth guard cannot hold (not Authenticatable).
 */
class ContractOnlyIdentityUser extends Model implements IdentityUserContract
{
    protected $table = 'identity_users';

    protected $primaryKey = 'record_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public function hasPermission(string $permission): bool
    {
        return false;
    }

    public function isPartitionAdmin(?string $partitionId = null): bool
    {
        return false;
    }

    public function authenticate(string $password): bool
    {
        return false;
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function partitions(): mixed
    {
        return null;
    }

    public function getAdminPartitionIds(): array
    {
        return [];
    }

    public function getGroupIds(): array
    {
        return [];
    }

    public function needsEmailVerification(): bool
    {
        return false;
    }

    public function getRecordId(): string
    {
        return (string) $this->getKey();
    }

    public function getEmail(): ?string
    {
        return null;
    }

    public function getUsername(): string
    {
        return (string) $this->getAttribute('username');
    }

    public function getFirstName(): ?string
    {
        return null;
    }

    public function getLastName(): ?string
    {
        return null;
    }

    public function getDisplayName(): string
    {
        return $this->getUsername();
    }

    public function getPartitionId(): ?string
    {
        $partition = $this->getAttribute('partition_id');

        return is_string($partition) ? $partition : null;
    }

    public function isSystemUser(): bool
    {
        return false;
    }

    public function isActive(): bool
    {
        return true;
    }

    public function getCreatedAt(): ?\Carbon\CarbonInterface
    {
        return null;
    }
}
