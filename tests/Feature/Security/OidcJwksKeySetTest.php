<?php

namespace NewSolari\Core\Tests\Feature\Security;

require_once __DIR__.'/../../Support/CapturesLogs.php';

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use NewSolari\Core\Security\AuthenticationMiddleware;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Microservice mode (services.identity.endpoint set): AuthenticationMiddleware verifies tokens
 * with the identity service's JWK set, taken from the cache, else from the disk cache, else from
 * the endpoint. Which keys it trusts decides which tokens are accepted. MUT8-CORE, 2026-12-12.
 * Keys are generated here; the endpoint is Http::fake (no request leaves the test); the disk
 * cache lives under a storage path of the test's own.
 *
 *  - Key-id selection: a token is verified with the key its kid names; a key of the set under
 *    another kid, or a kid the set lacks, is refused.
 *  - Fetched: a JWK set from a 2xx answer, asked with a 5 s timeout and logged with its key count,
 *    is cached (jwt.oidc.jwks_cache_ttl, 3600 s by default) and written to disk as
 *    {data, hmac: HMAC-SHA256(data, APP_KEY), cached_at}, its directory created 0755.
 *  - Round trip: the disk cache serves the keys (and refills the cache) without a request.
 *  - Integrity: a disk cache whose HMAC does not match is removed and never trusted; a truncated
 *    or incomplete one, or one whose data is no key set, is passed over and the set fetched again.
 *    Without an APP_KEY the disk cache is neither read (nor removed) nor written. One that cannot be
 *    read is a miss (fetched again; no keys still refuse); one that cannot be written is no cache
 *    (the keys just fetched are used).
 *  - No keys - nothing usable cached, the endpoint unset, failing, answering non-2xx (whatever
 *    the body), not a key set, or an empty set - refuses the token, logged as our failure and not
 *    counted against the client.
 */
class OidcJwksKeySetTest extends TestCase
{
    use CapturesLogs;
    use RefreshDatabase;

    private const URI = 'http://identity.test/.well-known/jwks.json';

    private const NO_KEYS = 'OIDC: Failed to obtain JWKS keys';

    /** @var array<string, string> kid => private key PEM, generated once */
    private static array $privateKeys = [];

    /** @var array<string, array<string, string>> kid => public JWK */
    private static array $publicJwks = [];

    private IdentityUser $alice;

    private string $savedStorage;

    private string $root;

    /** @var \Closure(): mixed the endpoint's answer */
    private \Closure $endpoint;

    /** @var list<mixed> the timeout option of each request sent */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $partition = IdentityPartition::create(['record_id' => 'partition-jwks', 'name' => 'JWKS', 'is_active' => true]);
        $this->alice = IdentityUser::create([
            'record_id' => 'user-jwks-alice', 'partition_id' => $partition->record_id, 'username' => 'jwksalice',
            'email' => 'jwksalice@test.com', 'password_hash' => 'AlicePassword123!', 'is_active' => true,
        ]);

        $this->savedStorage = $this->app->storagePath();
        $this->root = sys_get_temp_dir().'/oidc-jwks-'.bin2hex(random_bytes(6));
        $this->app->useStoragePath($this->root);

        // the encrypter keeps the key it was made with when a test changes app.key
        $this->app->make('encrypter');
        config(['services.identity.endpoint' => 'http://identity.test', 'jwt.oidc.jwks_uri' => self::URI]);
        Cache::forget('oidc_jwks_keys');

        $this->endpoint = fn () => Http::response($this->set('kid-a', 'kid-b'));
        Http::preventStrayRequests();
        Http::fake(function ($request, array $options) {
            $this->sent[] = $options['timeout'] ?? null;

            return ($this->endpoint)();
        });

        $this->captureLogs();
    }

    protected function tearDown(): void
    {
        $this->app->useStoragePath($this->savedStorage);
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    // ---- fetched -------------------------------------------------------------------------------

    public function test_a_fetched_set_verifies_a_token_with_the_key_its_kid_names(): void
    {
        $this->travelTo(Carbon::parse('2026-12-12 08:00:00'));

        $this->assertAccepted($this->token('kid-b'));

        $this->assertSame([5], $this->sent, 'one request, with a 5 s timeout');
        $this->assertLoggedOnce('info', 'OIDC: JWKS keys fetched from endpoint', ['uri' => self::URI, 'key_count' => 2]);
        $this->assertSame($this->set('kid-a', 'kid-b'), Cache::get('oidc_jwks_keys'));
        $data = json_encode($this->set('kid-a', 'kid-b'));
        $this->assertSame([
            'data' => $data,
            'hmac' => hash_hmac('sha256', $data, (string) config('app.key')),
            'cached_at' => now()->toIso8601String(),
        ], json_decode($this->diskContents(), true));
        $this->assertSame(0755 & ~umask(), fileperms($this->root.'/framework/cache') & 0777);
        $this->assertNotLogged('OIDC: Disk JWKS cache could not be written, the fetched keys are used');
        $this->assertNotLogged('OIDC: Disk JWKS cache unreadable, fetching the keys again');

        // the cached set: a key of it under another kid, or a kid it lacks, verifies nothing
        $this->assertRefused($this->token('kid-b', signedBy: 'kid-a'));
        $this->assertRefused($this->token('kid-c'));
        $this->assertSame([5], $this->sent, 'no further request');
    }

    public function test_the_fetched_set_is_cached_for_the_configured_time_by_default_an_hour(): void
    {
        config(['jwt.oidc' => Arr::except((array) config('jwt.oidc'), ['jwks_cache_ttl'])]);
        $this->travelTo(Carbon::parse('2026-12-12 08:00:00'));
        $this->assertAccepted($this->token('kid-a'));

        $this->travel(3599)->seconds();
        $this->assertTrue(Cache::has('oidc_jwks_keys'), 'cached at 3599 s');
        $this->travel(1)->seconds();
        $this->assertFalse(Cache::has('oidc_jwks_keys'), 'gone at 3600 s');

        config(['jwt.oidc.jwks_cache_ttl' => 120]);
        File::delete($this->diskPath());
        $this->assertAccepted($this->token('kid-a'));
        $this->travel(119)->seconds();
        $this->assertTrue(Cache::has('oidc_jwks_keys'), 'cached at 119 s');
        $this->travel(1)->seconds();
        $this->assertFalse(Cache::has('oidc_jwks_keys'), 'gone at 120 s');
    }

    public function test_a_cached_set_serves_without_disk_or_request_and_a_cached_value_that_is_no_set_is_passed_over(): void
    {
        $this->endpoint = fn () => Http::response('down', 503);
        Cache::put('oidc_jwks_keys', $this->set('kid-a'), 600);

        $this->assertAccepted($this->token('kid-a'));
        $this->assertSame([], $this->sent);

        $this->endpoint = fn () => Http::response($this->set('kid-a'));
        foreach (['not a key set', ['keys' => []]] as $cached) {
            Cache::put('oidc_jwks_keys', $cached, 600);
            File::delete($this->diskPath());
            $this->forgetCapturedLogs();

            $this->assertAccepted($this->token('kid-a'));
            $this->assertSame($this->set('kid-a'), Cache::get('oidc_jwks_keys'), 'replaced by the fetched set');
        }
        $this->assertLoggedOnce('warning', 'OIDC: Redis-cached JWKS invalid, falling through', ['error' => $this->parseError(['keys' => []])]);
        $this->assertCount(2, $this->sent);
    }

    // ---- disk cache --------------------------------------------------------------------------------

    public function test_the_disk_cache_serves_the_keys_without_a_request_and_refills_the_cache(): void
    {
        $this->assertAccepted($this->token('kid-a'));
        $this->assertFileExists($this->diskPath());
        Cache::forget('oidc_jwks_keys');
        $this->endpoint = fn () => Http::response('down', 503);

        $this->assertAccepted($this->token('kid-b'));

        $this->assertCount(1, $this->sent, 'the second token was verified from disk');
        $this->assertSame($this->set('kid-a', 'kid-b'), Cache::get('oidc_jwks_keys'));
    }

    public function test_a_disk_cache_that_fails_its_hmac_is_removed_and_never_trusted(): void
    {
        // an attacker's set, carrying the HMAC of the genuine one
        $genuine = json_encode($this->set('kid-a'));
        $this->writeDisk(json_encode([
            'data' => json_encode($this->set('kid-x')),
            'hmac' => hash_hmac('sha256', $genuine, (string) config('app.key')),
        ]));
        $this->endpoint = fn () => Http::response('down', 503);

        $this->assertRefused($this->token('kid-x'));

        $this->assertFileDoesNotExist($this->diskPath());
        $this->assertLoggedOnce('warning', 'OIDC: Disk JWKS cache HMAC verification failed (possible tampering)');
        $this->assertLoggedOnce('error', self::NO_KEYS);
        $this->assertNull(Cache::get('oidc_jwks_keys'));

        // the endpoint back: the genuine set is fetched and written; the attacker's key stays out
        $this->endpoint = fn () => Http::response($this->set('kid-a'));
        $this->assertAccepted($this->token('kid-a'));
        $this->assertSame($genuine, json_decode($this->diskContents(), true)['data']);
        $this->assertRefused($this->token('kid-x'));
    }

    public function test_a_truncated_or_incomplete_disk_cache_is_passed_over_and_the_set_fetched_again(): void
    {
        $this->endpoint = fn () => Http::response($this->set('kid-a'));
        $data = json_encode($this->set('kid-a'));
        $hmac = hash_hmac('sha256', $data, (string) config('app.key'));
        $whole = json_encode(['data' => $data, 'hmac' => $hmac]);
        $cases = [
            'truncated' => substr($whole, 0, 40),
            'no hmac' => json_encode(['data' => $data]),
            'no data' => json_encode(['hmac' => $hmac]),
            'data not text' => json_encode(['data' => $this->set('kid-a'), 'hmac' => $hmac]),
            'hmac not text' => json_encode(['data' => $data, 'hmac' => 12]),
        ];
        foreach ($cases as $case => $contents) {
            $this->writeDisk($contents);
            Cache::forget('oidc_jwks_keys');
            $this->forgetCapturedLogs();
            $sent = count($this->sent);

            $this->assertAccepted($this->token('kid-a'), $case);

            $this->assertCount($sent + 1, $this->sent, "$case: fetched again");
            $this->assertLoggedOnce('warning', 'OIDC: Disk JWKS cache missing required fields');
            $this->assertNotLogged('OIDC: Disk JWKS cache HMAC verification failed (possible tampering)');
            $this->assertSame($data, json_decode($this->diskContents(), true)['data'], "$case: rewritten");
        }
    }

    public function test_a_disk_cache_with_a_valid_hmac_over_no_key_set_is_passed_over(): void
    {
        foreach (['not json' => 'not json', 'no keys' => '{"keys":[]}'] as $case => $data) {
            $this->writeDisk(json_encode(['data' => $data, 'hmac' => hash_hmac('sha256', $data, (string) config('app.key'))]));
            Cache::forget('oidc_jwks_keys');
            $this->forgetCapturedLogs();
            $sent = count($this->sent);

            $this->assertAccepted($this->token('kid-a'), $case);

            $this->assertCount($sent + 1, $this->sent, "$case: fetched again");
            $this->assertNotLogged('OIDC: Disk JWKS cache missing required fields');
            $this->assertNotLogged('OIDC: Disk JWKS cache HMAC verification failed (possible tampering)');
            if ($case === 'no keys') {
                $this->assertLoggedOnce('warning', 'OIDC: Disk-cached JWKS invalid, falling through', ['error' => $this->parseError(['keys' => []])]);
            } else {
                $this->assertNotLogged('OIDC: Disk-cached JWKS invalid, falling through');
            }
        }
    }

    /**
     * A disk cache that is there but cannot be read - removed between the existence check and the
     * read (another request removing a tampered one), or, as here, a directory in its place - is a
     * miss: the set is fetched again, and with the endpoint down too the token is refused as having
     * no keys (fail-closed), not as an error of ours.
     */
    public function test_a_disk_cache_that_cannot_be_read_is_a_miss_and_the_set_is_fetched_again(): void
    {
        File::ensureDirectoryExists($this->diskPath());
        $this->endpoint = fn () => Http::response('down', 503);

        $this->assertRefused($this->token('kid-a'));

        $this->assertCount(1, $this->sent, 'fetched again');
        $this->assertLoggedOnce('warning', 'OIDC: Disk JWKS cache unreadable, fetching the keys again');
        $this->assertNotLogged('OIDC: Disk JWKS cache missing required fields');
        $this->assertLoggedOnce('error', 'OIDC: JWKS endpoint returned non-success status', ['status' => 503, 'uri' => self::URI]);
        $this->assertLoggedOnce('error', self::NO_KEYS);
        $this->assertNotLogged('JWT validation failed');
        $this->assertNull(Cache::get('token_validation_127.0.0.1'), 'not counted against the client');
    }

    /**
     * A disk cache that cannot be written - a directory in the file's place, or a file in its
     * directory's place - is no cache: the keys just fetched from the endpoint are used (and kept
     * in the cache), the failure logged once. (The owner's decision through the coordinator,
     * 2026-12-12: it refused a token signed by a key fetched that very request.)
     */
    public function test_a_disk_cache_that_cannot_be_written_is_no_cache_and_the_fetched_keys_are_used(): void
    {
        $this->endpoint = fn () => Http::response($this->set('kid-a'));
        $notWritten = 'OIDC: Disk JWKS cache could not be written, the fetched keys are used';
        foreach (['a directory in its place', 'a file in its directory\'s place'] as $case) {
            File::deleteDirectory($this->root);
            if ($case === 'a directory in its place') {
                File::ensureDirectoryExists($this->diskPath());
            } else {
                File::ensureDirectoryExists($this->root.'/framework');
                file_put_contents($this->root.'/framework/cache', 'not a directory');
            }
            Cache::forget('oidc_jwks_keys');
            $this->forgetCapturedLogs();

            $this->assertAccepted($this->token('kid-a'), $case);

            $this->assertLoggedOnce('warning', $notWritten);
            $error = $this->loggedContexts('warning', $notWritten)[0]['error'] ?? null;
            $this->assertIsString($error, $case);
            $this->assertNotSame('', $error, $case);
            $this->assertSame($this->set('kid-a'), Cache::get('oidc_jwks_keys'), "$case: cached");
        }
    }

    public function test_without_an_app_key_the_disk_cache_is_neither_read_removed_nor_written(): void
    {
        // a cache written under the key, then the key gone
        $this->assertAccepted($this->token('kid-a'));
        $written = $this->diskContents();

        foreach (['', null] as $appKey) {
            config(['app.key' => $appKey]);
            Cache::forget('oidc_jwks_keys');
            $this->forgetCapturedLogs();
            $sent = count($this->sent);

            $this->assertAccepted($this->token('kid-a'));

            $this->assertCount($sent + 1, $this->sent, 'fetched, not read from disk');
            $this->assertLoggedOnce('warning', 'OIDC: Cannot verify disk JWKS — APP_KEY not set');
            $this->assertSame($written, $this->diskContents(), 'neither removed nor rewritten');
        }

        foreach (['', null] as $appKey) {
            File::delete($this->diskPath());
            config(['app.key' => $appKey]);
            Cache::forget('oidc_jwks_keys');

            $this->assertAccepted($this->token('kid-a'));
            $this->assertFileDoesNotExist($this->diskPath(), 'nothing written without a key');
        }
    }

    public function test_a_set_that_cannot_be_encoded_again_is_used_but_not_written_to_disk(): void
    {
        $body = substr((string) json_encode($this->set('kid-a')), 0, -1).',"x-note":1e400}';
        $this->endpoint = fn () => Http::response($body, 200, ['Content-Type' => 'application/json']);

        $this->assertAccepted($this->token('kid-a'));

        $this->assertFileDoesNotExist($this->diskPath());
    }

    // ---- no keys -----------------------------------------------------------------------------------

    public function test_without_keys_the_token_is_refused_as_our_failure_and_not_counted(): void
    {
        $emptySet = $this->parseError(['keys' => []]);
        $cases = [
            'a 503 carrying a key set' => [fn () => Http::response($this->set('kid-a'), 503), 'error', 'OIDC: JWKS endpoint returned non-success status', ['status' => 503, 'uri' => self::URI]],
            'an HTML page' => [fn () => Http::response('<html>sign in</html>', 200), 'error', 'OIDC: Failed to fetch JWKS from endpoint', ['uri' => self::URI]],
            'no key list' => [fn () => Http::response(['issuer' => 'x'], 200), 'error', 'OIDC: Failed to fetch JWKS from endpoint', ['uri' => self::URI]],
            'unreachable' => [fn () => throw new ConnectionException('identity is down'), 'error', 'OIDC: Failed to fetch JWKS from endpoint', ['uri' => self::URI, 'error' => 'identity is down']],
            'an empty set' => [fn () => Http::response(['keys' => []], 200), 'error', 'OIDC: Fetched JWKS invalid', ['error' => $emptySet]],
        ];
        foreach ($cases as $case => [$answer, $level, $message, $context]) {
            $this->endpoint = $answer;
            Cache::forget('oidc_jwks_keys');
            $this->forgetCapturedLogs();

            $this->assertRefused($this->token('kid-a'), $case);

            $this->assertLoggedOnce($level, $message, $context);
            $error = $this->loggedContexts($level, $message)[0]['error'] ?? 'none';
            if ($message === 'OIDC: Failed to fetch JWKS from endpoint') {
                $this->assertIsString($error, $case);
                $this->assertNotSame('', $error, $case);
            }
            $this->assertNoKeysRefusal($case);
        }

        foreach (['empty' => '', 'unset' => null] as $case => $uri) {
            config(['jwt.oidc.jwks_uri' => $uri]);
            Cache::forget('oidc_jwks_keys');
            $this->forgetCapturedLogs();
            $sent = count($this->sent);

            $this->assertRefused($this->token('kid-a'), "jwks_uri $case");

            $this->assertLoggedOnce('error', 'OIDC: jwks_uri not configured');
            $this->assertNotLogged('OIDC: Failed to fetch JWKS from endpoint');
            $this->assertCount($sent, $this->sent, "jwks_uri $case: nothing asked");
            $this->assertNoKeysRefusal("jwks_uri $case");
        }
    }

    // ---- helpers ----------------------------------------------------------------------------------

    private function assertNoKeysRefusal(string $case): void
    {
        $this->assertLoggedOnce('error', self::NO_KEYS);
        $this->assertNotLogged('JWT validation failed');
        $this->assertNull(Cache::get('token_validation_127.0.0.1'), "$case: not counted against the client");
        $this->assertFileDoesNotExist($this->diskPath(), "$case: nothing written");
        $this->assertNull(Cache::get('oidc_jwks_keys'), "$case: nothing cached");
    }

    private function assertAccepted(string $token, string $case = ''): void
    {
        [$response, $calls] = $this->through($token);
        $this->assertSame(200, $response->getStatusCode(), "$case: ".$response->getContent());
        $this->assertSame(1, $calls, $case);
        $this->assertNotLogged('JWT validation failed');
    }

    private function assertRefused(string $token, string $case = ''): void
    {
        [$response, $calls] = $this->through($token);
        $this->assertSame(401, $response->getStatusCode(), "$case: ".$response->getContent());
        $this->assertSame('Authentication failed: Invalid token', json_decode((string) $response->getContent(), true)['result'] ?? null, $case);
        $this->assertSame(0, $calls, $case);
    }

    /** @return array{0: Response, 1: int} the answer, and how often the next handler ran */
    private function through(string $token): array
    {
        $request = Request::create('/api/notes', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        app()->instance('request', $request);
        Auth::forgetGuards();
        $calls = 0;

        $response = (new AuthenticationMiddleware)->handle($request, function () use (&$calls): Response {
            $calls++;

            return response()->json(['ok' => true]);
        });

        return [$response, $calls];
    }

    /** A token for alice with kid $kid, signed with the private key of $signedBy (default: $kid's). */
    private function token(string $kid, ?string $signedBy = null): string
    {
        $now = time();

        return JWT::encode([
            'iss' => config('jwt.oidc.issuer'), 'aud' => 'solari', 'iat' => $now, 'nbf' => $now, 'exp' => $now + 600,
            'jti' => (string) Str::uuid(), 'sid' => 'sid-'.Str::random(12), 'sub' => $this->alice->record_id,
            'partition_id' => $this->alice->partition_id,
        ], $this->privateKey($signedBy ?? $kid), 'RS256', $kid);
    }

    /** @return array{keys: list<array<string, string>>} the public JWK set of these kids */
    private function set(string ...$kids): array
    {
        $keys = [];
        foreach ($kids as $kid) {
            $this->privateKey($kid);
            $keys[] = self::$publicJwks[$kid];
        }

        return ['keys' => $keys];
    }

    private function privateKey(string $kid): string
    {
        if (! isset(self::$privateKeys[$kid])) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $pem);
            $rsa = openssl_pkey_get_details($key)['rsa'];
            $b64 = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
            self::$privateKeys[$kid] = $pem;
            self::$publicJwks[$kid] = ['kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])];
        }

        return self::$privateKeys[$kid];
    }

    /** The message JWK::parseKeySet() refuses $set with. */
    private function parseError(array $set): string
    {
        try {
            JWK::parseKeySet($set, 'RS256');
        } catch (\Exception $e) {
            return $e->getMessage();
        }
        $this->fail('the set parsed');
    }

    private function diskPath(): string
    {
        return $this->root.'/framework/cache/jwks.json';
    }

    /** The disk cache as written: asserted to be there first, so a missing one fails as such. */
    private function diskContents(): string
    {
        $this->assertFileExists($this->diskPath(), 'the disk cache is there');

        return (string) file_get_contents($this->diskPath());
    }

    private function writeDisk(string $contents): void
    {
        File::ensureDirectoryExists(dirname($this->diskPath()));
        file_put_contents($this->diskPath(), $contents);
    }
}
