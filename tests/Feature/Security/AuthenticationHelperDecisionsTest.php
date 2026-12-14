<?php

namespace NewSolari\Core\Tests\Feature\Security;

require_once __DIR__.'/../../Support/CapturesLogs.php';

use Firebase\JWT\JWT;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Security\AuthenticationMiddleware;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;
use Tests\Traits\CreatesRS256Tokens;

/**
 * The access decisions AuthenticationMiddleware takes in its helpers, each pinned through
 * handle() as a request sees it. MUT8-CORE, 2026-12-12 (the helpers were outside the mutation
 * scope; "method scopes must not hide access decisions").
 *
 *  - Must change password: the flag as stored refuses when it is true, 1 or '1' (a user model
 *    without the identity model's bool cast reads the raw column) and nothing else; the refusal
 *    is logged with the user and the path. refuseUntilPasswordChanged() stays callable by a
 *    subclass: identity's own AuthenticationMiddleware applies it on its test-helper path.
 *  - A system user whose home partition is gone may still end their own sessions - POST
 *    api/auth/logout and api/auth/logout-everywhere - and nothing else: the same path by GET, and
 *    any other POST, are refused 404 'Partition not found'.
 *  - An empty home partition id is no home partition, even if a partition row with an empty id
 *    exists (a raw row: the guard does not depend on ids being generated).
 *  - Counted token failures for an IP start at 1 in a window of 300 seconds from the first; a
 *    cache store whose increment fails counts nothing and logs the count as the integer 0.
 */
class AuthenticationHelperDecisionsTest extends TestCase
{
    use CapturesLogs;
    use CreatesRS256Tokens;
    use RefreshDatabase;

    private const TOKEN_KEY = 'token_validation_127.0.0.1';

    private const MUST_CHANGE = 'Request refused: the account must change its password first';

    private IdentityPartition $home;

    private IdentityUser $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->home = IdentityPartition::create(['record_id' => 'partition-helper-home', 'name' => 'Helper home', 'is_active' => true]);
        $this->admin = IdentityUser::create([
            'record_id' => 'user-helper-admin', 'partition_id' => $this->home->record_id, 'username' => 'helperadmin',
            'email' => 'helperadmin@test.com', 'password_hash' => 'AdminPassword123!', 'is_active' => true,
        ]);
        $this->admin->setSystemUser(true);

        $this->captureLogs();
    }

    // ---- must change password ------------------------------------------------------------------

    public function test_the_must_change_flag_refuses_as_true_one_or_the_string_one_and_as_nothing_else(): void
    {
        foreach ([true, 1, '1'] as $flag) {
            $this->forgetCapturedLogs();
            [$response, $calls] = $this->asUser($this->uncastUser($flag), 'GET', '/api/notes');

            $label = var_export($flag, true);
            $this->assertSame(403, $response->getStatusCode(), "flag $label");
            $this->assertSame(0, $calls, "flag $label");
            $body = json_decode((string) $response->getContent(), true);
            $this->assertSame(true, $body[AuthenticationMiddleware::PASSWORD_CHANGE_REQUIRED] ?? null, "flag $label");
            $this->assertLoggedOnce('info', self::MUST_CHANGE, ['user_id' => 'user-helper-uncast', 'path' => 'api/notes']);
        }

        foreach ([false, 0, '0', null, 2, 'true', ''] as $flag) {
            $this->forgetCapturedLogs();
            [$response, $calls] = $this->asUser($this->uncastUser($flag), 'GET', '/api/notes');

            $label = var_export($flag, true);
            $this->assertSame(200, $response->getStatusCode(), "flag $label");
            $this->assertSame(1, $calls, "flag $label");
            $this->assertNotLogged(self::MUST_CHANGE);
        }
    }

    public function test_a_subclass_can_apply_the_must_change_refusal(): void
    {
        $middleware = new class extends AuthenticationMiddleware
        {
            public function refusalFor(Request $request, IdentityUserContract $user): ?JsonResponse
            {
                return $this->refuseUntilPasswordChanged($request, $user);
            }
        };
        $user = $this->uncastUser(true);

        $refused = $middleware->refusalFor(Request::create('/api/notes', 'GET'), $user);
        $this->assertNotNull($refused);
        $this->assertSame(403, $refused->getStatusCode());
        $this->assertNull($middleware->refusalFor(Request::create('/api/auth/me', 'GET'), $user), 'reading the own account stays open');
        $this->assertNull($middleware->refusalFor(Request::create('/api/notes', 'GET'), $this->uncastUser(false)));
    }

    // ---- a system user whose home partition is gone ------------------------------------------------

    public function test_a_system_user_whose_home_partition_is_gone_may_only_end_their_own_sessions(): void
    {
        $token = $this->createTestTokenForUser($this->admin);
        DB::table('identity_partitions')->where('record_id', $this->home->record_id)->update(['deleted' => true]);

        foreach (['/api/auth/logout', '/api/auth/logout-everywhere'] as $uri) {
            [$response, $calls] = $this->bearer($token, 'POST', $uri);
            $this->assertSame(200, $response->getStatusCode(), "POST $uri");
            $this->assertSame(1, $calls, "POST $uri");
        }

        foreach ([['GET', '/api/auth/logout-everywhere'], ['GET', '/api/auth/logout'], ['POST', '/api/notes']] as [$method, $uri]) {
            [$response, $calls] = $this->bearer($token, $method, $uri);
            $this->assertSame(404, $response->getStatusCode(), "$method $uri");
            $this->assertSame('Partition not found', json_decode((string) $response->getContent(), true)['result'] ?? null, "$method $uri");
            $this->assertSame(0, $calls, "$method $uri");
        }
    }

    public function test_an_empty_home_partition_id_is_no_home_partition_even_if_a_row_has_an_empty_id(): void
    {
        $token = $this->createTestTokenForUser($this->admin);
        IdentityPartition::create(['record_id' => 'partition-helper-blank', 'name' => 'Blank id', 'is_active' => true]);
        DB::table('identity_partitions')->where('record_id', 'partition-helper-blank')->update(['record_id' => '']);
        DB::table('identity_users')->where('record_id', $this->admin->record_id)->update(['partition_id' => '']);
        $this->assertSame(1, DB::table('identity_partitions')->where('record_id', '')->count(), 'the row with an empty id is there');

        [$response, $calls] = $this->bearer($token, 'GET', '/api/notes');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Partition not found', json_decode((string) $response->getContent(), true)['result'] ?? null);
        $this->assertSame(0, $calls);
    }

    // ---- counted token failures ---------------------------------------------------------------------

    public function test_counted_token_failures_start_at_one_in_a_window_of_three_hundred_seconds(): void
    {
        $this->travelTo(Carbon::parse('2026-12-12 08:00:00'));
        $forged = $this->forgedToken();

        $this->assertSame(401, $this->bearer($forged, 'GET', '/api/notes')[0]->getStatusCode());
        $this->assertSame(1, Cache::get(self::TOKEN_KEY), 'the first counted failure is 1');
        $this->assertLoggedOnce('warning', 'Token validation attempt failed', ['reason' => 'signature', 'attempts' => 1]);

        $this->travel(299)->seconds();
        $this->bearer($forged, 'GET', '/api/notes');
        $this->assertSame(2, Cache::get(self::TOKEN_KEY), '299 s after the first failure the window is open');

        $this->travel(1)->seconds();
        $this->bearer($forged, 'GET', '/api/notes');
        $this->assertSame(1, Cache::get(self::TOKEN_KEY), '300 s after the first failure a new window counts from 1');
    }

    public function test_a_failed_cache_increment_counts_nothing_and_logs_the_integer_zero(): void
    {
        Cache::extend('increment-fails', fn ($app) => Cache::repository(new class extends ArrayStore
        {
            public function increment($key, $value = 1)
            {
                return str_starts_with((string) $key, 'token_validation_') ? false : parent::increment($key, $value);
            }
        }));
        config(['cache.stores.increment-fails' => ['driver' => 'increment-fails']]);
        Cache::setDefaultDriver('increment-fails');

        [$response, $calls] = $this->bearer($this->forgedToken(), 'GET', '/api/notes');

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(0, $calls);
        $this->assertLoggedOnce('warning', 'Token validation attempt failed', ['reason' => 'signature', 'attempts' => 0]);
    }

    // ---- helpers ------------------------------------------------------------------------------------

    /** An identity user whose password_change_required is read as stored (no bool cast). */
    private function uncastUser(mixed $flag): IdentityUser
    {
        $user = new class extends IdentityUser
        {
            public function getCasts()
            {
                $casts = parent::getCasts();
                unset($casts['password_change_required']);

                return $casts;
            }
        };
        $user->forceFill([
            'record_id' => 'user-helper-uncast', 'partition_id' => $this->home->record_id, 'is_system_user' => false,
            'is_active' => true, 'password_change_required' => $flag,
        ]);

        return $user;
    }

    /** A token with our claims signed by a key that is not the issuer's: a counted 'signature' failure. */
    private function forgedToken(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        $now = time();

        return JWT::encode([
            'iss' => config('jwt.oidc.issuer'), 'aud' => 'solari', 'iat' => $now, 'nbf' => $now, 'exp' => $now + 600,
            'jti' => 'jti-helper', 'sid' => 'sid-helper', 'sub' => $this->admin->record_id,
        ], $private, 'RS256', config('jwt.oidc.key_id', 'test-key-1'));
    }

    /**
     * The middleware alone on $method $uri as the already-authenticated $user (the test-helper
     * path: the must-change refusal applies there as on the token path).
     *
     * @return array{0: Response, 1: int} the answer, and how often the next handler ran
     */
    private function asUser(IdentityUser $user, string $method, string $uri): array
    {
        $request = Request::create($uri, $method);
        $request->attributes->set('authenticated_user', $user);

        return $this->handled($request);
    }

    /** @return array{0: Response, 1: int} */
    private function bearer(string $token, string $method, string $uri): array
    {
        return $this->handled(Request::create($uri, $method, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]));
    }

    /** @return array{0: Response, 1: int} */
    private function handled(Request $request): array
    {
        app()->instance('request', $request);
        Auth::forgetGuards();
        $calls = 0;

        $response = (new AuthenticationMiddleware)->handle($request, function () use (&$calls): Response {
            $calls++;

            return response()->json(['ok' => true]);
        });

        return [$response, $calls];
    }
}
