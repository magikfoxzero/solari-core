<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\CoreServiceProvider;
use NewSolari\Core\Security\TokenRevocation;
use Tests\TestCase;

/**
 * Every app has its own cache key prefix, so a token revocation the identity service wrote with
 * Cache::put() was never seen by core or the other services (a logged-out token kept working there).
 * TokenRevocation writes to the 'solari-shared' store, whose prefix is the same in every app.
 * "Apps" are simulated here as the same database cache table with different per-app prefixes,
 * which is exactly the production shape (one Redis, one REDIS_PREFIX, per-app CACHE_PREFIX).
 *
 * The table is this test's own, as in SharedCacheTest: on a connection of its own, an in-memory
 * SQLite database each test's application starts empty. It was in the suite's database, and this
 * test has no RefreshDatabase: on MySQL (--db=mysql) its revocations stayed there for every later
 * test that reads the shared store from that table (SharedCacheTest did).
 */
class TokenRevocationTest extends TestCase
{
    private const CONNECTION = 'token_revocation_test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.'.self::CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        Schema::connection(self::CONNECTION)->create('solari_test_cache', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration');
        });
    }

    private function bootAs(string $appPrefix): void
    {
        config([
            'cache.default' => 'db',
            'cache.prefix' => $appPrefix,
            'cache.stores.db' => ['driver' => 'database', 'table' => 'solari_test_cache', 'connection' => self::CONNECTION, 'lock_connection' => self::CONNECTION],
            'cache.stores.'.TokenRevocation::STORE => null,
        ]);
        CoreServiceProvider::defineSharedCacheStore();
        app('cache')->forgetDriver(['db', TokenRevocation::STORE]);
    }

    public function test_a_revocation_written_by_one_app_is_seen_by_every_other_app(): void
    {
        $this->bootAs('identityservice_cache_');
        TokenRevocation::revoke('jti-1', 60);
        Cache::put('jwt_blacklist_jti-1', true, 60); // the old way, for contrast

        $this->bootAs('notes_cache_');
        $this->assertTrue(TokenRevocation::isRevoked('jti-1'));
        $this->assertFalse(Cache::has('jwt_blacklist_jti-1'), 'per-app prefixes hide the old key from other apps');
        $this->assertFalse(TokenRevocation::isRevoked('jti-other'));
    }

    public function test_revoke_once_is_atomic_across_apps(): void
    {
        $this->bootAs('identityservice_cache_');
        $this->assertTrue(TokenRevocation::revokeOnce('jti-2', 60));

        $this->bootAs('solari-webos-cache-');
        $this->assertFalse(TokenRevocation::revokeOnce('jti-2', 60));
        $this->assertTrue(TokenRevocation::isRevoked('jti-2'));
    }

    /**
     * What a revocation hands the shared store is behaviour, whatever the store then does with it
     * (MUT-8, 2026-12-12: "No equivalence on an injected collaborator's implementation"): every app
     * that reads the key gets true, not merely a present key.
     */
    public function test_revoke_stores_true_for_every_app(): void
    {
        $this->bootAs('identityservice_cache_');
        TokenRevocation::revoke('jti-put', 60);

        $this->bootAs('notes_cache_');
        $this->assertTrue(TokenRevocation::store()->get('jwt_revoked:jti-put'));
    }

    public function test_revoke_once_stores_true_for_every_app(): void
    {
        $this->bootAs('identityservice_cache_');
        $this->assertTrue(TokenRevocation::revokeOnce('jti-add', 60));

        $this->bootAs('notes_cache_');
        $this->assertTrue(TokenRevocation::store()->get('jwt_revoked:jti-add'));
    }

    public function test_an_app_defined_shared_store_is_kept(): void
    {
        config(['cache.stores.'.TokenRevocation::STORE => ['driver' => 'array', 'marker' => 1]]);
        CoreServiceProvider::defineSharedCacheStore();
        $this->assertSame(1, config('cache.stores.'.TokenRevocation::STORE.'.marker'));
    }

    public function test_is_before_cutoff_uses_the_session_start(): void
    {
        $cut = Carbon::parse('2026-11-29 12:00:00', 'UTC');
        $t = $cut->getTimestamp();

        $this->assertFalse(TokenRevocation::isBeforeCutoff(['iat' => $t - 999], null), 'no cut-off set');
        $this->assertTrue(TokenRevocation::isBeforeCutoff(['iat' => $t - 1], $cut));
        $this->assertFalse(TokenRevocation::isBeforeCutoff(['iat' => $t], $cut));
        $this->assertTrue(TokenRevocation::isBeforeCutoff(['iat' => $t + 600, 'original_iat' => $t - 600], $cut), 'a refresh does not launder an old session');
        $this->assertTrue(TokenRevocation::isBeforeCutoff((object) [], $cut), 'no issue time is treated as before');
        $this->assertTrue(TokenRevocation::isBeforeCutoff(['iat' => $t - 1], '2026-11-29 12:00:00'));
        $this->assertFalse(TokenRevocation::isBeforeCutoff(['iat' => $t + 1], $t));
    }

    public function test_the_next_cutoff_is_the_next_second_and_always_after_the_current_one(): void
    {
        $this->assertSame(101, TokenRevocation::nextCutoff(null, 100), 'every token issued in second 100 is cut');
        $this->assertSame(101, TokenRevocation::nextCutoff(50, 100));
        $this->assertSame(102, TokenRevocation::nextCutoff(101, 100), 'a second event in the same second cuts what the first re-issued');
        $this->assertSame(111, TokenRevocation::nextCutoff('1970-01-01 00:01:50', 100), 'the column text is UTC');

        date_default_timezone_set('Europe/Berlin');
        try {
            $this->assertSame(gmdate('Y-m-d H:i:s', 1795974267), TokenRevocation::cutoffForStorage(1795974267));
            $this->assertSame(1795974267, TokenRevocation::cutoffTimestamp(TokenRevocation::cutoffForStorage(1795974267)));
        } finally {
            date_default_timezone_set('UTC');
        }
    }

    public function test_a_session_revocation_covers_every_token_of_the_session(): void
    {
        TokenRevocation::revokeSession('sid-1', 60);

        $this->assertTrue(TokenRevocation::isTokenRevoked(['jti' => 'never-revoked', 'sid' => 'sid-1']));
        $this->assertFalse(TokenRevocation::isTokenRevoked(['jti' => 'never-revoked', 'sid' => 'sid-2']));
        $this->assertFalse(TokenRevocation::isTokenRevoked(['jti' => 'never-revoked']), 'a token from before session ids: its jti alone');
    }

    public function test_a_cutoff_string_is_the_columns_utc_text_in_any_app_timezone(): void
    {
        $t = Carbon::parse('2026-11-29 12:00:00', 'UTC')->getTimestamp();

        foreach (['America/Chicago', 'Europe/Berlin'] as $zone) {
            date_default_timezone_set($zone);
            config(['app.timezone' => $zone]);
            try {
                // read in the app timezone, Berlin took it for 11:00Z and Chicago for 18:00Z
                $this->assertTrue(TokenRevocation::isBeforeCutoff(['iat' => $t - 1], '2026-11-29 12:00:00'), $zone);
                $this->assertFalse(TokenRevocation::isBeforeCutoff(['iat' => $t], '2026-11-29 12:00:00'), $zone);
            } finally {
                date_default_timezone_set('UTC');
                config(['app.timezone' => 'UTC']);
            }
        }
    }
}
