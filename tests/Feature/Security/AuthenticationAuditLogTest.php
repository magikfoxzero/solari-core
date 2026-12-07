<?php

namespace NewSolari\Core\Tests\Feature\Security;

require_once __DIR__.'/../../Support/CapturesLogs.php';

use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Security\AuthenticationMiddleware;
use NewSolari\Core\Security\TokenRevocation;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;
use Tests\Traits\CreatesRS256Tokens;

/**
 * Every refusal of AuthenticationMiddleware leaves an audit line with what an operator needs to
 * follow it up: who (user id), which partition, which path, from which address, and for a refused
 * token why. A line that lost its user or partition, or a refusal that logged nothing, hides an
 * attack. One test per refusal path, each naming the line and the facts it must carry.
 */
class AuthenticationAuditLogTest extends TestCase
{
    use CapturesLogs;
    use CreatesRS256Tokens;
    use RefreshDatabase;

    private const PROBE = '/api/modules/frontend-manifest';

    private const PROBE_PATH = 'api/modules/frontend-manifest';

    private IdentityPartition $partitionA;

    private IdentityPartition $partitionB;

    private IdentityUser $alice;

    private IdentityUser $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partitionA = IdentityPartition::create(['record_id' => 'partition-audit-a', 'name' => 'Audit A', 'is_active' => true]);
        $this->partitionB = IdentityPartition::create(['record_id' => 'partition-audit-b', 'name' => 'Audit B', 'is_active' => true]);
        $this->alice = IdentityUser::create([
            'record_id' => 'user-audit-alice', 'partition_id' => $this->partitionA->record_id, 'username' => 'auditalice',
            'email' => 'auditalice@test.com', 'password_hash' => 'AlicePassword123!', 'is_active' => true,
        ]);
        $this->admin = IdentityUser::create([
            'record_id' => 'user-audit-admin', 'partition_id' => $this->partitionA->record_id, 'username' => 'auditadmin',
            'email' => 'auditadmin@test.com', 'password_hash' => 'AdminPassword123!', 'is_active' => true,
        ]);
        $this->admin->setSystemUser(true);

        $this->captureLogs();
    }

    /** The probe through the HTTP kernel, with a bearer token (if any) and headers. */
    private function probe(?string $token, array $headers = []): \Illuminate\Testing\TestResponse
    {
        $response = $this->withHeaders(($token === null ? [] : ['Authorization' => 'Bearer '.$token]) + $headers)->getJson(self::PROBE);
        $this->flushHeaders();

        return $response;
    }

    /** The middleware alone, on POST $uri with $server variables (HTTP_*) and a JSON body. */
    private function through(string $uri, array $server, array $body = []): Response
    {
        $request = Request::create($uri, 'POST', [], [], [], $server + ['CONTENT_TYPE' => 'application/json'], json_encode($body));
        app()->instance('request', $request);
        app('auth')->forgetGuards();

        return (new AuthenticationMiddleware)->handle($request, fn () => response()->json(['ok' => true]));
    }

    private function wsToken(IdentityUser $user, array $fields = []): string
    {
        $token = 'ws-audit-'.Str::random(20);
        Cache::put("ws_token:{$token}", $fields + [
            'user_id' => $user->record_id,
            'partition_id' => $user->partition_id,
            'created_at' => time(),
        ], 300);

        return $token;
    }

    private function broadcastAuth(string $wsToken): Response
    {
        return $this->through('/api/broadcasting/auth', ['HTTP_X_WS_TOKEN' => $wsToken]);
    }

    /** A token signed with the issuer's key, with the given header fields and payload. */
    private function signed(array $payload, ?string $kid = 'test-key-1', string $alg = 'RS256', mixed $key = null): string
    {
        $key ??= file_get_contents(base_path('tests/fixtures/oidc-test-private.pem'));

        return JWT::encode($payload, $key, $alg, $kid);
    }

    private function claims(array $overrides = []): array
    {
        $now = time();

        return $overrides + [
            'iss' => config('jwt.oidc.issuer'), 'aud' => 'solari', 'iat' => $now, 'nbf' => $now, 'exp' => $now + 600,
            'jti' => (string) Str::uuid(), 'sid' => 'sid-'.Str::random(12), 'sub' => $this->alice->record_id,
            'partition_id' => $this->alice->partition_id,
        ];
    }

    // ---- handle() ----------------------------------------------------------------------------

    public function test_conflicting_partition_headers_are_logged_with_both_partitions_the_path_and_the_address(): void
    {
        $this->probe($this->createTestTokenForUser($this->alice), [
            'X-Partition-ID' => $this->partitionB->record_id,
            'X-Partition' => $this->partitionA->record_id,
        ])->assertStatus(400);

        $this->assertLoggedOnce('warning', 'Authentication refused: the request names more than one partition', [
            'partition_ids' => [$this->partitionB->record_id, $this->partitionA->record_id],
            'path' => self::PROBE_PATH,
            'ip' => '127.0.0.1',
        ]);
    }

    public function test_a_request_without_credentials_on_an_ordinary_route_is_not_logged_as_a_failed_sign_in(): void
    {
        // the sign-in attempt line (and its counter) is for the sign-in endpoints only
        $this->probe(null)->assertStatus(401);

        $this->assertNotLogged('Failed authentication attempt');
    }

    // ---- rejectBearerToken() ---------------------------------------------------------------------

    public function test_the_invalid_token_limit_is_logged_with_the_address_the_count_and_the_path(): void
    {
        Cache::put('token_validation_127.0.0.1', 100, 300);

        $this->probe($this->signed($this->claims(), 'test-key-1', 'RS256', $this->foreignKey()))->assertStatus(429);

        $this->assertLoggedOnce('warning', 'Token validation rate limit exceeded', [
            'ip' => '127.0.0.1',
            'attempts' => 101,
            'path' => self::PROBE_PATH,
        ]);
        $this->assertLoggedOnce('warning', 'Token validation attempt failed', [
            'ip' => '127.0.0.1', 'reason' => 'signature', 'attempts' => 101, 'max_attempts' => 100, 'path' => self::PROBE_PATH,
        ]);
    }

    private function foreignKey(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);

        return $private;
    }

    // ---- authorize() -------------------------------------------------------------------------------

    public function test_an_unknown_partition_is_logged_with_the_user_the_partition_the_path_and_the_address(): void
    {
        $this->probe($this->createTestTokenForUser($this->alice), ['X-Partition-ID' => 'partition-audit-none'])->assertStatus(401);

        $this->assertLoggedOnce('warning', 'Authentication attempt with invalid partition', [
            'user_id' => $this->alice->record_id,
            'invalid_partition_id' => 'partition-audit-none',
            'path' => self::PROBE_PATH,
            'ip' => '127.0.0.1',
        ]);
    }

    public function test_another_tenants_partition_is_logged_with_the_user_both_partitions_the_path_and_the_address(): void
    {
        $this->probe($this->createTestTokenForUser($this->alice), ['X-Partition-ID' => $this->partitionB->record_id])->assertStatus(403);

        $this->assertLoggedOnce('warning', 'Authentication attempt without partition access', [
            'user_id' => $this->alice->record_id,
            'partition_id' => $this->partitionB->record_id,
            'user_partition' => $this->partitionA->record_id,
            'path' => self::PROBE_PATH,
            'ip' => '127.0.0.1',
        ]);
    }

    public function test_a_deactivated_partition_is_logged_with_the_user_the_partition_and_the_path(): void
    {
        $token = $this->createTestTokenForUser($this->alice);
        // without the model's session cut-off (a raw update): the partition check itself refuses
        DB::table('identity_partitions')->where('record_id', $this->partitionA->record_id)->update(['is_active' => false]);

        $this->probe($token)->assertStatus(403);

        $this->assertLoggedOnce('warning', 'Authentication refused: partition is deactivated', [
            'user_id' => $this->alice->record_id,
            'partition_id' => $this->partitionA->record_id,
            'path' => self::PROBE_PATH,
        ]);
    }

    public function test_a_system_users_missing_home_partition_is_logged_with_the_user_the_partition_and_the_path(): void
    {
        $token = $this->createTestTokenForUser($this->admin);
        DB::table('identity_partitions')->where('record_id', $this->partitionA->record_id)->update(['deleted' => true]);

        $this->probe($token)->assertStatus(404);

        $this->assertLoggedOnce('warning', 'Authentication refused: the system user\'s home partition is deleted or missing', [
            'user_id' => $this->admin->record_id,
            'partition_id' => $this->partitionA->record_id,
            'path' => self::PROBE_PATH,
        ]);
    }

    // ---- checkRequestPartitionInputs() -------------------------------------------------------------

    public function test_a_partition_parameter_that_disagrees_with_the_header_is_logged_by_its_source(): void
    {
        $token = $this->createTestTokenForUser($this->alice);
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_X_PARTITION_ID' => $this->partitionA->record_id];

        $query = $this->through('/api/notes?partition_id='.$this->partitionB->record_id, $server);
        $this->assertSame(400, $query->getStatusCode());
        $this->assertSame('Partition ID mismatch between header and request query', json_decode((string) $query->getContent(), true)['result']);
        $this->assertLoggedOnce('warning', 'Partition ID mismatch between header and request query', [
            'user_id' => $this->alice->record_id,
            'header_partition' => $this->partitionA->record_id,
            'query_partition' => $this->partitionB->record_id,
            'path' => 'api/notes',
            'ip' => '127.0.0.1',
        ]);

        $body = $this->through('/api/notes', $server, ['partition_id' => $this->partitionB->record_id]);
        $this->assertSame(400, $body->getStatusCode());
        $this->assertSame('Partition ID mismatch between header and request body', json_decode((string) $body->getContent(), true)['result']);
        $this->assertLoggedOnce('warning', 'Partition ID mismatch between header and request body', [
            'user_id' => $this->alice->record_id,
            'header_partition' => $this->partitionA->record_id,
            'body_partition' => $this->partitionB->record_id,
            'path' => 'api/notes',
            'ip' => '127.0.0.1',
        ]);
    }

    // ---- authenticateWsToken() ---------------------------------------------------------------------

    public function test_a_ws_token_of_a_revoked_session_is_logged_with_its_user(): void
    {
        $jti = (string) Str::uuid();
        $ws = $this->wsToken($this->alice, ['jti' => $jti]);
        TokenRevocation::revoke($jti, 600);

        $this->assertSame(401, $this->broadcastAuth($ws)->getStatusCode());

        $this->assertLoggedOnce('info', 'WS token auth: the minting session is revoked', ['user_id' => $this->alice->record_id]);
    }

    public function test_a_ws_token_of_an_inactive_account_is_logged_with_its_user(): void
    {
        DB::table('identity_users')->where('record_id', $this->alice->record_id)->update(['is_active' => false]);

        $this->assertSame(403, $this->broadcastAuth($this->wsToken($this->alice))->getStatusCode());

        $this->assertLoggedOnce('warning', 'WS token auth: account is inactive', ['user_id' => $this->alice->record_id]);
    }

    public function test_a_ws_token_from_before_the_session_cut_off_is_logged_with_its_user(): void
    {
        DB::table('identity_users')->where('record_id', $this->alice->record_id)
            ->update(['tokens_valid_after' => gmdate('Y-m-d H:i:s', time() - 60)]);

        $this->assertSame(401, $this->broadcastAuth($this->wsToken($this->alice, ['created_at' => time() - 600]))->getStatusCode());

        $this->assertLoggedOnce('info', 'WS token auth: token predates the session cut-off', ['user_id' => $this->alice->record_id]);
    }

    public function test_a_ws_token_of_another_partition_is_logged_with_its_user_and_partition(): void
    {
        $this->assertSame(403, $this->broadcastAuth($this->wsToken($this->alice, ['partition_id' => $this->partitionB->record_id]))->getStatusCode());

        $this->assertLoggedOnce('warning', 'WS token auth: partition access revoked', [
            'user_id' => $this->alice->record_id,
            'partition_id' => $this->partitionB->record_id,
        ]);
    }

    public function test_a_ws_token_of_a_deactivated_partition_is_logged_with_its_user_and_partition(): void
    {
        DB::table('identity_partitions')->where('record_id', $this->partitionA->record_id)->update(['is_active' => false]);

        $this->assertSame(403, $this->broadcastAuth($this->wsToken($this->alice))->getStatusCode());

        $this->assertLoggedOnce('warning', 'WS token auth: partition is deactivated', [
            'user_id' => $this->alice->record_id,
            'partition_id' => $this->partitionA->record_id,
        ]);
    }

    public function test_a_system_users_ws_token_without_a_partition_is_logged_with_its_user(): void
    {
        $this->assertSame(403, $this->broadcastAuth($this->wsToken($this->admin, ['partition_id' => null]))->getStatusCode());

        $this->assertLoggedOnce('warning', 'WS token auth: a system user\'s token without a partition', ['user_id' => $this->admin->record_id]);
    }

    // ---- validateBearerToken() ---------------------------------------------------------------------

    public function test_a_token_that_is_not_three_segments_is_refused_without_decoding_it(): void
    {
        $this->probe('not-a-jwt')->assertStatus(401);
        $this->probe('a.b.c.d')->assertStatus(401);

        $this->assertNotLogged('JWT header could not be decoded');
    }

    public function test_an_undecodable_header_is_logged(): void
    {
        // not base64, or base64 of JSON that is no object: no JWT header either way
        foreach (['!!!', rtrim(strtr(base64_encode('[1]'), '+/', '-_'), '='), rtrim(strtr(base64_encode('{"alg":'), '+/', '-_'), '=')] as $header) {
            $this->forgetCapturedLogs();
            $this->probe($header.'.e30.c2ln')->assertStatus(401);

            $this->assertLoggedOnce('warning', 'JWT header could not be decoded');
            // one line per refusal: the header is not read on as one without RS256 and a key id
            $this->assertNotLogged('JWT rejected');
            $this->assertNotLogged('JWT rejected: RS256 with kid required');
        }
    }

    public function test_a_token_without_rs256_and_a_key_id_is_logged_with_its_algorithm(): void
    {
        $this->probe($this->signed($this->claims(), null))->assertStatus(401);
        $this->assertLoggedOnce('warning', 'JWT rejected: RS256 with kid required', ['alg' => 'RS256', 'has_kid' => false]);

        $this->forgetCapturedLogs();
        $this->probe($this->signed($this->claims(), 'test-key-1', 'HS256', str_repeat('k', 32)))->assertStatus(401);
        $this->assertLoggedOnce('warning', 'JWT rejected: RS256 with kid required', ['alg' => 'HS256', 'has_kid' => true]);
    }

    public function test_expired_not_yet_valid_and_forged_tokens_are_logged_as_such(): void
    {
        $this->probe($this->createExpiredTestToken(['sub' => $this->alice->record_id]))->assertStatus(401);
        $this->assertLoggedOnce('info', 'JWT token expired');

        $this->probe($this->signed($this->claims(['nbf' => time() + 3600, 'iat' => time() + 3600])))->assertStatus(401);
        $this->assertLoggedOnce('info', 'JWT not yet valid');

        $this->probe($this->signed($this->claims(), 'test-key-1', 'RS256', $this->foreignKey()))->assertStatus(401);
        $this->assertLoggedOnce('warning', 'JWT signature invalid');
    }

    public function test_a_malformed_token_is_logged_with_the_decoders_error(): void
    {
        $header = rtrim(strtr(base64_encode('{"alg":"RS256","kid":"test-key-1","typ":"JWT"}'), '+/', '-_'), '=');

        $this->probe($header.'.'.rtrim(strtr(base64_encode('not json'), '+/', '-_'), '=').'.c2ln')->assertStatus(401);

        $contexts = $this->loggedContexts('warning', 'JWT rejected');
        $this->assertCount(1, $contexts);
        $this->assertIsString($contexts[0]['error'] ?? null);
        $this->assertNotSame('', $contexts[0]['error']);
    }

    // ---- validateOidcToken() ---------------------------------------------------------------------------

    public function test_a_missing_public_key_is_logged_with_its_path(): void
    {
        $token = $this->createTestTokenForUser($this->alice);

        foreach (['/nonexistent/oidc-public.pem', ''] as $path) {
            config(['jwt.oidc.public_key_path' => $path]);
            $this->forgetCapturedLogs();
            $this->probe($token)->assertStatus(401);
            $this->assertLoggedOnce('error', 'OIDC public key not found. Generate with: openssl genpkey -algorithm RSA ...', ['path' => $path]);
            // and validation stops there: nothing is read from the path
            $this->assertSame(['OIDC public key not found. Generate with: openssl genpkey -algorithm RSA ...'], $this->loggedMessages('error'), var_export($path, true));
        }

        // a path that is no string (a misconfiguration) is no key either, not a crash
        config(['jwt.oidc.public_key_path' => ['tests/fixtures/oidc-test-public.pem']]);
        $this->forgetCapturedLogs();
        $this->probe($token)->assertStatus(401);
        $this->assertLoggedOnce('error', 'OIDC public key not found. Generate with: openssl genpkey -algorithm RSA ...', ['path' => ['tests/fixtures/oidc-test-public.pem']]);
        $this->assertSame(['OIDC public key not found. Generate with: openssl genpkey -algorithm RSA ...'], $this->loggedMessages('error'), 'an array path');
    }

    public function test_an_empty_public_key_file_is_logged_with_its_path(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'oidc-empty-');
        try {
            config(['jwt.oidc.public_key_path' => $path]);
            $this->probe($this->createTestTokenForUser($this->alice))->assertStatus(401);
            $this->assertLoggedOnce('error', 'OIDC public key could not be read', ['path' => $path]);
            // and validation stops there: no key is made of the empty text
            $this->assertSame(['OIDC public key could not be read'], $this->loggedMessages('error'));
        } finally {
            @unlink($path);
        }
    }

    public function test_a_wrong_or_missing_issuer_or_audience_is_logged_with_what_the_token_carried(): void
    {
        $this->probe($this->signed($this->claims(['iss' => 'https://evil.example'])))->assertStatus(401);
        $this->assertLoggedOnce('warning', 'OIDC: Issuer mismatch', ['expected' => config('jwt.oidc.issuer'), 'actual' => 'https://evil.example']);

        $this->forgetCapturedLogs();
        $this->probe($this->signed($this->claims(['iss' => null])))->assertStatus(401);
        $this->assertLoggedOnce('warning', 'OIDC: Issuer mismatch', ['expected' => config('jwt.oidc.issuer'), 'actual' => 'missing']);

        $this->forgetCapturedLogs();
        $this->probe($this->signed($this->claims(['aud' => 'other-app'])))->assertStatus(401);
        $this->assertLoggedOnce('warning', 'OIDC JWT audience missing or mismatched', ['aud' => 'other-app']);

        $this->forgetCapturedLogs();
        $this->probe($this->signed($this->claims(['aud' => null])))->assertStatus(401);
        $this->assertLoggedOnce('warning', 'OIDC JWT audience missing or mismatched', ['aud' => 'missing']);
    }

    // ---- processValidatedPayload() -----------------------------------------------------------------------

    public function test_missing_claims_are_logged_by_name(): void
    {
        $this->probe($this->signed($this->claims(['sub' => null])))->assertStatus(401);
        $this->assertLoggedOnce('warning', 'JWT missing required claims', ['has_sub' => false, 'has_exp' => true]);

        $this->forgetCapturedLogs();
        $this->probe($this->signed($this->claims(['exp' => null])))->assertStatus(401);
        $this->assertLoggedOnce('warning', 'JWT missing required claims', ['has_sub' => true, 'has_exp' => false]);
    }

    public function test_limited_purpose_tokens_off_their_routes_are_logged_with_purpose_and_id(): void
    {
        $jti = (string) Str::uuid();
        $this->probe($this->signed($this->claims(['purpose' => 'recovery', 'jti' => $jti, 'sid' => null])))->assertStatus(401);
        $this->assertLoggedOnce('warning', 'JWT with limited purpose rejected for general API access', ['purpose' => 'recovery', 'jti' => $jti]);

        $this->forgetCapturedLogs();
        $response = $this->through('/api/passkeys/register/options', ['HTTP_AUTHORIZATION' => 'Bearer '.$this->signed($this->claims(['purpose' => 'admin', 'jti' => $jti, 'sid' => null]))]);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertLoggedOnce('warning', 'JWT with unknown purpose rejected', ['purpose' => 'admin', 'jti' => $jti]);
    }

    public function test_a_session_token_without_a_session_id_is_logged_with_its_id(): void
    {
        $jti = (string) Str::uuid();
        $this->probe($this->signed($this->claims(['sid' => null, 'jti' => $jti])))->assertStatus(401);

        $this->assertLoggedOnce('info', 'JWT without a session id (sid) refused', ['jti' => $jti]);
    }

    public function test_a_revoked_token_is_logged_with_its_id(): void
    {
        $jti = (string) Str::uuid();
        TokenRevocation::revoke($jti, 600);

        $this->probe($this->signed($this->claims(['jti' => $jti])))->assertStatus(401);

        $this->assertLoggedOnce('info', 'JWT token is revoked', ['jti' => $jti]);
    }

    public function test_a_subject_that_is_no_user_id_is_logged(): void
    {
        $this->probe($this->signed($this->claims(['sub' => 12345])))->assertStatus(401);

        $this->assertLoggedOnce('warning', 'JWT missing user identifier (user_id or sub)');
    }

    public function test_a_token_of_a_user_who_is_gone_is_refused_without_an_error_logged(): void
    {
        // a user deleted after the token was issued: an ordinary refusal, not a failure of ours, so
        // nothing at error level (with or without a partition claim)
        foreach (['a partition claim' => [], 'no partition claim' => ['partition_id' => null]] as $case => $override) {
            $this->forgetCapturedLogs();
            $this->probe($this->signed($this->claims(['sub' => 'user-audit-gone'] + $override)))->assertStatus(401);

            $this->assertSame([], $this->loggedMessages('error'), $case);
        }
    }

    public function test_a_token_from_before_the_session_cut_off_is_logged_with_its_user_and_id(): void
    {
        DB::table('identity_users')->where('record_id', $this->alice->record_id)
            ->update(['tokens_valid_after' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $jti = (string) Str::uuid();

        $this->probe($this->signed($this->claims(['jti' => $jti, 'iat' => time() - 600, 'nbf' => time() - 600])))->assertStatus(401);

        $this->assertLoggedOnce('info', 'JWT predates the user\'s session cut-off', ['user_id' => $this->alice->record_id, 'jti' => $jti]);
    }
}
