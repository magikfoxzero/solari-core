<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Support\Facades\Cache;
use NewSolari\Core\Security\TokenRevocation;
use Tests\TestCase;

/**
 * TokenRevocation's contract at its edges, as the identity service and every app's middleware use
 * it: store() and isSessionRevoked() are called from outside (identity's SessionTokens,
 * ReauthGuard, IdentityController); a revocation lasts its TTL, at least one second, even when the
 * token's remaining lifetime is zero or less (a token expiring right now is still revoked, never
 * an error); an empty session id names no session; a payload may be an object (a decoded JWT);
 * and a cut-off or issue time of another shape is read strictly as documented.
 */
class TokenRevocationInputsTest extends TestCase
{
    public function test_the_shared_store_is_reachable_by_the_apps_that_use_it(): void
    {
        $this->assertSame(Cache::store(TokenRevocation::STORE), TokenRevocation::store());

        TokenRevocation::store()->put('jwt_revoked:jti-direct', true, 60);
        $this->assertTrue(TokenRevocation::isRevoked('jti-direct'), 'what store() holds is what isRevoked() reads');
    }

    public function test_a_revocation_lasts_its_ttl_and_at_least_one_second(): void
    {
        $this->freezeTime();

        foreach (['jti-ttl-1' => 1, 'jti-ttl-0' => 0, 'jti-ttl-negative' => -30] as $jti => $ttl) {
            TokenRevocation::revoke($jti, $ttl);
            $this->assertTrue(TokenRevocation::isRevoked($jti), "{$jti}: revoked now");
        }
        $this->assertTrue(TokenRevocation::revokeOnce('jti-once-1', 1));
        $this->assertTrue(TokenRevocation::revokeOnce('jti-once-0', 0), 'a token at the end of its life is revoked by this call');
        $this->assertFalse(TokenRevocation::revokeOnce('jti-once-0', 0), 'and only once');
        $this->assertTrue(TokenRevocation::isRevoked('jti-once-0'));

        $this->travel(1)->seconds();

        foreach (['jti-ttl-1', 'jti-ttl-0', 'jti-ttl-negative', 'jti-once-1', 'jti-once-0'] as $jti) {
            $this->assertFalse(TokenRevocation::isRevoked($jti), "{$jti}: gone after one second");
        }
    }

    public function test_a_session_revocation_lasts_its_ttl(): void
    {
        $this->freezeTime();
        TokenRevocation::revokeSession('sid-ttl', 1);
        $this->assertTrue(TokenRevocation::isSessionRevoked('sid-ttl'));

        $this->travel(1)->seconds();
        $this->assertFalse(TokenRevocation::isSessionRevoked('sid-ttl'));
    }

    public function test_an_empty_or_missing_session_id_names_no_session(): void
    {
        TokenRevocation::revokeSession('', 60);

        $this->assertFalse(TokenRevocation::isSessionRevoked(''));
        $this->assertFalse(TokenRevocation::isSessionRevoked(null));
        $this->assertFalse(TokenRevocation::isTokenRevoked(['jti' => 'jti-live', 'sid' => '']));
        $this->assertFalse(TokenRevocation::isTokenRevoked(['jti' => 'jti-live']));

        TokenRevocation::revokeSession('sid-public', 60);
        $this->assertTrue(TokenRevocation::isSessionRevoked('sid-public'));
    }

    public function test_a_payload_may_be_an_object(): void
    {
        TokenRevocation::revoke('jti-object', 60);
        TokenRevocation::revokeSession('sid-object', 60);

        $this->assertTrue(TokenRevocation::isTokenRevoked((object) ['jti' => 'jti-object']));
        $this->assertTrue(TokenRevocation::isTokenRevoked((object) ['jti' => 'jti-other', 'sid' => 'sid-object']));
        $this->assertFalse(TokenRevocation::isTokenRevoked((object) ['jti' => 'jti-other', 'sid' => 'sid-other']));
    }

    public function test_an_issue_time_that_is_no_number_is_before_any_cut_off(): void
    {
        foreach (['a list' => ['x'], 'text' => 'yesterday', 'an object' => new \stdClass, 'true' => true] as $case => $issued) {
            $this->assertTrue(TokenRevocation::isBeforeCutoff(['iat' => $issued], 1), $case);
            $this->assertTrue(TokenRevocation::isBeforeCutoff(['original_iat' => $issued, 'iat' => 1795974267], 1), "{$case} as the session start");
        }
    }

    public function test_an_issue_time_is_read_in_whole_seconds(): void
    {
        // NumericDate claims are whole seconds: a fraction is dropped, never rounded up or kept
        $this->assertFalse(TokenRevocation::isBeforeCutoff(['iat' => -0.5], 0), '-0.5 is second 0, not before it');
        $this->assertFalse(TokenRevocation::isBeforeCutoff(['iat' => '-0.9'], 0));
        $this->assertTrue(TokenRevocation::isBeforeCutoff(['iat' => '99.9'], 100));
        $this->assertFalse(TokenRevocation::isBeforeCutoff(['iat' => '100.9'], 100));
    }

    public function test_a_numeric_cut_off_is_read_as_epoch_seconds(): void
    {
        $this->assertSame(1795974267, TokenRevocation::cutoffTimestamp('1795974267'), 'the epoch as text');
        $this->assertSame(1795974267, TokenRevocation::cutoffTimestamp(1795974267.0), 'a float epoch');
        $this->assertSame(1795974267, TokenRevocation::cutoffTimestamp(1795974267.9), 'whole seconds');
        $this->assertSame(1795974267, TokenRevocation::cutoffTimestamp(1795974267));

        // an epoch too large for an int is the far future: every session is before it, never an error
        $far = TokenRevocation::cutoffTimestamp('99999999999999999999');
        $this->assertIsInt($far);
        $this->assertGreaterThan(4 * 10 ** 18, $far);
        $this->assertTrue(TokenRevocation::isBeforeCutoff(['iat' => time()], '99999999999999999999'));
    }

    public function test_a_cut_off_of_another_type_is_refused_naming_the_type(): void
    {
        foreach (['array' => ['2026-11-29'], 'stdClass' => new \stdClass, 'bool' => true] as $type => $value) {
            try {
                TokenRevocation::cutoffTimestamp($value);
                $this->fail("{$type}: no exception");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame("A session cut-off is a date-time, an epoch or its text, {$type} given", $e->getMessage());
            }
        }
    }
}
