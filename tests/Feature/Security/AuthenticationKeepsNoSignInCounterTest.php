<?php

namespace NewSolari\Core\Tests\Feature\Security;

require_once __DIR__.'/../../Support/CapturesLogs.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use NewSolari\Core\Security\AuthenticationMiddleware;
use NewSolari\Core\Tests\Support\CapturesLogs;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Sign-in and token refresh are limited per client address by identity's route throttles, in
 * webos and in the standalone identity service alike (webos/tests/Feature/Security/
 * SignInRoutesAreRateLimitedTest, modules/identity/service/tests/Feature/
 * SignInRoutesAreRateLimitedTest), and no sign-in route passes AuthenticationMiddleware. Its own
 * attempts limit (5 a minute on paths `Request::is()` read as '/api/auth/login' or
 * '/api/auth/refresh' written with a leading slash, so only '/%2Fapi/auth/login') limited nothing
 * real and was removed (MUT8-CORE, 2026-12-12, the owner's decision through the coordinator). A
 * request without a credential is refused alike on every path, however often it comes: 401, no
 * counter, no Retry-After, no sign-in attempt logged.
 */
class AuthenticationKeepsNoSignInCounterTest extends TestCase
{
    use CapturesLogs;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->captureLogs();
    }

    public function test_a_request_without_a_credential_is_refused_alike_however_often_on_any_path(): void
    {
        foreach (['/%2Fapi/auth/login', '/%2Fapi/auth/refresh', '/api/modules/frontend-manifest', '/api/auth/me'] as $uri) {
            for ($n = 1; $n <= 7; $n++) {
                $request = Request::create($uri, 'POST');
                app()->instance('request', $request);
                Auth::forgetGuards();
                $calls = 0;

                $response = (new AuthenticationMiddleware)->handle($request, function () use (&$calls): Response {
                    $calls++;

                    return response()->json(['ok' => true]);
                });

                $this->assertSame(401, $response->getStatusCode(), "$uri request $n");
                $body = json_decode((string) $response->getContent(), true);
                $this->assertSame('Authentication failed: Invalid credentials', $body['result'] ?? null, "$uri request $n");
                $this->assertNull($response->headers->get('Retry-After'), "$uri request $n");
                $this->assertSame(0, $calls);
            }
        }

        $this->assertNull(Cache::get('auth_attempts_127.0.0.1'), 'no sign-in counter');
        $this->assertNotLogged('Failed authentication attempt');
        $this->assertNotLogged('Rate limit exceeded for authentication');
    }
}
