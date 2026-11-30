<?php

namespace NewSolari\Core\Tests\Unit\Http;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\BaseController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Phase 24 — race-loser fix for BaseController::idempotent().
 *
 * The legacy implementation used `Cache::has()` followed by `Cache::put()`
 * which left a TOCTOU window where two concurrent retries with the same
 * Idempotency-Key could both pass the gate and both run the closure. The
 * Phase 24 fix uses `Cache::add()` to atomically claim the slot, so only
 * one closure ever runs per (key, user, path) tuple within the TTL window.
 *
 * These tests use the `array` cache driver (configured in phpunit.xml) which
 * implements `add()` with the same atomic semantics as Redis SETNX —
 * sufficient to exercise the claim/loser path.
 */
class BaseControllerIdempotentTest extends TestCase
{
    private BaseController $controller;

    private ReflectionMethod $idempotent;

    /** @var array<int, string> */
    private array $savedTrustedProxies = [];

    private int $savedTrustedHeaderSet = -1;

    /** The forwarded headers bootstrap/app.php trusts from TRUSTED_PROXIES. */
    private const FORWARDED_HEADERS = Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_HOST
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO
        | Request::HEADER_X_FORWARDED_AWS_ELB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controller = new BaseController();
        $this->idempotent = new ReflectionMethod(BaseController::class, 'idempotent');
        $this->idempotent->setAccessible(true);

        // Make sure no key bleeds between tests.
        Cache::flush();

        // Symfony's trusted-proxy list is static, process-wide state. Any earlier test that
        // sent a request through the TrustProxies middleware leaves TRUSTED_PROXIES (127.0.0.1
        // in webos/.env) set, which changes what $request->ip() returns for the requests built
        // here: the XFF test below passed alone and failed in the full suite. Start every test
        // from "no trusted proxies"; tests that need a trusted proxy set it themselves.
        $this->savedTrustedProxies = Request::getTrustedProxies();
        $this->savedTrustedHeaderSet = Request::getTrustedHeaderSet();
        Request::setTrustedProxies([], self::FORWARDED_HEADERS);
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies($this->savedTrustedProxies, $this->savedTrustedHeaderSet);

        parent::tearDown();
    }

    private function makeRequest(
        ?string $key,
        ?IdentityUserContract $user = null,
        string $path = 'shop/buy',
        string $method = 'POST',
        ?string $body = null,
        ?string $partitionId = null,
        string $queryString = '',
    ): Request {
        $headers = [];
        if ($key !== null) {
            $headers['Idempotency-Key'] = $key;
        }
        if ($partitionId !== null) {
            $headers['X-Partition-ID'] = $partitionId;
        }

        $uri = '/api/' . $path . ($queryString !== '' ? '?' . $queryString : '');

        $server = array_merge(
            ['REQUEST_URI' => $uri],
            collect($headers)->mapWithKeys(fn ($v, $k) => ['HTTP_' . strtoupper(str_replace('-', '_', $k)) => $v])->toArray(),
        );

        if ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }

        $request = Request::create(
            $uri,
            $method,
            [],
            [],
            [],
            $server,
            $body,
        );

        if ($user !== null) {
            $request->attributes->set('authenticated_user', $user);
        }

        return $request;
    }

    private function fakeUser(string $id = 'user-test-1'): IdentityUserContract
    {
        return new class($id) implements IdentityUserContract {
            public function __construct(private string $id) {}

            public function hasPermission(string $permission): bool { return false; }
            public function isPartitionAdmin(?string $partitionId = null): bool { return false; }
            public function authenticate(string $password): bool { return false; }
            public function getAuthPassword(): string { return ''; }
            public function partitions(): mixed { return null; }
            public function getAdminPartitionIds(): array { return []; }
            public function needsEmailVerification(): bool { return false; }
            public function getRecordId(): string { return $this->id; }
            public function getEmail(): ?string { return null; }
            public function getUsername(): string { return 'fake'; }
            public function getFirstName(): ?string { return null; }
            public function getLastName(): ?string { return null; }
            public function getDisplayName(): string { return 'fake'; }
            public function getPartitionId(): ?string { return null; }
            public function isSystemUser(): bool { return false; }
            public function isActive(): bool { return true; }
            public function getCreatedAt(): ?\Carbon\CarbonInterface { return null; }
            public function getGroupIds(): array { return []; }
            public function load($relations): static { return $this; }
        };
    }

    private function callIdempotent(Request $request, \Closure $fn): Response
    {
        return $this->idempotent->invoke($this->controller, $request, $fn);
    }

    /**
     * Phase 24 round 4/5: cache key now includes method + body hash + partition
     * + query string. The body hash now mirrors IdempotencyMiddleware semantics
     * (parsed all() → json_encode with UNESCAPED_SLASHES|UNESCAPED_UNICODE,
     * NOT raw $request->getContent()). This helper mirrors the
     * BaseController::idempotent() formula so tests can pre-seed / inspect
     * the slot without duplicating the derivation.
     *
     * @param  array  $parsedBody  parsed body (mirrors $request->all())
     */
    private function cacheKeyFor(
        string $idempotencyKey,
        string $identityFragment,
        string $path,
        string $method = 'POST',
        array $parsedBody = [],
        string $partitionId = '',
        string $queryString = '',
    ): string {
        // Phase 24 round 6 MAJOR-1 + MAJOR-3: body hash now built with
        // JSON_THROW_ON_ERROR and the body is recursively ksort-ed so the
        // hash is genuinely order-insensitive. The production helper
        // additionally folds upload metadata into the body but tests here
        // exercise no-upload paths so the parsed body alone is sufficient.
        $sort = function (array &$a) use (&$sort): void {
            if (!array_is_list($a)) {
                ksort($a);
            }
            foreach ($a as &$v) {
                if (is_array($v)) {
                    $sort($v);
                }
            }
        };
        $sort($parsedBody);
        $bodyHash = hash('sha256', json_encode(
            $parsedBody,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));

        // Phase 24 round 6 MAJOR-3: query string is now normalised
        // (parse_str + ksort + http_build_query) before being mixed into
        // the cache key. Mirror that here so test pre-seeds match.
        parse_str($queryString, $queryArr);
        ksort($queryArr);
        $queryNormalized = http_build_query($queryArr);

        return 'idempotent:' . hash('sha256', implode(':', [
            $idempotencyKey,
            $identityFragment,
            $partitionId,
            strtoupper($method),
            $path,
            $queryNormalized,
            $bodyHash,
        ]));
    }

    public function test_no_idempotency_key_runs_closure_without_caching(): void
    {
        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            return new JsonResponse(['ok' => true], 200);
        };

        $req = $this->makeRequest(null);

        $first = $this->callIdempotent($req, $fn);
        $second = $this->callIdempotent($req, $fn);

        $this->assertSame(2, $calls, 'closure should run every time when no header is present');
        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame(200, $second->getStatusCode());
    }

    public function test_replays_cached_response_for_same_key(): void
    {
        $user = $this->fakeUser();
        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            return new JsonResponse(['hit' => $calls], 200);
        };

        $req = $this->makeRequest('key-replay-1', $user);

        $first = $this->callIdempotent($req, $fn);
        $second = $this->callIdempotent($req, $fn);

        $this->assertSame(1, $calls, 'closure must only run for the winner');
        $this->assertSame($first->getContent(), $second->getContent(), 'replay must match winner body');
        $this->assertSame(200, $second->getStatusCode());
    }

    /**
     * Phase 24 race-loser: when the slot is already claimed (sentinel still
     * `pending`, no completed result yet), a concurrent retry must NOT run
     * the closure. It receives a 409 + Retry-After so the client can come
     * back and pick up the cached response.
     */
    public function test_race_loser_gets_409_while_winner_is_running(): void
    {
        $user = $this->fakeUser();

        // Pre-seed the cache with the same `pending` sentinel the winner
        // would have just written. This simulates Request B arriving after
        // Request A claimed the slot but before it finished executing.
        $cacheKey = $this->cacheKeyFor('race-key-1', $user->getRecordId(), 'api/shop/buy');
        Cache::put($cacheKey, ['status' => 'pending', 'claimed_at' => now()->toIso8601String()], 60);

        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            return new JsonResponse(['should-not-run' => true], 200);
        };

        $req = $this->makeRequest('race-key-1', $user, 'shop/buy');
        $response = $this->callIdempotent($req, $fn);

        $this->assertSame(0, $calls, 'closure must not run for the race-loser');
        $this->assertSame(409, $response->getStatusCode());
        // Phase 24 antagonist MINOR: Retry-After is jittered between 1 and 3
        // seconds to avoid thundering-herd retries.
        $retryAfter = $response->headers->get('Retry-After');
        $this->assertNotNull($retryAfter);
        $this->assertContains($retryAfter, ['1', '2', '3'], 'Retry-After must be a jittered integer 1..3');
        $body = json_decode($response->getContent(), true);
        $this->assertFalse($body['value']);
        $this->assertSame(409, $body['code']);
    }

    /**
     * Phase 24 antagonist MAJOR-1: when the winner is killed mid-execution
     * (PHP fatal, FPM worker kill, OOM) the `pending` sentinel must NOT
     * sit in cache for the full replay TTL — that would block all retries
     * with 409 for 10 minutes. The fix uses a short claim window so retries
     * can re-claim the slot within seconds.
     */
    public function test_pending_sentinel_uses_short_ttl_so_killed_winner_does_not_stick(): void
    {
        $user = $this->fakeUser();
        $req = $this->makeRequest('short-ttl-key', $user, 'shop/buy');
        $cacheKey = $this->cacheKeyFor('short-ttl-key', $user->getRecordId(), 'api/shop/buy');

        // Simulate a winner that *just* claimed the slot but hasn't returned.
        // We use the same TTL the production helper uses for the pending
        // sentinel — 30 seconds — so this test pins the contract.
        \Illuminate\Support\Facades\Cache::add(
            $cacheKey,
            ['status' => 'pending', 'claimed_at' => now()->toIso8601String()],
            30,
        );

        // The behavioural guarantee we care about: once the sentinel
        // expires, a fresh `add()` must succeed. Force-expire by forgetting
        // the key (simulating TTL elapse after a process kill) and verify
        // the next caller can claim it without having to wait the full
        // 10 min replay TTL.
        \Illuminate\Support\Facades\Cache::forget($cacheKey);

        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            return new JsonResponse(['recovered' => true], 200);
        };

        $response = $this->callIdempotent($req, $fn);

        $this->assertSame(1, $calls, 'next request after pending TTL elapse must be able to run');
        $this->assertSame(200, $response->getStatusCode());

        // And once the winner completes, the slot widens to the full TTL —
        // a follow-up retry with the same key must replay, not re-run.
        $replay = $this->callIdempotent($req, $fn);
        $this->assertSame(1, $calls, 'follow-up replay must NOT re-run the closure');
        $this->assertSame(200, $replay->getStatusCode());
        $this->assertSame(['recovered' => true], json_decode($replay->getContent(), true));
    }

    /**
     * Phase 24 antagonist MAJOR-2: two unauthenticated requests with the
     * same Idempotency-Key value but from different remote IPs MUST NOT
     * collide. Previously both fell into a shared `userId = 'anon'`
     * namespace, so request B would replay request A's response.
     */
    public function test_anon_requests_with_same_key_from_different_ips_do_not_collide(): void
    {
        $callsA = 0;
        $callsB = 0;

        $fnA = function () use (&$callsA) {
            $callsA++;
            return new JsonResponse(['from' => 'A'], 200);
        };
        $fnB = function () use (&$callsB) {
            $callsB++;
            return new JsonResponse(['from' => 'B'], 200);
        };

        $reqA = Request::create('/api/public/something', 'POST', [], [], [], [
            'REQUEST_URI' => '/api/public/something',
            'HTTP_IDEMPOTENCY_KEY' => 'shared-anon-key',
            'REMOTE_ADDR' => '10.0.0.1',
        ]);
        $reqB = Request::create('/api/public/something', 'POST', [], [], [], [
            'REQUEST_URI' => '/api/public/something',
            'HTTP_IDEMPOTENCY_KEY' => 'shared-anon-key',
            'REMOTE_ADDR' => '10.0.0.2',
        ]);

        $respA = $this->callIdempotent($reqA, $fnA);
        $respB = $this->callIdempotent($reqB, $fnB);

        $this->assertSame(1, $callsA, 'request A closure must run independently');
        $this->assertSame(1, $callsB, 'request B closure must run independently — separate IP, separate slot');
        $this->assertSame(['from' => 'A'], json_decode($respA->getContent(), true));
        $this->assertSame(['from' => 'B'], json_decode($respB->getContent(), true));

        // And both must replay correctly per-IP — cross-replay would mean
        // the keys collided.
        $replayA = $this->callIdempotent($reqA, function () {
            $this->fail('replay A must not re-run');
        });
        $replayB = $this->callIdempotent($reqB, function () {
            $this->fail('replay B must not re-run');
        });
        $this->assertSame(['from' => 'A'], json_decode($replayA->getContent(), true));
        $this->assertSame(['from' => 'B'], json_decode($replayB->getContent(), true));
    }

    public function test_failed_response_releases_the_slot_for_retry(): void
    {
        $user = $this->fakeUser();
        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            $code = $calls === 1 ? 500 : 200;
            return new JsonResponse(['try' => $calls], $code);
        };

        $req = $this->makeRequest('release-key', $user);

        $first = $this->callIdempotent($req, $fn);
        $second = $this->callIdempotent($req, $fn);

        $this->assertSame(500, $first->getStatusCode(), 'first call returns the failure');
        $this->assertSame(200, $second->getStatusCode(), 'retry should re-run after a non-2xx');
        $this->assertSame(2, $calls, 'closure ran twice because failure released the slot');
    }

    public function test_thrown_exception_releases_the_slot_for_retry(): void
    {
        $user = $this->fakeUser();
        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                throw new \RuntimeException('boom');
            }
            return new JsonResponse(['ok' => true], 200);
        };

        $req = $this->makeRequest('throw-key', $user);

        $threw = false;
        try {
            $this->callIdempotent($req, $fn);
        } catch (\RuntimeException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'exception must propagate to existing handlers');

        $second = $this->callIdempotent($req, $fn);
        $this->assertSame(200, $second->getStatusCode(), 'retry should run after exception released the slot');
        $this->assertSame(2, $calls);
    }

    /**
     * Phase 24 round 3 MAJOR-1+2: when the original winner runs longer than
     * the 30s pending TTL, the sentinel expires and a fresh retry can claim
     * the slot. The original winner must NOT then blindly Cache::put() its
     * `complete` entry over the new claimant's `pending` sentinel —
     * otherwise the new claimant's response is lost and clients replay the
     * stale winner's response.
     *
     * Test strategy: simulate the lifecycle by hand —
     *   1. Winner A claims the slot (token A).
     *   2. Pending TTL elapses; we forget the key to model the expiry.
     *   3. Claimant B claims afresh (token B).
     *   4. Winner A wakes up and runs the completion path with its old
     *      token. Per the fix it must check ownership and bail out.
     *   5. Claimant B's pending sentinel must remain untouched.
     */
    public function test_winner_taking_longer_than_pending_ttl_does_not_pollute_new_claimant_slot(): void
    {
        $user = $this->fakeUser();
        $req = $this->makeRequest('long-winner-key', $user, 'shop/buy');
        $cacheKey = $this->cacheKeyFor('long-winner-key', $user->getRecordId(), 'api/shop/buy');

        // Step 1: Winner A claims (we drive the helper to do the claim, then
        // let the fn() callback orchestrate the rest of the lifecycle).
        $aRan = 0;
        $bRan = 0;
        $bResponse = null;

        $fnA = function () use (&$aRan, &$bRan, &$bResponse, $cacheKey, $req) {
            $aRan++;
            // Step 2: A's pending TTL "elapses". Forget the slot.
            \Illuminate\Support\Facades\Cache::forget($cacheKey);

            // Step 3: Claimant B arrives and re-runs idempotent. Its closure
            // will return body 'B'. B's pending sentinel will be installed
            // by the helper with B's claim token.
            $bResponse = $this->callIdempotent($req, function () use (&$bRan) {
                $bRan++;
                return new JsonResponse(['from' => 'B'], 200);
            });

            // Step 4: After B's helper completes, the slot now holds B's
            // *complete* entry (since B's closure returned 200). When we
            // exit fn() back into A's idempotent helper, A will try to
            // upgrade the slot with token A — and must NOT overwrite B.
            return new JsonResponse(['from' => 'A'], 200);
        };

        $aResponse = $this->callIdempotent($req, $fnA);

        $this->assertSame(1, $aRan, 'A closure ran exactly once');
        $this->assertSame(1, $bRan, 'B closure ran exactly once after A vacated the slot');

        // The cache must retain B's response, not A's, because A's claim
        // token no longer matches the slot owner when A tries to write.
        $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
        $this->assertIsArray($cached);
        $this->assertSame('complete', $cached['status']);
        $this->assertSame(['from' => 'B'], $cached['body'], 'B owns the slot — A must not have polluted it');

        // The replayed response for the same key must be B, not A.
        $replay = $this->callIdempotent($req, function () {
            $this->fail('replay must not run any closure');
        });
        $this->assertSame(['from' => 'B'], json_decode($replay->getContent(), true));

        // (The actual responses A and B returned during execution are
        // returned to *their* respective callers; the test asserts what
        // future replays will see — the canonical cached body.)
        $this->assertSame(200, $aResponse->getStatusCode());
        $this->assertSame(200, $bResponse->getStatusCode());
    }

    /**
     * Phase 24 round 3 MAJOR-2: focused unit test of the ownership check.
     * If the pending sentinel is replaced with one carrying a different
     * claim token (simulating "another claimant took over"), the original
     * winner's completion path must NOT overwrite it.
     */
    public function test_claim_token_prevents_overwrite_after_slot_reclaim(): void
    {
        $user = $this->fakeUser();
        $req = $this->makeRequest('token-check-key', $user, 'shop/buy');
        $cacheKey = $this->cacheKeyFor('token-check-key', $user->getRecordId(), 'api/shop/buy');

        $fn = function () use ($cacheKey) {
            // Mid-execution, the slot is reclaimed by another caller with
            // a different token. Mutate the cache directly to simulate it.
            \Illuminate\Support\Facades\Cache::put(
                $cacheKey,
                [
                    'status' => 'pending',
                    'claim_token' => 'a-different-claimant-token',
                    'claimed_at' => now()->toIso8601String(),
                ],
                30,
            );
            return new JsonResponse(['stale' => true], 200);
        };

        $response = $this->callIdempotent($req, $fn);

        // The original winner's helper returned its response to its caller…
        $this->assertSame(200, $response->getStatusCode());

        // …but the cache still carries the OTHER claimant's pending entry,
        // not the original winner's complete entry. The fix prevents the
        // overwrite — the new claimant's closure (whenever it runs) will
        // be the one that writes the canonical complete entry.
        $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
        $this->assertIsArray($cached);
        $this->assertSame('pending', $cached['status'], 'slot must still be pending under the new claim, not complete with stale body');
        $this->assertSame('a-different-claimant-token', $cached['claim_token']);
    }

    // test_legacy_cache_entries_still_replay was here: the pre-Phase-24 entry shape
    // (['body' => ..., 'status' => int]) is no longer replayed (pre-release, nothing writes it;
    // removed with BaseController::idempotent()'s branch for it, 2026-11-30).

    /**
     * The atomic claim guarantees only ONE closure runs even with N
     * back-to-back retries. We simulate by calling the helper repeatedly
     * with the same key — each call would have raced with the first under
     * the legacy implementation; under Phase 24 the second through Nth all
     * fall into the loser path until the first completes.
     */
    public function test_atomic_claim_lets_only_one_closure_execute(): void
    {
        $user = $this->fakeUser();

        // Reentrant simulation: the first call's closure itself fires off a
        // "concurrent" retry before completing. With the Phase 24 fix the
        // inner call must not re-run the closure.
        $calls = 0;
        $innerResponse = null;

        $req = $this->makeRequest('atomic-key', $user, 'shop/buy');

        $fn = function () use (&$calls, &$innerResponse, $req) {
            $calls++;
            // While "still running", a concurrent retry arrives.
            $innerResponse = $this->callIdempotent($req, function () use (&$calls) {
                $calls++;
                return new JsonResponse(['inner' => true], 200);
            });
            return new JsonResponse(['outer' => true], 200);
        };

        $outer = $this->callIdempotent($req, $fn);

        $this->assertSame(1, $calls, 'inner closure must NOT run — race-loser path returned 409');
        $this->assertSame(409, $innerResponse->getStatusCode());
        $this->assertSame(200, $outer->getStatusCode());
        $this->assertSame(['outer' => true], json_decode($outer->getContent(), true));
    }

    /**
     * Phase 24 round 4 MAJOR: same Idempotency-Key with DIFFERENT request
     * bodies must NOT collide. Previously the cache key only mixed in path +
     * identity; a client sending POST /resource with body {a:1} and then
     * POST /resource with the same key but body {a:2} would replay the first
     * response. The fix mixes the body hash into the cache key so each
     * distinct payload runs its own closure. (Closes Phase 25 body-binding
     * scope — same class of fix.)
     */
    public function test_same_key_different_body_does_not_collide(): void
    {
        $user = $this->fakeUser();
        $callsA = 0;
        $callsB = 0;

        $reqA = $this->makeRequest('shared-key', $user, 'shop/buy', 'POST', '{"qty":1}');
        $reqB = $this->makeRequest('shared-key', $user, 'shop/buy', 'POST', '{"qty":2}');

        $respA = $this->callIdempotent($reqA, function () use (&$callsA) {
            $callsA++;
            return new JsonResponse(['from' => 'A'], 200);
        });
        $respB = $this->callIdempotent($reqB, function () use (&$callsB) {
            $callsB++;
            return new JsonResponse(['from' => 'B'], 200);
        });

        $this->assertSame(1, $callsA, 'request A closure must run independently');
        $this->assertSame(1, $callsB, 'request B closure must run independently — different body, different slot');
        $this->assertSame(['from' => 'A'], json_decode($respA->getContent(), true));
        $this->assertSame(['from' => 'B'], json_decode($respB->getContent(), true));

        // Replays must remain partitioned by body — A replays A, B replays B.
        $replayA = $this->callIdempotent($reqA, function () {
            $this->fail('replay A must not re-run');
        });
        $replayB = $this->callIdempotent($reqB, function () {
            $this->fail('replay B must not re-run');
        });
        $this->assertSame(['from' => 'A'], json_decode($replayA->getContent(), true));
        $this->assertSame(['from' => 'B'], json_decode($replayB->getContent(), true));
    }

    /**
     * Phase 24 round 4 MAJOR: same Idempotency-Key but different HTTP methods
     * (e.g. POST /buy vs DELETE /buy) must NOT collide. The cache key now
     * mixes in the method so each verb gets its own slot.
     */
    public function test_same_key_different_method_does_not_collide(): void
    {
        $user = $this->fakeUser();
        $callsPost = 0;
        $callsDelete = 0;

        $reqPost = $this->makeRequest('verb-key', $user, 'shop/buy', 'POST');
        $reqDelete = $this->makeRequest('verb-key', $user, 'shop/buy', 'DELETE');

        $respPost = $this->callIdempotent($reqPost, function () use (&$callsPost) {
            $callsPost++;
            return new JsonResponse(['verb' => 'POST'], 200);
        });
        $respDelete = $this->callIdempotent($reqDelete, function () use (&$callsDelete) {
            $callsDelete++;
            return new JsonResponse(['verb' => 'DELETE'], 200);
        });

        $this->assertSame(1, $callsPost, 'POST closure must run independently');
        $this->assertSame(1, $callsDelete, 'DELETE closure must run — different method, different slot');
        $this->assertSame(['verb' => 'POST'], json_decode($respPost->getContent(), true));
        $this->assertSame(['verb' => 'DELETE'], json_decode($respDelete->getContent(), true));
    }

    /**
     * Phase 24 round 4 MAJOR: a system admin replaying the same Idempotency-Key
     * across different X-Partition-ID values must NOT see one partition's
     * response replayed for another. The cache key now mixes in the partition
     * id header.
     */
    public function test_same_key_different_partition_does_not_collide(): void
    {
        $user = $this->fakeUser();
        $callsA = 0;
        $callsB = 0;

        $reqA = $this->makeRequest('part-key', $user, 'shop/buy', 'POST', null, 'partition-a');
        $reqB = $this->makeRequest('part-key', $user, 'shop/buy', 'POST', null, 'partition-b');

        $respA = $this->callIdempotent($reqA, function () use (&$callsA) {
            $callsA++;
            return new JsonResponse(['partition' => 'A'], 200);
        });
        $respB = $this->callIdempotent($reqB, function () use (&$callsB) {
            $callsB++;
            return new JsonResponse(['partition' => 'B'], 200);
        });

        $this->assertSame(1, $callsA, 'partition A closure must run independently');
        $this->assertSame(1, $callsB, 'partition B closure must run — different X-Partition-ID, different slot');
        $this->assertSame(['partition' => 'A'], json_decode($respA->getContent(), true));
        $this->assertSame(['partition' => 'B'], json_decode($respB->getContent(), true));
    }

    /**
     * The slot is keyed on the partition the request works in — the one AuthenticationMiddleware
     * validated (request attribute) — not on the raw X-Partition-ID header. A client selecting
     * its partition with X-Partition (or with no header at all: non-system users default to
     * their home partition) used to key every partition on '' and replay across partitions.
     */
    public function test_slot_is_keyed_on_the_validated_partition_not_the_raw_header(): void
    {
        $user = $this->fakeUser();
        $calls = 0;
        $fn = function (string $label) use (&$calls) {
            return function () use (&$calls, $label) {
                $calls++;

                return new JsonResponse(['partition' => $label], 200);
            };
        };

        $reqA = $this->makeRequest('validated-key', $user, 'shop/buy', 'POST');
        $reqA->headers->set('X-Partition', 'partition-a');
        $reqA->attributes->set('partition_id', 'partition-a');
        $reqB = $this->makeRequest('validated-key', $user, 'shop/buy', 'POST');
        $reqB->headers->set('X-Partition', 'partition-b');
        $reqB->attributes->set('partition_id', 'partition-b');

        $respA = $this->callIdempotent($reqA, $fn('A'));
        $respB = $this->callIdempotent($reqB, $fn('B'));

        $this->assertSame(2, $calls, 'each partition gets its own slot');
        $this->assertSame(['partition' => 'A'], json_decode($respA->getContent(), true));
        $this->assertSame(['partition' => 'B'], json_decode($respB->getContent(), true));
        $this->assertFalse($respB->headers->has('Idempotency-Replayed'));
    }

    /**
     * Phase 24 round 5 LOW-4: same Idempotency-Key with different query
     * strings must NOT collide. `?foo=1` and `?foo=2` are semantically
     * distinct requests; the cache key now mixes the query string in so
     * each query gets its own slot.
     */
    public function test_same_key_different_query_string_does_not_collide(): void
    {
        $user = $this->fakeUser();
        $callsA = 0;
        $callsB = 0;

        $reqA = $this->makeRequest('q-key', $user, 'shop/buy', 'POST', null, null, 'foo=1');
        $reqB = $this->makeRequest('q-key', $user, 'shop/buy', 'POST', null, null, 'foo=2');

        $respA = $this->callIdempotent($reqA, function () use (&$callsA) {
            $callsA++;
            return new JsonResponse(['q' => '1'], 200);
        });
        $respB = $this->callIdempotent($reqB, function () use (&$callsB) {
            $callsB++;
            return new JsonResponse(['q' => '2'], 200);
        });

        $this->assertSame(1, $callsA, 'request A closure must run independently');
        $this->assertSame(1, $callsB, 'request B closure must run — different query string, different slot');
        $this->assertSame(['q' => '1'], json_decode($respA->getContent(), true));
        $this->assertSame(['q' => '2'], json_decode($respB->getContent(), true));

        // Replays must remain partitioned by query string.
        $replayA = $this->callIdempotent($reqA, function () {
            $this->fail('replay A must not re-run');
        });
        $replayB = $this->callIdempotent($reqB, function () {
            $this->fail('replay B must not re-run');
        });
        $this->assertSame(['q' => '1'], json_decode($replayA->getContent(), true));
        $this->assertSame(['q' => '2'], json_decode($replayB->getContent(), true));
    }

    /**
     * Phase 24 round 5 LOW-5: replayed responses MUST carry an
     * `Idempotency-Replayed: true` header so clients can distinguish a
     * fresh execution from a cached replay. This matches the behaviour of
     * `IdempotencyMiddleware` — both code paths emit the same signal.
     */
    public function test_replayed_response_has_idempotency_replayed_header(): void
    {
        $user = $this->fakeUser();
        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            return new JsonResponse(['hit' => $calls], 200);
        };

        $req = $this->makeRequest('replay-header-key', $user);

        // First call: fresh execution. The helper does NOT stamp the
        // header on first run (only on replay) — we assert that to keep
        // the contract crisp.
        $first = $this->callIdempotent($req, $fn);
        $this->assertSame(1, $calls);
        $this->assertSame(200, $first->getStatusCode());
        $this->assertNull(
            $first->headers->get('Idempotency-Replayed'),
            'fresh executions must NOT advertise as replayed',
        );

        // Second call: cached replay. The header MUST be present and
        // equal to "true".
        $second = $this->callIdempotent($req, $fn);
        $this->assertSame(1, $calls, 'replay must not re-run the closure');
        $this->assertSame(200, $second->getStatusCode());
        $this->assertSame(
            'true',
            $second->headers->get('Idempotency-Replayed'),
            'replayed responses must carry the Idempotency-Replayed header',
        );
    }

    /**
     * Phase 24 round 5 MEDIUM-1: the helper's `: JsonResponse` return
     * contract says the closure must yield a JsonResponse. Cache replay
     * relies on `JsonResponse::getData()` to round-trip through the cache
     * — a Symfony plain Response would crash that path. The fix passes
     * non-JsonResponse values through without caching and releases the
     * claim so a follow-up retry can run again.
     */
    public function test_non_json_response_passes_through_without_caching(): void
    {
        $user = $this->fakeUser();
        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            // response()->noContent() returns a plain Response, not JsonResponse.
            return new Response('', 204);
        };

        $req = $this->makeRequest('no-content-key', $user);
        $first = $this->callIdempotent($req, $fn);

        $this->assertSame(1, $calls);
        $this->assertSame(204, $first->getStatusCode());
        $this->assertNotInstanceOf(
            JsonResponse::class,
            $first,
            'non-JsonResponse must be returned verbatim, not wrapped',
        );

        // Slot should be released — a follow-up retry runs the closure
        // again rather than 409-ing or replaying a stale entry.
        $second = $this->callIdempotent($req, $fn);
        $this->assertSame(2, $calls, 'pass-through must release the slot for retry');
        $this->assertSame(204, $second->getStatusCode());
    }

    /**
     * Phase 24 round 5 MEDIUM-2: the helper's body hash must match the
     * sibling `IdempotencyMiddleware` semantics so a request that the
     * middleware treats as a replay is also treated as a replay by the
     * helper. Both must hash the *parsed* body (json_encode of
     * `$request->all()` with UNESCAPED_SLASHES|UNESCAPED_UNICODE) — never
     * the raw on-the-wire bytes. Two payloads with the same parsed shape
     * but different whitespace must therefore land in the same slot.
     */
    public function test_body_hash_matches_idempotency_middleware_semantics(): void
    {
        $user = $this->fakeUser();
        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            return new JsonResponse(['hit' => $calls], 200);
        };

        // Same parsed body, different on-the-wire bytes (extra whitespace).
        // After json_encode($request->all()) both reduce to {"a":1,"b":2} —
        // raw-byte hashing would diverge here, parsed hashing collapses them.
        $reqA = $this->makeRequest('body-parity-key', $user, 'shop/buy', 'POST', '{"a":1,"b":2}');
        $reqB = $this->makeRequest('body-parity-key', $user, 'shop/buy', 'POST', '{"a":1,  "b":2}');

        $respA = $this->callIdempotent($reqA, $fn);
        $respB = $this->callIdempotent($reqB, $fn);

        $this->assertSame(1, $calls, 'parsed-body-equal requests must share a slot');
        $this->assertSame($respA->getContent(), $respB->getContent());
        $this->assertSame(
            'true',
            $respB->headers->get('Idempotency-Replayed'),
            'second call must replay (matches IdempotencyMiddleware behaviour)',
        );
    }

    /**
     * Phase 24 round 6 MAJOR-3: query string ordering must be irrelevant.
     * `?a=1&b=2` and `?b=2&a=1` describe the same logical request — under
     * the round-5 raw `getQueryString()` mix-in they produced different
     * cache keys, so a retry that happened to serialise its query in a
     * different order would re-execute the closure. Body hashing was
     * already order-insensitive (json_encode of $request->all()); this
     * fix aligns query semantics by normalising via parse_str + ksort +
     * http_build_query.
     */
    public function test_same_key_query_string_in_different_order_collides(): void
    {
        $user = $this->fakeUser();
        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            return new JsonResponse(['hit' => $calls], 200);
        };

        $reqA = $this->makeRequest('q-order-key', $user, 'shop/buy', 'POST', null, null, 'a=1&b=2');
        $reqB = $this->makeRequest('q-order-key', $user, 'shop/buy', 'POST', null, null, 'b=2&a=1');

        $respA = $this->callIdempotent($reqA, $fn);
        $respB = $this->callIdempotent($reqB, $fn);

        $this->assertSame(1, $calls, 'reordered query strings must share a slot');
        $this->assertSame($respA->getContent(), $respB->getContent());
        $this->assertSame(
            'true',
            $respB->headers->get('Idempotency-Replayed'),
            'second call (reordered query) must replay the first response',
        );
    }

    /**
     * Phase 24 round 6 MAJOR-1: requests with file uploads must NOT all
     * collapse to the same body hash. The legacy code passed
     * $request->all() — which includes UploadedFile objects — directly to
     * json_encode, which silently turned each file into `{}`. That meant
     * every multipart request sharing an Idempotency-Key value would
     * collide on an effectively-empty body hash, regardless of which file
     * was actually uploaded. The fix folds per-upload metadata
     * (name + size + sha256) into the body for hashing so two distinct
     * files yield two distinct slots.
     */
    public function test_file_uploads_with_same_key_but_different_files_do_not_collide(): void
    {
        $user = $this->fakeUser();
        $callsA = 0;
        $callsB = 0;

        // Build two real temp files with different content so hash_file()
        // surfaces distinct sha256s. UploadedFile in test mode is happy
        // with a real path on disk.
        $pathA = tempnam(sys_get_temp_dir(), 'idem_a_');
        $pathB = tempnam(sys_get_temp_dir(), 'idem_b_');
        file_put_contents($pathA, 'content-A');
        file_put_contents($pathB, 'content-B-different-bytes');

        try {
            $fileA = new \Illuminate\Http\UploadedFile($pathA, 'a.txt', 'text/plain', null, true);
            $fileB = new \Illuminate\Http\UploadedFile($pathB, 'b.txt', 'text/plain', null, true);

            $reqA = Request::create('/api/uploads', 'POST', [], [], ['attachment' => $fileA], [
                'REQUEST_URI' => '/api/uploads',
                'HTTP_IDEMPOTENCY_KEY' => 'upload-shared-key',
                'CONTENT_TYPE' => 'multipart/form-data',
            ]);
            $reqA->attributes->set('authenticated_user', $user);

            $reqB = Request::create('/api/uploads', 'POST', [], [], ['attachment' => $fileB], [
                'REQUEST_URI' => '/api/uploads',
                'HTTP_IDEMPOTENCY_KEY' => 'upload-shared-key',
                'CONTENT_TYPE' => 'multipart/form-data',
            ]);
            $reqB->attributes->set('authenticated_user', $user);

            $respA = $this->callIdempotent($reqA, function () use (&$callsA) {
                $callsA++;
                return new JsonResponse(['from' => 'A'], 200);
            });
            $respB = $this->callIdempotent($reqB, function () use (&$callsB) {
                $callsB++;
                return new JsonResponse(['from' => 'B'], 200);
            });

            $this->assertSame(1, $callsA, 'upload A closure must run');
            $this->assertSame(1, $callsB, 'upload B closure must run — different file, different slot');
            $this->assertSame(['from' => 'A'], json_decode($respA->getContent(), true));
            $this->assertSame(['from' => 'B'], json_decode($respB->getContent(), true));
            $this->assertNull(
                $respB->headers->get('Idempotency-Replayed'),
                'distinct uploads must NOT replay each other',
            );
        } finally {
            @unlink($pathA);
            @unlink($pathB);
        }
    }

    /**
     * Anonymous request through a reverse proxy, as the app sees it: REMOTE_ADDR is the proxy
     * and X-Forwarded-For is whatever the client sent with the proxy's view of the client
     * appended (nginx $proxy_add_x_forwarded_for).
     */
    private function makeProxiedAnonRequest(string $key, string $xff, string $remoteAddr = '127.0.0.1'): Request
    {
        return Request::create('/api/public/thing', 'POST', [], [], [], [
            'REQUEST_URI' => '/api/public/thing',
            'HTTP_IDEMPOTENCY_KEY' => $key,
            'HTTP_X_FORWARDED_FOR' => $xff,
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0',
            'HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.5',
            'REMOTE_ADDR' => $remoteAddr,
        ]);
    }

    /**
     * The leftmost X-Forwarded-For hop is whatever the client typed. Behind a proxy that is
     * not in TRUSTED_PROXIES, $request->ip() is the proxy's address for every caller, so
     * keying anonymous callers on that hop (Phase 24 round 6 MEDIUM-2) let an attacker who
     * sends `X-Forwarded-For: <victim ip>` with the victim's Idempotency-Key, User-Agent and
     * Accept-Language land in the victim's slot and be served the victim's cached response.
     * Only the tail of the header is written by infrastructure, so an untrusted header counts
     * whole (as it did before round 6): a forged prefix can never reproduce someone else's.
     */
    public function test_forged_xff_hop_behind_untrusted_proxy_cannot_replay_another_clients_response(): void
    {
        // Victim 203.0.113.5 sends no X-Forwarded-For; the proxy adds its address.
        $victim = $this->makeProxiedAnonRequest('victim-key', '203.0.113.5');
        // Attacker 198.51.100.66 sends "X-Forwarded-For: 203.0.113.5"; the proxy appends the
        // attacker's real address.
        $attacker = $this->makeProxiedAnonRequest('victim-key', '203.0.113.5, 198.51.100.66');

        $victimResponse = $this->callIdempotent($victim, fn () => new JsonResponse(['order' => 'victim-secret'], 200));
        $this->assertSame(['order' => 'victim-secret'], json_decode($victimResponse->getContent(), true));

        $attackerCalls = 0;
        $attackerResponse = $this->callIdempotent($attacker, function () use (&$attackerCalls) {
            $attackerCalls++;
            return new JsonResponse(['order' => 'attacker-own'], 200);
        });

        $this->assertSame(1, $attackerCalls, 'a forged leftmost XFF hop must not claim the victim\'s slot');
        $this->assertSame(['order' => 'attacker-own'], json_decode($attackerResponse->getContent(), true));
        $this->assertNull($attackerResponse->headers->get('Idempotency-Replayed'));

        // The victim's own retry (same chain) still replays.
        $replay = $this->callIdempotent($victim, function () {
            $this->fail('the victim\'s retry must replay, not re-run');
        });
        $this->assertSame(['order' => 'victim-secret'], json_decode($replay->getContent(), true));
        $this->assertSame('true', $replay->headers->get('Idempotency-Replayed'));
    }

    /**
     * Replaces round 6's "replay survives XFF chain mutation when the first hop is stable".
     * With the proxy trusted (TRUSTED_PROXIES=127.0.0.1, as deployed), $request->ip() is the
     * nearest untrusted hop: 198.51.100.1 for one request and 198.51.100.250 for the other.
     * Those are two different callers; "203.0.113.5" is only what each of them claimed, so
     * they must not share a slot. (The old assertion held only when no proxy was trusted,
     * and the test passed or failed depending on which test had run before it.)
     */
    public function test_anon_identity_is_the_trusted_proxy_client_ip_not_the_claimed_first_hop(): void
    {
        Request::setTrustedProxies(['127.0.0.1'], self::FORWARDED_HEADERS);

        $reqA = $this->makeProxiedAnonRequest('xff-claim-key', '203.0.113.5, 198.51.100.1');
        $reqB = $this->makeProxiedAnonRequest('xff-claim-key', '203.0.113.5, 198.51.100.99, 198.51.100.250');
        $this->assertSame('198.51.100.1', $reqA->ip());
        $this->assertSame('198.51.100.250', $reqB->ip());

        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            return new JsonResponse(['hit' => $calls], 200);
        };

        $this->callIdempotent($reqA, $fn);
        $respB = $this->callIdempotent($reqB, $fn);

        $this->assertSame(2, $calls, 'different client IPs behind the trusted proxy get separate slots');
        $this->assertSame(['hit' => 2], json_decode($respB->getContent(), true));
        $this->assertNull($respB->headers->get('Idempotency-Replayed'));
    }

    /**
     * The legitimate form of round 6's CDN-failover concern: when the CDN's hops are trusted
     * proxies, $request->ip() resolves the same originating client through either edge, and
     * the raw header (which differs between the edges) is not mixed in, so the retry replays.
     */
    public function test_anon_replay_survives_cdn_failover_when_the_cdn_hops_are_trusted(): void
    {
        Request::setTrustedProxies(['127.0.0.1', '198.51.100.0/24'], self::FORWARDED_HEADERS);

        $reqA = $this->makeProxiedAnonRequest('xff-cdn-key', '203.0.113.5, 198.51.100.1');
        $reqB = $this->makeProxiedAnonRequest('xff-cdn-key', '203.0.113.5, 198.51.100.99, 198.51.100.250');
        $this->assertSame('203.0.113.5', $reqA->ip());
        $this->assertSame('203.0.113.5', $reqB->ip());

        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            return new JsonResponse(['hit' => $calls], 200);
        };

        $respA = $this->callIdempotent($reqA, $fn);
        $respB = $this->callIdempotent($reqB, $fn);

        $this->assertSame(1, $calls, 'same client resolved through trusted CDN hops shares a slot');
        $this->assertSame($respA->getContent(), $respB->getContent());
        $this->assertSame('true', $respB->headers->get('Idempotency-Replayed'));
    }
}
