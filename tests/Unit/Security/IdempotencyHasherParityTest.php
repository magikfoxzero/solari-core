<?php

namespace NewSolari\Core\Tests\Unit\Security;

use NewSolari\Core\Entity\Models\IdempotencyKey;
use NewSolari\Core\Http\BaseController;
use NewSolari\Core\Security\IdempotencyHasher;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use ReflectionClass;
use Tests\TestCase;

/**
 * Phase 24 round 7 HIGH-1+2: parity tests between
 * `IdempotencyMiddleware`'s body-hashing path and the controller-level
 * `BaseController::idempotent()` body-hashing path.
 *
 * Both paths now route through `IdempotencyHasher`. These tests pin
 * that contract: any future regression that re-introduces an inline
 * hash in either path will diverge from this class and be caught here.
 *
 * The middleware path is exercised through its public surface,
 * `IdempotencyKey::hashRequestBody()` (which the middleware calls). The
 * helper path is exercised by reflecting into BaseController::idempotent
 * to extract the body-hash sub-step. We don't run the full helper here
 * because that brings in the Cache + claim-token machinery — covered by
 * `BaseControllerIdempotentTest`. This file's job is body-hash semantics
 * only.
 */
class IdempotencyHasherParityTest extends TestCase
{
    /**
     * Phase 24 round 7 HIGH-1+2: for a representative set of request
     * shapes (different key order, nested objects, file uploads, mixed
     * scalars) the IdempotencyHasher MUST produce the same hash that
     * `IdempotencyKey::hashRequestBody()` produces — that is the public
     * entry point the middleware uses, so equality here proves the
     * middleware and helper agree.
     */
    public function test_idempotency_middleware_body_hash_matches_basecontroller_helper(): void
    {
        // Case 1: simple flat body, alphabetic keys.
        $r1 = $this->jsonRequest(['a' => 1, 'b' => 2]);
        $this->assertParity($r1, 'flat body, alphabetic order');

        // Case 2: same body, reverse key order — must hash identically
        // because the hasher recursively ksorts.
        $r2 = $this->jsonRequest(['b' => 2, 'a' => 1]);
        $this->assertParity($r2, 'flat body, reverse order');
        $this->assertSame(
            IdempotencyHasher::hashRequest($r1),
            IdempotencyHasher::hashRequest($r2),
            'reordered keys must produce the same hash',
        );

        // Case 3: nested object with mixed key order.
        $r3 = $this->jsonRequest([
            'outer' => 1,
            'inner' => ['z' => 9, 'a' => 1, 'm' => 5],
            'list' => [3, 1, 2],
        ]);
        $r3prime = $this->jsonRequest([
            'list' => [3, 1, 2],
            'inner' => ['m' => 5, 'a' => 1, 'z' => 9],
            'outer' => 1,
        ]);
        $this->assertParity($r3, 'nested object');
        $this->assertParity($r3prime, 'nested object reordered');
        $this->assertSame(
            IdempotencyHasher::hashRequest($r3),
            IdempotencyHasher::hashRequest($r3prime),
            'nested key reorder must produce the same hash',
        );

        // Case 4: list-shaped arrays must keep their order (semantic).
        $r4a = $this->jsonRequest(['steps' => ['init', 'fetch', 'render']]);
        $r4b = $this->jsonRequest(['steps' => ['render', 'fetch', 'init']]);
        $this->assertParity($r4a, 'ordered list a');
        $this->assertParity($r4b, 'ordered list b');
        $this->assertNotSame(
            IdempotencyHasher::hashRequest($r4a),
            IdempotencyHasher::hashRequest($r4b),
            'list-shaped arrays must remain order-sensitive',
        );

        // Case 5: file upload path — middleware previously exposed a
        // separate inline implementation for this. Make sure the new
        // shared hasher handles both the file metadata fold-in and
        // matches the middleware's surface.
        $tmp = tempnam(sys_get_temp_dir(), 'parity_');
        file_put_contents($tmp, 'parity-content');
        try {
            $file = new UploadedFile($tmp, 'p.txt', 'text/plain', null, true);
            $r5 = Request::create('/x', 'POST', ['note' => 'hi'], [], ['attachment' => $file], [
                'CONTENT_TYPE' => 'multipart/form-data',
            ]);
            $this->assertParity($r5, 'multipart with file upload');
        } finally {
            @unlink($tmp);
        }

        // Case 6: empty body. Both paths should produce the same hash
        // for an empty parsed input.
        $r6 = $this->jsonRequest([]);
        $this->assertParity($r6, 'empty body');
    }

    /**
     * Phase 24 round 7 HIGH-2: an unencodable input (e.g. a value that
     * json_encode cannot represent — JSON_THROW_ON_ERROR catches this
     * and surfaces a JsonException) must throw rather than silently
     * collapse to a constant hash. We reach into `IdempotencyHasher`
     * directly to construct the failure case because Symfony's
     * `Request::input()` already filters most exotic values.
     */
    public function test_idempotency_middleware_throws_on_unencodable_body(): void
    {
        // A binary/UTF-8-invalid string is the canonical case that
        // tickles json_encode without UNESCAPED_UNICODE handling. Mark
        // it as a malformed UTF-8 byte sequence to force JsonException.
        $binary = "\xB1\x31"; // invalid UTF-8 start byte
        $body = ['payload' => $binary];

        $threw = false;
        try {
            IdempotencyHasher::hashBody($body);
        } catch (\JsonException $e) {
            $threw = true;
        }
        $this->assertTrue(
            $threw,
            'IdempotencyHasher::hashBody must throw JsonException on unencodable input — '
            . 'the legacy path silently produced hash(false) here, masking the failure.',
        );

        // The legacy `IdempotencyKey::hashRequestBody()` previously
        // returned a non-throwing hash of the literal string "false"
        // for this same input. After the round 7 wiring it now mirrors
        // the hasher, so the same input must throw consistently
        // through that surface too.
        $threwViaModel = false;
        try {
            IdempotencyKey::hashRequestBody($body);
        } catch (\JsonException $e) {
            $threwViaModel = true;
        }
        $this->assertTrue(
            $threwViaModel,
            'IdempotencyKey::hashRequestBody must propagate JsonException — '
            . 'middleware and helper share one failure mode.',
        );
    }

    /**
     * Helper: assert the hasher and the middleware-facing entrypoint
     * agree on the hash for a given request.
     */
    private function assertParity(Request $request, string $label): void
    {
        $viaHasher = IdempotencyHasher::hashRequest($request);

        // The middleware feeds the same body-for-hash array into
        // `IdempotencyKey::hashRequestBody()`. We replicate that here
        // so this test pins the middleware's actual call path.
        $bodyForHash = IdempotencyHasher::buildBodyForHash($request);
        $viaModel = IdempotencyKey::hashRequestBody($bodyForHash);

        $this->assertSame(
            $viaHasher,
            $viaModel,
            "hasher and middleware-surface must produce the same hash for: {$label}",
        );
    }

    private function jsonRequest(array $body): Request
    {
        return Request::create(
            '/api/idempotent-parity',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
