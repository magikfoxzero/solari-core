<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Http\Request;
use NewSolari\Core\Security\SecurityMiddleware;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * A request with no client address ($request->ip() === null: no REMOTE_ADDR) reached
 * isIpInList(string) as null, a TypeError, so every such request answered 500 — with or without
 * an IP list configured. It cannot be checked against a list, so it is refused whenever one is
 * configured (a deny list cannot rule it out, an allow list cannot admit it) and allowed only
 * when there are no lists at all.
 */
class SecurityMiddlewareNoClientIpTest extends TestCase
{
    /**
     * @param  list<string>  $blacklist
     * @param  list<string>  $whitelist
     */
    private function handleWithoutClientIp(array $blacklist, array $whitelist): Response
    {
        config(['security.ip_blacklist' => $blacklist, 'security.ip_whitelist' => $whitelist]);

        $request = Request::create('/api/notes', 'GET');
        $request->server->remove('REMOTE_ADDR');
        $this->assertNull($request->ip(), 'the request under test must have no client address');

        return (new SecurityMiddleware)->handle($request, fn () => response('passed'));
    }

    public function test_no_client_ip_is_refused_when_a_deny_list_is_configured(): void
    {
        $this->assertSame(403, $this->handleWithoutClientIp(['203.0.113.0/24'], [])->getStatusCode());
    }

    public function test_no_client_ip_is_refused_when_an_allow_list_is_configured(): void
    {
        $this->assertSame(403, $this->handleWithoutClientIp([], ['10.0.0.0/8'])->getStatusCode());
    }

    public function test_no_client_ip_is_refused_when_both_lists_are_configured(): void
    {
        $this->assertSame(403, $this->handleWithoutClientIp(['203.0.113.0/24'], ['10.0.0.0/8'])->getStatusCode());
    }

    public function test_no_client_ip_is_allowed_when_no_list_is_configured(): void
    {
        $response = $this->handleWithoutClientIp([], []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('passed', $response->getContent());
    }

    public function test_a_listed_client_ip_is_still_refused_and_an_unlisted_one_allowed(): void
    {
        config(['security.ip_blacklist' => ['203.0.113.0/24'], 'security.ip_whitelist' => []]);
        $middleware = new SecurityMiddleware;

        $denied = Request::create('/api/notes', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']);
        $allowed = Request::create('/api/notes', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.7']);

        $this->assertSame(403, $middleware->handle($denied, fn () => response('passed'))->getStatusCode());
        $this->assertSame(200, $middleware->handle($allowed, fn () => response('passed'))->getStatusCode());
    }
}
