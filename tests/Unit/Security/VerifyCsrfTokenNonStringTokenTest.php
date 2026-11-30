<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use NewSolari\Core\Security\VerifyCsrfToken;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Only a string is a CSRF token. A cookie sent as XSRF-TOKEN[]=... is an array in Laravel's
 * cookie bag; getAllCookieValues() pushed it into the token list and handle() passed it to
 * hash_equals() — a TypeError, so the request answered 500 instead of 403.
 */
class VerifyCsrfTokenNonStringTokenTest extends TestCase
{
    /** @param array<string, mixed> $cookies */
    private function postThroughCsrf(array $cookies, ?string $headerToken): Response
    {
        // no raw Cookie header: the middleware reads the (already decrypted) cookie bag
        $request = Request::create('/api/notes', 'POST', [], ['solari_access_token' => 'jwt'] + $cookies);
        if ($headerToken !== null) {
            $request->headers->set('X-XSRF-TOKEN', $headerToken);
        }

        return (new VerifyCsrfToken)->handle($request, fn () => response('passed'));
    }

    /** the X-XSRF-TOKEN header the SPA sends: the encrypted cookie value, with Laravel's prefix */
    private function headerFor(string $token): string
    {
        return Crypt::encrypt(CookieValuePrefix::create('XSRF-TOKEN', Crypt::getKey()).$token, false);
    }

    public function test_an_array_cookie_is_not_a_token(): void
    {
        $response = $this->postThroughCsrf(['XSRF-TOKEN' => ['csrf-token-1']], $this->headerFor('csrf-token-1'));

        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_a_nested_array_cookie_is_not_a_token(): void
    {
        $response = $this->postThroughCsrf(['XSRF-TOKEN' => ['a' => ['csrf-token-1']]], $this->headerFor('csrf-token-1'));

        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_a_string_cookie_matching_the_header_still_passes(): void
    {
        $response = $this->postThroughCsrf(['XSRF-TOKEN' => 'csrf-token-1'], $this->headerFor('csrf-token-1'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('passed', $response->getContent());
    }

    public function test_a_string_cookie_not_matching_the_header_is_refused(): void
    {
        $response = $this->postThroughCsrf(['XSRF-TOKEN' => 'csrf-token-1'], $this->headerFor('csrf-token-2'));

        $this->assertSame(403, $response->getStatusCode());
    }
}
