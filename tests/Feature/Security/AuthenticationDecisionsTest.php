<?php

namespace NewSolari\Core\Tests\Feature\Security;

require_once __DIR__.'/../../Support/CapturesLogs.php';

use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Security\AuthenticationMiddleware;
use NewSolari\Core\Security\TokenRevocation;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;
use Tests\Traits\CreatesRS256Tokens;

/**
 * What AuthenticationMiddleware decides, path by path, and what it hands the rest of the request:
 * which credential counts (a WS token only on /api/broadcasting/auth, the bearer before the
 * cookie), which token is refused (no key id, wrong issuer or audience, no expiry, no string
 * session id or subject, a partition claim that is not the user's), what is counted toward the
 * invalid-token limit, the attributes and guard user the next handler sees, and the partition
 * rules authorize() applies to any user it is given (it is protected for the identity service's
 * own middleware, which passes users the token gave it).
 */
class AuthenticationDecisionsTest extends TestCase
{
    use CapturesLogs;
    use CreatesRS256Tokens;
    use RefreshDatabase;

    private const LIMIT_KEY = 'token_validation_127.0.0.1';

    private IdentityPartition $partitionA;

    private IdentityPartition $partitionB;

    private IdentityUser $alice;

    private IdentityUser $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partitionA = IdentityPartition::create(['record_id' => 'partition-dec-a', 'name' => 'Decisions A', 'is_active' => true]);
        $this->partitionB = IdentityPartition::create(['record_id' => 'partition-dec-b', 'name' => 'Decisions B', 'is_active' => true]);
        $this->alice = IdentityUser::create([
            'record_id' => 'user-dec-alice', 'partition_id' => $this->partitionA->record_id, 'username' => 'decalice',
            'email' => 'decalice@test.com', 'password_hash' => 'AlicePassword123!', 'is_active' => true,
        ]);
        $this->admin = IdentityUser::create([
            'record_id' => 'user-dec-admin', 'partition_id' => $this->partitionA->record_id, 'username' => 'decadmin',
            'email' => 'decadmin@test.com', 'password_hash' => 'AdminPassword123!', 'is_active' => true,
        ]);
        $this->admin->setSystemUser(true);
    }

    /**
     * The middleware alone on $method $uri; returns the response and what the next handler saw
     * (null when it never ran).
     *
     * @param  array<string, string>  $server  HTTP_* variables
     * @param  array<string, mixed>  $cookies
     * @return array{0: Response, 1: ?array{calls: int, user: ?string, auth_user: ?string, partition: mixed, has_partition: bool, via: mixed, claims: mixed}}
     */
    private function through(string $method, string $uri, array $server = [], array $cookies = [], ?array $body = null, ?callable $prepare = null): array
    {
        $request = Request::create($uri, $method, [], $cookies, [], $server + ($body === null ? [] : ['CONTENT_TYPE' => 'application/json']), $body === null ? null : json_encode($body));
        if ($prepare !== null) {
            $prepare($request);
        }
        app()->instance('request', $request);
        app('auth')->forgetGuards();
        $seen = null;

        $response = (new AuthenticationMiddleware)->handle($request, function (Request $r) use (&$seen): Response {
            $user = $r->attributes->get('authenticated_user');
            $authUser = Auth::user();
            $seen = [
                'calls' => ($seen['calls'] ?? 0) + 1,
                'user' => $user instanceof IdentityUserContract ? $user->getRecordId() : null,
                'auth_user' => $authUser instanceof IdentityUserContract ? $authUser->getRecordId() : null,
                'partition' => $r->attributes->get(PartitionContext::ATTRIBUTE),
                'has_partition' => $r->attributes->has(PartitionContext::ATTRIBUTE),
                'via' => $r->attributes->get(AuthenticationMiddleware::AUTH_METHOD_ATTRIBUTE),
                'claims' => $r->attributes->get(AuthenticationMiddleware::CLAIMS_ATTRIBUTE),
            ];

            return response()->json(['ok' => true]);
        });

        return [$response, $seen];
    }

    private function bearer(string $token): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
    }

    private function resultOf(Response $response): mixed
    {
        return json_decode((string) $response->getContent(), true)['result'] ?? null;
    }

    private function wsRecord(IdentityUser $user, array $fields = []): string
    {
        $token = 'ws-dec-'.Str::random(20);
        Cache::put("ws_token:{$token}", $fields + [
            'user_id' => $user->record_id,
            'partition_id' => $user->partition_id,
            'created_at' => time(),
        ], 300);

        return $token;
    }

    private function broadcast(string $wsToken, array $server = []): array
    {
        return $this->through('POST', '/api/broadcasting/auth', ['HTTP_X_WS_TOKEN' => $wsToken] + $server);
    }

    private function signed(array $payload, ?string $kid = 'test-key-1'): string
    {
        return JWT::encode($payload, (string) file_get_contents(base_path('tests/fixtures/oidc-test-private.pem')), 'RS256', $kid);
    }

    private function claims(IdentityUser $user, array $overrides = []): array
    {
        $now = time();

        return $overrides + [
            'iss' => config('jwt.oidc.issuer'), 'aud' => 'solari', 'iat' => $now, 'nbf' => $now, 'exp' => $now + 600,
            'jti' => (string) Str::uuid(), 'sid' => 'sid-'.Str::random(12), 'sub' => $user->record_id,
            'partition_id' => $user->partition_id,
        ];
    }

    private function setCutoff(IdentityUser $user, int $epoch): void
    {
        DB::table('identity_users')->where('record_id', $user->record_id)->update(['tokens_valid_after' => gmdate('Y-m-d H:i:s', $epoch)]);
    }

    // ---- handle(): which credential counts ---------------------------------------------------------

    public function test_a_ws_token_authenticates_only_on_the_broadcast_auth_route(): void
    {
        $ws = $this->wsRecord($this->alice);

        [$elsewhere, $seen] = $this->through('GET', '/api/modules/frontend-manifest', ['HTTP_X_WS_TOKEN' => $ws]);
        $this->assertSame(401, $elsewhere->getStatusCode(), 'a WS token is no credential for other routes');
        $this->assertNull($seen);

        [$broadcast, $seen] = $this->broadcast($ws);
        $this->assertSame(200, $broadcast->getStatusCode());
        $this->assertSame($this->alice->record_id, $seen['user']);
    }

    public function test_the_bearer_token_wins_over_the_cookie(): void
    {
        $cookieName = config('jwt.cookie.name', 'solari_access_token');
        $valid = $this->createTestTokenForUser($this->alice);

        [$bearerValid] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer($valid), [$cookieName => 'garbage.cookie.token']);
        $this->assertSame(200, $bearerValid->getStatusCode(), 'a stale cookie does not override the bearer token');

        [$bearerBad] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer('garbage.bearer.token'), [$cookieName => $valid]);
        $this->assertSame(401, $bearerBad->getStatusCode(), 'the bearer token is the one judged');

        [$cookieOnly] = $this->through('GET', '/api/modules/frontend-manifest', [], [$cookieName => $valid]);
        $this->assertSame(200, $cookieOnly->getStatusCode());
    }

    public function test_an_empty_or_non_string_cookie_is_no_credential(): void
    {
        $cookieName = config('jwt.cookie.name', 'solari_access_token');
        Cache::put(self::LIMIT_KEY, 5, 300);

        foreach (['empty' => '', 'array' => ['x.y.z']] as $case => $value) {
            [$response, $seen] = $this->through('GET', '/api/modules/frontend-manifest', [], [$cookieName => $value]);
            $this->assertSame(401, $response->getStatusCode(), $case);
            $this->assertSame('Authentication failed: Invalid credentials', $this->resultOf($response), "{$case}: no token was presented");
            $this->assertNull($seen);
        }
        $this->assertSame(5, Cache::get(self::LIMIT_KEY), 'nothing was counted as an invalid token');
    }

    // ---- handle(): a user authenticated before this middleware (TestAuthenticationMiddleware) ---------

    private function preAuthenticated(IdentityUserContract $user, array $server = [], ?string $presetPartition = null): array
    {
        return $this->through('GET', '/api/modules/frontend-manifest', $server, [], null, function (Request $request) use ($user, $presetPartition): void {
            $request->attributes->set('authenticated_user', $user);
            if ($presetPartition !== null) {
                $request->attributes->set(PartitionContext::ATTRIBUTE, $presetPartition);
            }
        });
    }

    public function test_a_pre_authenticated_user_works_in_their_home_partition_unless_one_is_chosen(): void
    {
        [, $seen] = $this->preAuthenticated($this->alice);
        $this->assertSame($this->partitionA->record_id, $seen['partition'], 'no partition chosen: the home partition');

        [, $seen] = $this->preAuthenticated($this->alice, [], $this->partitionB->record_id);
        $this->assertSame($this->partitionB->record_id, $seen['partition'], 'an established partition is kept');

        [, $seen] = $this->preAuthenticated($this->alice, ['HTTP_X_PARTITION_ID' => $this->partitionB->record_id]);
        $this->assertFalse($seen['has_partition'], 'a partition header is a choice: the home partition is not imposed');

        [, $seen] = $this->preAuthenticated($this->admin);
        $this->assertFalse($seen['has_partition'], 'a system user must choose a partition');

        $homeless = (new IdentityUser)->forceFill(['record_id' => 'user-dec-homeless', 'partition_id' => null, 'is_system_user' => false, 'is_active' => true]);
        [, $seen] = $this->preAuthenticated($homeless);
        $this->assertFalse($seen['has_partition'], 'no home partition: none is set');
    }

    // ---- authenticateBearer(): what the next handler is given ---------------------------------------

    public function test_a_valid_token_hands_the_next_handler_the_user_the_claims_and_the_credential(): void
    {
        $jti = (string) Str::uuid();
        $sid = 'sid-'.Str::random(12);

        [$response, $seen] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer($this->createTestTokenForUser($this->alice, ['jti' => $jti, 'sid' => $sid])));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['ok' => true], json_decode((string) $response->getContent(), true), 'the next handler\'s response');
        $this->assertSame(1, $seen['calls'], 'the request ran once');
        $this->assertSame($this->alice->record_id, $seen['user'], 'authenticated_user');
        $this->assertSame($this->alice->record_id, $seen['auth_user'], 'the guard\'s user (Auth::user())');
        $this->assertSame($this->partitionA->record_id, $seen['partition']);
        $this->assertSame('jwt', $seen['via']);
        $this->assertInstanceOf(\stdClass::class, $seen['claims'], 'the verified claims, as the decoded token is: an object');
        $this->assertSame($jti, $seen['claims']->jti);
        $this->assertSame($sid, $seen['claims']->sid);
        $this->assertSame($this->alice->record_id, $seen['claims']->sub);
    }

    // ---- authorize() ---------------------------------------------------------------------------------

    public function test_an_inactive_account_is_refused(): void
    {
        $token = $this->createTestTokenForUser($this->alice);
        // without the model's cut-off (a raw update): the account check itself refuses
        DB::table('identity_users')->where('record_id', $this->alice->record_id)->update(['is_active' => false]);

        [$response, $seen] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer($token));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Authentication failed: Account is inactive', $this->resultOf($response));
        $this->assertNull($seen);
    }

    public function test_a_system_users_partition_parameters_are_not_checked_against_the_header(): void
    {
        [$response, $seen] = $this->through('POST', '/api/notes?partition_id='.$this->partitionB->record_id,
            $this->bearer($this->createTestTokenForUser($this->admin)) + ['HTTP_X_PARTITION_ID' => $this->partitionA->record_id],
            [], ['partition_id' => $this->partitionB->record_id]);

        $this->assertSame(200, $response->getStatusCode(), 'system users may name any partition');
        $this->assertSame($this->partitionA->record_id, $seen['partition'], 'the header chose the working partition');
    }

    /** authorize() with any user (the identity service's middleware passes its own). */
    private function authorizeAs(IdentityUserContract $user, ?string $headerPartitionId, string $uri = '/api/notes', ?array $body = null): array
    {
        $middleware = new class extends AuthenticationMiddleware
        {
            public function authorizeFor(Request $request, \Closure $next, IdentityUserContract $user, ?string $headerPartitionId): Response
            {
                return $this->authorize($request, $next, $user, $headerPartitionId);
            }
        };
        $request = Request::create($uri, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body ?? []));
        app()->instance('request', $request);
        app('auth')->forgetGuards();
        $seen = null;

        $response = $middleware->authorizeFor($request, function (Request $r) use (&$seen): Response {
            $seen = ['has_partition' => $r->attributes->has(PartitionContext::ATTRIBUTE)];

            return response()->json(['ok' => true]);
        }, $user, $headerPartitionId);

        return [$response, $seen];
    }

    public function test_a_user_without_a_home_partition_may_not_name_one_in_the_query_or_body(): void
    {
        $homeless = (new IdentityUser)->forceFill(['record_id' => 'user-dec-nohome', 'partition_id' => null, 'is_system_user' => false, 'is_active' => true]);

        foreach ([null, ''] as $header) {
            [$body] = $this->authorizeAs($homeless, $header, '/api/notes', ['partition_id' => $this->partitionB->record_id]);
            $this->assertSame(403, $body->getStatusCode(), 'body, header '.var_export($header, true));
            $this->assertSame('Access denied: No permission to access specified partition', $this->resultOf($body));

            [$query] = $this->authorizeAs($homeless, $header, '/api/notes?partition_id='.$this->partitionB->record_id);
            $this->assertSame(403, $query->getStatusCode(), 'query, header '.var_export($header, true));
            $this->assertSame('Access denied: No permission to access specified partition', $this->resultOf($query));
        }

        [$none, $seen] = $this->authorizeAs($homeless, null);
        $this->assertSame(200, $none->getStatusCode(), 'naming no partition is allowed');
        $this->assertFalse($seen['has_partition']);
    }

    public function test_a_user_may_name_their_own_partition_in_the_query_or_body_whatever_its_id(): void
    {
        [$own] = $this->authorizeAs($this->alice, null, '/api/notes?partition_id='.$this->partitionA->record_id, ['partition_id' => $this->partitionA->record_id]);
        $this->assertSame(200, $own->getStatusCode());

        // a partition id is any non-empty string: '0' too (it is falsy in PHP)
        IdentityPartition::create(['record_id' => '0', 'name' => 'Zero', 'is_active' => true]);
        $zero = (new IdentityUser)->forceFill(['record_id' => 'user-dec-zero', 'partition_id' => '0', 'is_system_user' => false, 'is_active' => true]);

        [$body] = $this->authorizeAs($zero, null, '/api/notes', ['partition_id' => '0']);
        $this->assertSame(200, $body->getStatusCode(), 'the own partition in the body');
        [$query] = $this->authorizeAs($zero, null, '/api/notes?partition_id=0');
        $this->assertSame(200, $query->getStatusCode(), 'the own partition in the query');
        [$other] = $this->authorizeAs($zero, null, '/api/notes', ['partition_id' => $this->partitionA->record_id]);
        $this->assertSame(403, $other->getStatusCode(), 'another partition');
    }

    public function test_a_denied_partition_parameter_is_logged_with_the_user_and_both_partitions(): void
    {
        $homeless = (new IdentityUser)->forceFill(['record_id' => 'user-dec-nohome', 'partition_id' => null, 'is_system_user' => false, 'is_active' => true]);
        $this->captureLogs();

        $this->authorizeAs($homeless, null, '/api/notes', ['partition_id' => $this->partitionB->record_id]);
        $this->assertLoggedOnce('warning', 'Attempted partition access via request body denied', [
            'user_id' => 'user-dec-nohome',
            'requested_partition_id' => $this->partitionB->record_id,
            'user_partition' => null,
            'path' => 'api/notes',
            'ip' => '127.0.0.1',
        ]);

        $this->forgetCapturedLogs();
        $this->authorizeAs($homeless, null, '/api/notes?partition_id='.$this->partitionB->record_id);
        $this->assertLoggedOnce('warning', 'Attempted partition access via request query denied', [
            'user_id' => 'user-dec-nohome',
            'requested_partition_id' => $this->partitionB->record_id,
            'user_partition' => null,
            'path' => 'api/notes',
            'ip' => '127.0.0.1',
        ]);
    }

    // ---- authenticateWsToken() -------------------------------------------------------------------------

    public function test_a_ws_token_record_without_a_string_user_id_is_an_unknown_token(): void
    {
        $numeric = IdentityUser::create([
            'record_id' => '12345', 'partition_id' => $this->partitionA->record_id, 'username' => 'decnumeric',
            'email' => 'decnumeric@test.com', 'password_hash' => 'NumericPassword123!', 'is_active' => true,
        ]);

        foreach (['no user_id' => ['partition_id' => $this->partitionA->record_id, 'created_at' => time()],
            'an integer user_id' => ['user_id' => 12345, 'partition_id' => $this->partitionA->record_id, 'created_at' => time()],
            'an empty user_id' => ['user_id' => '', 'partition_id' => $this->partitionA->record_id, 'created_at' => time()]] as $case => $record) {
            $token = 'ws-dec-shape-'.Str::random(12);
            Cache::put("ws_token:{$token}", $record, 300);

            [$response, $seen] = $this->broadcast($token);
            $this->assertSame(401, $response->getStatusCode(), "{$case}: refused as unknown");
            $this->assertNull($seen, $case);

            // unknown, so the request falls through to its JWT
            [$withJwt, $seen] = $this->broadcast($token, $this->bearer($this->createTestTokenForUser($this->alice)));
            $this->assertSame(200, $withJwt->getStatusCode(), "{$case}: the JWT authenticates");
            $this->assertSame('jwt', $seen['via'], $case);
        }
        $this->assertSame('12345', $numeric->getRecordId());
    }

    public function test_a_ws_token_is_judged_by_its_mint_time_and_its_sessions_start(): void
    {
        $this->setCutoff($this->alice, time() - 60);

        // minted (created_at) before the cut-off: whatever else the record says
        [$minted] = $this->broadcast($this->wsRecord($this->alice, ['created_at' => time() - 600, 'iat' => time()]));
        $this->assertSame(401, $minted->getStatusCode(), 'created_at is the mint time');

        // a session that began after the cut-off: valid, even for an earlier mint time
        [$session] = $this->broadcast($this->wsRecord($this->alice, ['session_started_at' => time() - 30, 'created_at' => time() - 600]));
        $this->assertSame(200, $session->getStatusCode(), 'the session start decides');

        // no created_at: iat is the mint time
        $token = 'ws-dec-iat-'.Str::random(12);
        Cache::put("ws_token:{$token}", ['user_id' => $this->alice->record_id, 'partition_id' => $this->partitionA->record_id, 'iat' => time()], 300);
        [$iat] = $this->broadcast($token);
        $this->assertSame(200, $iat->getStatusCode());
    }

    public function test_a_system_users_ws_token_needs_a_partition_id_that_is_a_non_empty_string(): void
    {
        foreach (['an integer' => 123, 'false' => false, 'empty' => ''] as $case => $partition) {
            [$response, $seen] = $this->broadcast($this->wsRecord($this->admin, ['partition_id' => $partition]));
            $this->assertSame(403, $response->getStatusCode(), $case);
            $this->assertSame('Authentication failed: Token has no partition', $this->resultOf($response), $case);
            $this->assertNull($seen, $case);
        }
    }

    public function test_an_inactive_accounts_ws_token_is_refused(): void
    {
        DB::table('identity_users')->where('record_id', $this->alice->record_id)->update(['is_active' => false]);

        [$response, $seen] = $this->broadcast($this->wsRecord($this->alice));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Authentication failed: Account is inactive', $this->resultOf($response));
        $this->assertNull($seen);
    }

    public function test_a_valid_ws_token_hands_the_next_handler_the_user_the_partition_and_the_credential(): void
    {
        [$response, $seen] = $this->broadcast($this->wsRecord($this->admin, ['partition_id' => $this->partitionB->record_id]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['ok' => true], json_decode((string) $response->getContent(), true), 'the next handler\'s response');
        $this->assertSame(1, $seen['calls'], 'the request ran once');
        $this->assertSame($this->admin->record_id, $seen['user']);
        $this->assertSame($this->admin->record_id, $seen['auth_user']);
        $this->assertSame($this->partitionB->record_id, $seen['partition'], 'the token\'s partition');
        $this->assertSame('ws_token', $seen['via']);
        $this->assertNull($seen['claims'], 'no JWT claims');
    }

    // ---- storedCutoff() ----------------------------------------------------------------------------------

    public function test_the_stored_cut_off_is_taken_as_a_date_time_an_epoch_or_text_and_nothing_else(): void
    {
        $storedCutoff = new \ReflectionMethod(AuthenticationMiddleware::class, 'storedCutoff');
        // a user model whose column is not cast (an app without the identity package's cast)
        $user = fn (mixed $value) => (new class extends IdentityUser
        {
            protected $casts = [];
        })->setRawAttributes(['record_id' => 'user-dec-cast', 'tokens_valid_after' => $value]);

        $at = Carbon::parse('2026-11-29 12:00:00', 'UTC');
        $this->assertSame($at, $storedCutoff->invoke(null, $user($at)));
        $this->assertSame(1795974267, $storedCutoff->invoke(null, $user(1795974267)));
        $this->assertSame('2026-11-29 12:00:00', $storedCutoff->invoke(null, $user('2026-11-29 12:00:00')));
        foreach (['a float' => 1795974267.5, 'an array' => ['2026-11-29'], 'true' => true, 'null' => null] as $case => $value) {
            $this->assertNull($storedCutoff->invoke(null, $user($value)), $case);
        }
    }

    // ---- validateBearerToken() -----------------------------------------------------------------------------

    public function test_a_token_without_a_key_id_is_refused_even_when_correctly_signed(): void
    {
        [$response, $seen] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer($this->signed($this->claims($this->alice), null)));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertNull($seen);
    }

    public function test_a_token_not_yet_valid_is_refused_without_counting_toward_the_limit(): void
    {
        // clock skew, not forgery: the SPA's refresh-on-401 must keep working
        Cache::put(self::LIMIT_KEY, 1000, 300);

        [$response] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer($this->signed($this->claims($this->alice, ['nbf' => time() + 3600]))));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(1000, Cache::get(self::LIMIT_KEY));
    }

    public function test_a_malformed_token_counts_toward_the_limit(): void
    {
        Cache::put(self::LIMIT_KEY, 100, 300);
        $segment = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');

        [$response] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer(
            $segment('{"alg":"RS256","kid":"test-key-1","typ":"JWT"}').'.'.$segment('not json').'.'.$segment('sig')
        ));

        $this->assertSame(429, $response->getStatusCode(), 'not a token our issuer signed: counted');
        $this->assertSame(101, Cache::get(self::LIMIT_KEY));
    }

    public function test_claims_that_are_no_json_object_count_toward_the_limit(): void
    {
        // JSON, but no object: the decoder's UnexpectedValueException (DomainException is its
        // malformed-JSON error, the case above), not one of our own failures
        $segment = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        foreach (['a number' => '5', 'null' => 'null'] as $case => $claims) {
            Cache::put(self::LIMIT_KEY, 100, 300);

            [$response] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer(
                $segment('{"alg":"RS256","kid":"test-key-1","typ":"JWT"}').'.'.$segment($claims).'.'.$segment('sig')
            ));

            $this->assertSame(429, $response->getStatusCode(), "{$case}: not a token our issuer signed: counted");
            $this->assertSame(101, Cache::get(self::LIMIT_KEY), $case);
        }
    }

    public function test_the_limit_refuses_from_the_first_failure_past_it(): void
    {
        $forged = $this->signed($this->claims($this->alice), 'test-key-1');
        $forged = substr($forged, 0, strrpos($forged, '.') + 1).rtrim(strtr(base64_encode(str_repeat('x', 256)), '+/', '-_'), '=');
        Cache::put(self::LIMIT_KEY, 99, 300);

        [$hundredth] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer($forged));
        $this->assertSame(401, $hundredth->getStatusCode(), 'the 100th invalid token of the window is still a 401');
        $this->assertSame(100, Cache::get(self::LIMIT_KEY));

        [$past] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer($forged));
        $this->assertSame(429, $past->getStatusCode(), 'the 101st is refused as over the limit');
        $this->assertSame(101, Cache::get(self::LIMIT_KEY));
    }

    public function test_a_failure_while_validating_refuses_the_token_without_counting_it(): void
    {
        $this->captureLogs();
        Cache::put(self::LIMIT_KEY, 1000, 300);
        $token = $this->createTestTokenForUser($this->alice);
        // the shared revocation store is unusable: the check cannot be made
        config(['cache.stores.'.TokenRevocation::STORE => ['driver' => 'no-such-driver']]);
        app('cache')->forgetDriver(TokenRevocation::STORE);

        [$response, $seen] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer($token));

        $this->assertSame(401, $response->getStatusCode(), 'refused, not a 500');
        $this->assertSame('Authentication failed: Invalid token', $this->resultOf($response));
        $this->assertNull($seen);
        $this->assertSame(1000, Cache::get(self::LIMIT_KEY), 'our own failure is not the client\'s');
        // ours, so logged as an error, with what went wrong
        $contexts = $this->loggedContexts('error', 'JWT validation failed');
        $this->assertCount(1, $contexts);
        $this->assertIsString($contexts[0]['error'] ?? null);
        $this->assertNotSame('', $contexts[0]['error']);
    }

    // ---- validateOidcToken() -----------------------------------------------------------------------------

    public function test_a_token_of_another_issuer_or_audience_is_refused(): void
    {
        foreach (['another issuer' => ['iss' => 'https://evil.example'], 'no issuer' => ['iss' => null],
            'another audience' => ['aud' => 'other-app'], 'no audience' => ['aud' => null]] as $case => $override) {
            [$response, $seen] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer($this->signed($this->claims($this->alice, $override))));
            $this->assertSame(401, $response->getStatusCode(), $case);
            $this->assertNull($seen, $case);
        }
    }

    // ---- processValidatedPayload() -------------------------------------------------------------------------

    public function test_a_token_needs_an_expiry_a_string_session_id_and_a_string_subject(): void
    {
        IdentityUser::create([
            'record_id' => '12345', 'partition_id' => $this->partitionA->record_id, 'username' => 'decnumeric2',
            'email' => 'decnumeric2@test.com', 'password_hash' => 'NumericPassword123!', 'is_active' => true,
        ]);

        foreach (['no expiry' => ['exp' => null], 'no subject' => ['sub' => null], 'an integer session id' => ['sid' => 42],
            'an empty session id' => ['sid' => ''], 'an integer subject' => ['sub' => 12345], 'an empty subject' => ['sub' => '']] as $case => $override) {
            [$response, $seen] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer($this->signed($this->claims($this->alice, $override))));
            $this->assertSame(401, $response->getStatusCode(), $case);
            $this->assertNull($seen, $case);
        }
    }

    public function test_the_partition_claim_must_be_a_regular_users_own_partition(): void
    {
        $as = fn (IdentityUser $user, array $override) => $this->through('GET', '/api/modules/frontend-manifest', $this->bearer($this->signed($this->claims($user, $override))))[0]->getStatusCode();

        $this->assertSame(401, $as($this->alice, ['partition_id' => $this->partitionB->record_id]), 'a regular user\'s token for another partition');
        $this->assertSame(200, $as($this->alice, ['partition_id' => $this->partitionA->record_id]));
        $this->assertSame(200, $as($this->alice, ['partition_id' => null]), 'a token without a partition claim');
        $this->assertSame(200, $as($this->admin, ['partition_id' => $this->partitionB->record_id]), 'a system user\'s token may name any partition');
    }

    public function test_a_purpose_token_is_accepted_only_on_the_passkey_registration_routes(): void
    {
        $jti = (string) Str::uuid();
        $recovery = $this->signed($this->claims($this->alice, ['purpose' => 'recovery', 'sid' => null, 'jti' => $jti]));
        $this->captureLogs();
        foreach (['api/passkeys/register/options', 'api/passkeys/register/verify'] as $path) {
            $this->forgetCapturedLogs();
            [$response, $seen] = $this->through('POST', '/'.$path, $this->bearer($recovery));
            $this->assertSame(200, $response->getStatusCode(), $path);
            $this->assertSame($this->alice->record_id, $seen['user'], $path);
            // each use of a limited-purpose token leaves a trace: which purpose, which token
            $this->assertLoggedOnce('debug', 'Limited purpose token accepted for passkey registration', ['purpose' => 'recovery', 'jti' => $jti]);
        }

        [$general] = $this->through('GET', '/api/modules/frontend-manifest', $this->bearer($recovery));
        $this->assertSame(401, $general->getStatusCode());
    }
}
