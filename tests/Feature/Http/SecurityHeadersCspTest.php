<?php

namespace NewSolari\Core\Tests\Feature\Http;

use Illuminate\Http\Request;
use NewSolari\Core\Security\SecurityHeadersMiddleware;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Core's Content-Security-Policy (SecurityHeadersMiddleware, every app's global middleware) names
 * no font host (B-31; CORE-6, coverage/core.md CORE-59): the SPA self-hosts Inter
 * (frontend/public/fonts) and the gateway's CSP (docker/bin/generate.py spa_csp) allows fonts
 * and styles from 'self' only. Core still allowed https://fonts.googleapis.com in style-src and
 * https://fonts.gstatic.com in font-src. Every other directive is as it was.
 */
class SecurityHeadersCspTest extends TestCase
{
    private const EXPECTED = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; font-src 'self'; "
        ."img-src 'self' data: https:; connect-src 'self' ws: wss:; frame-ancestors 'none'; base-uri 'self'; form-action 'self'";

    #[Test]
    public function test_the_policy_allows_styles_and_fonts_from_self_only_and_keeps_every_other_directive(): void
    {
        $response = (new SecurityHeadersMiddleware)->handle(Request::create('/api/anything'), fn (): Response => new Response('ok'));

        $this->assertSame(self::EXPECTED, $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('fonts.googleapis.com', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('fonts.gstatic.com', (string) $response->headers->get('Content-Security-Policy'));
    }

    #[Test]
    public function test_an_api_answer_carries_that_policy(): void
    {
        // any answer of the app passes the global middleware: a route that does not exist will do
        $response = $this->getJson('/api/zz-csp-probe-'.bin2hex(random_bytes(4)));

        $this->assertSame(self::EXPECTED, $response->headers->get('Content-Security-Policy'), 'status '.$response->status());
    }
}
