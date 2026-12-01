<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Eris\Generators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\RegistrySetting;
use NewSolari\Identity\Models\UserPasskey;

/**
 * No account-existence leaks on the public routes (owner, 2026-12-01; verification/coverage/
 * identity.md IDENT-18): a client that has not proved it holds an account cannot tell whether an
 * account, an e-mail address or an account state exists. Two worlds that differ only in that:
 * partition K, where the name `ix_member` and the address `ix@example.test` belong to an account
 * (with a passkey; an orphan account `ix_orphan`; the account in a random state), and partition U,
 * where nothing does. The same random sequence of requests is played in each world - from its own
 * address, on the same clock - and the two response transcripts (status, body with random ids and
 * the partition's id blanked, Content-Type, Retry-After) must be identical:
 *
 *  - login: wrong passwords with random waits between them (the failure counter, backoff and
 *    lockout: ERRMSG's first oracle, 429 / locked only for real accounts);
 *  - registration with the account's address vs a free one, then a resend of its verification
 *    (the second: the unique rule's 422 on a taken address);
 *  - passkey sign-in options asked with the account's name, the orphan's, or none (the third:
 *    allowCredentials of the named account, and the orphan answer with its masked address).
 *
 * Per-IP rate limits (keyed by the address alone) are lifted here: each world has its own address
 * and they cannot depend on a name. Timing is equal by design (PasswordTiming::burn, mail after
 * the answer) and not measured.
 */
final class AccountExistenceIndistinguishabilityTest extends PropertyTestCase
{
    use RefreshDatabase;

    private const KNOWN = 'partition-ix-known';

    private const UNKNOWN = 'partition-ix-unknown';

    private const ADDRESS = 'ix@example.test';

    private const PASSWORD = 'Real-Password-123!';

    private int $run = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config([
            'ratelimits.auth.login' => ['max_attempts' => 100000, 'decay_minutes' => 1],
            'ratelimits.auth.register' => ['max_attempts' => 100000, 'decay_minutes' => 1],
            'ratelimits.passkey.authenticate' => ['max_attempts' => 100000, 'decay_minutes' => 1],
            'ratelimits.email' => ['max_attempts' => 100000, 'decay_minutes' => 1],
        ]);

        foreach ([self::KNOWN, self::UNKNOWN] as $partitionId) {
            IdentityPartition::create(['record_id' => $partitionId, 'name' => $partitionId, 'is_active' => true]);
            foreach ([['system', 'system.registration.enabled', null], ['partition', 'partition.registration.enabled', $partitionId]] as [$scope, $key, $scopeId]) {
                if ($scope === 'system' && RegistrySetting::where('key', $key)->exists()) {
                    continue;
                }
                RegistrySetting::create(['scope' => $scope, 'key' => $key, 'value' => 'true', 'scope_id' => $scopeId, 'partition_id' => $scopeId]);
            }
        }

        $member = IdentityUser::create(['partition_id' => self::KNOWN, 'username' => 'ix_member', 'email' => self::ADDRESS,
            'password_hash' => self::PASSWORD, 'password_required' => true, 'is_active' => true, 'email_verified_at' => now()]);
        $member->partitions()->attach(self::KNOWN);
        UserPasskey::create(['user_id' => $member->record_id, 'credential_id' => random_bytes(32), 'public_key' => random_bytes(77),
            'sign_count' => 0, 'transports' => ['internal'], 'device_name' => 'ix key', 'aaguid' => '00000000-0000-0000-0000-000000000000']);
        $orphan = IdentityUser::create(['partition_id' => self::KNOWN, 'username' => 'ix_orphan', 'email' => 'orphan-ix@example.test',
            'password_hash' => null, 'password_required' => false, 'is_active' => true]);
        $orphan->partitions()->attach(self::KNOWN);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(null);
        parent::tearDown();
    }

    /** The account the known world holds, put in $state (what a non-holder must not learn). */
    private function stateTheAccount(string $state): void
    {
        IdentityUser::withoutGlobalScopes()->where('username', 'ix_member')->update([
            'is_active' => $state !== 'inactive',
            'requires_email_verification' => $state === 'unverified',
            'email_verified_at' => $state === 'unverified' ? null : now(),
            'password_change_required' => $state === 'must_change',
            'password_required' => $state !== 'passkeys_only',
        ]);
    }

    /**
     * A response as a client sees it, with what differs by nature blanked: random ids, the
     * partition's id and the name/address/ip the request itself carried.
     *
     * @return array{0: int, 1: mixed, 2: array<string, string|null>}
     */
    private function seen(TestResponse $response, string $partitionId): array
    {
        $body = json_decode((string) $response->getContent(), true);
        $blank = function (mixed $value) use (&$blank, $partitionId): mixed {
            if (is_array($value)) {
                $out = [];
                foreach ($value as $k => $v) {
                    $out[$k] = in_array($k, ['challenge', 'session_id', 'record_id', 'temporary_token', 'created_at', 'updated_at'], true) ? '*' : $blank($v);
                }

                return $out;
            }

            return $value === $partitionId ? 'PARTITION' : $value;
        };

        return [$response->status(), $blank($body), [
            'content-type' => $response->headers->get('Content-Type'),
            'retry-after' => $response->headers->get('Retry-After'),
        ]];
    }

    /** Play $steps in the world of $partitionId from its own address, on the clock from $start. */
    private function world(string $partitionId, int $start, \Closure $steps): array
    {
        Carbon::setTestNow(Carbon::createFromTimestamp($start, 'UTC'));
        $this->flushHeaders();
        $this->withServerVariables(['REMOTE_ADDR' => $partitionId === self::KNOWN ? '10.9.0.1' : '10.9.0.2']);

        return $steps($partitionId);
    }

    private function assertSameTranscripts(array $known, array $unknown, mixed $input): void
    {
        $this->assertSame($unknown, $known, 'a non-holder told the worlds apart; input '.self::show($input)
            ."\nknown:   ".json_encode($known)."\nunknown: ".json_encode($unknown));
    }

    public function test_login_attempts_tell_nothing_of_the_name(): void
    {
        $this->property(40)->forAll(
            Generators::elements('active', 'inactive', 'unverified', 'must_change', 'passkeys_only'),
            Generators::seq(Generators::tuple(Generators::choose(0, 75), Generators::elements('Wrong-Password-1!', 'Guess-Password-2!', 'ix_member', ''))),
        )->then(function (string $state, array $attempts): void {
            $attempts = array_slice($attempts, 0, 14);
            $this->stateTheAccount($state);
            $start = 1_900_000_000 + 1_000_000 * ++$this->run; // a clock of its own for every run

            $play = function (string $partitionId) use ($attempts, $start): array {
                $transcript = [];
                $now = $start;
                foreach ($attempts as [$wait, $password]) {
                    $now += $wait;
                    Carbon::setTestNow(Carbon::createFromTimestamp($now, 'UTC'));
                    $transcript[] = $this->seen($this->postJson('/api/auth/login', [
                        'username' => 'ix_member', 'password' => $password === '' ? 'x' : $password, 'partition_id' => $partitionId,
                    ]), $partitionId);
                }

                return $transcript;
            };

            $this->assertSameTranscripts($this->world(self::KNOWN, $start, $play), $this->world(self::UNKNOWN, $start, $play), [$state, $attempts]);
        });
    }

    public function test_registration_tells_nothing_of_the_address(): void
    {
        $this->property(25)->forAll(
            Generators::elements('ix@example.test', 'IX@example.test'),
            Generators::elements(null, 'Ada', 'Grace'),
            Generators::bool(),
        )->then(function (string $address, ?string $firstName, bool $resend): void {
            $username = 'ixreg'.++$this->run;
            $start = 1_900_000_000 + 1_000_000 * $this->run;

            $play = function (string $partitionId) use ($address, $firstName, $resend, $username): array {
                $transcript = [$this->seen($this->postJson('/api/auth/register', array_filter([
                    'username' => $username, 'email' => $address, 'first_name' => $firstName,
                    'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD, 'partition_id' => $partitionId,
                ], fn ($v) => $v !== null)), $partitionId)];
                if ($resend) {
                    $transcript[] = $this->seen($this->postJson('/api/auth/email/resend', ['email' => $address, 'partition_id' => $partitionId]), $partitionId);
                }

                return $transcript;
            };

            $this->assertSameTranscripts($this->world(self::KNOWN, $start, $play), $this->world(self::UNKNOWN, $start, $play), [$address, $firstName, $resend]);
        });
    }

    public function test_passkey_sign_in_options_tell_nothing_of_the_name(): void
    {
        config(['passkeys.mode' => 'passkeys_only']); // where an orphan account was told it is one

        $this->property(25)->forAll(
            Generators::seq(Generators::elements('ix_member', 'ix_orphan', 'none')),
        )->then(function (array $names): void {
            $names = array_slice($names, 0, 6);
            $start = 1_900_000_000 + 1_000_000 * ++$this->run;

            $play = function (string $partitionId) use ($names): array {
                $transcript = [];
                foreach ($names as $name) {
                    $body = $name === 'none' ? ['partition_id' => $partitionId] : ['username' => $name, 'partition_id' => $partitionId];
                    $transcript[] = $this->seen($this->postJson('/api/passkeys/authenticate/options', $body), $partitionId);
                }

                return $transcript;
            };

            $this->assertSameTranscripts($this->world(self::KNOWN, $start, $play), $this->world(self::UNKNOWN, $start, $play), $names);
        });
    }
}
