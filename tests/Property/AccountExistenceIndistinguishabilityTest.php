<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Eris\Generators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Firebase\JWT\JWT;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Identity\Mail\EmailChangeProposedMail;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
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
 *    allowCredentials of the named account, and the orphan answer with its masked address);
 *  - an admin's creation of an account naming the address (owner's answer 17: an invitation to a
 *    free address, the owner's notice for a taken one), then the account read back and its
 *    invitation re-sent;
 *  - an admin's proposal of the address for another account (owner's answer 16), confirmed by
 *    that account's verified address - or, for an account without one, approved by a system user
 *    - and the account read back, then the admin's "send a link" for it.
 *
 * Both admin properties run in a random AUTH_MODE (owner, 2026-12-01: "fix the passkeys only"):
 * in passkeys_only the re-sent invitation is the one the holder registers a passkey with, and an
 * admin's link is the account recovery link instead of a password reset link - each mode's answers
 * must not tell a taken address from a free one either.
 *
 * The admin properties are played by a signed-in admin (a system user, or the world's partition
 * admin): an admin is not a holder of the address either, and must learn nothing of it.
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
            // the global limit too (RateLimitingMiddleware: per user and path, else route and IP;
            // clamped at max_attempts_limit): deep mode plays each input in three AUTH_MODEs, and
            // one world's ~3,000 creations within a minute on one route answered 429
            'ratelimits.global.max_attempts' => 100000,
            'ratelimits.global.max_attempts_limit' => 100000,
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

    /**
     * The admins who act in the worlds: a system user (homed in neither) and each world's
     * partition admin; with a real session token each (the authentication middleware as in
     * production). Write limits lifted like the others.
     *
     * @return array{system: array{0: IdentityUser, 1: string}, K: array{0: IdentityUser, 1: string}, U: array{0: IdentityUser, 1: string}}
     */
    private function admins(): array
    {
        config(['ratelimits.write.standard' => ['max_attempts' => 100000, 'decay_minutes' => 1]]);
        $admin = Permission::where('name', 'partitions.admin')->first() ?? Permission::create(['name' => 'partitions.admin',
            'permission_type' => 'system', 'entity_type' => 'partitions']);
        IdentityPartition::create(['record_id' => 'partition-ix-admins', 'name' => 'partition-ix-admins', 'is_active' => true]);

        $make = function (string $username, string $partitionId) {
            $user = IdentityUser::create(['partition_id' => $partitionId, 'username' => $username, 'email' => "{$username}@example.test",
                'password_hash' => self::PASSWORD, 'password_required' => true, 'is_active' => true, 'email_verified_at' => now()]);
            $user->partitions()->attach($partitionId);

            return $user;
        };
        $root = $make('ix_root', 'partition-ix-admins');
        $root->setSystemUser(true);
        $out = ['system' => [$root, $this->tokenFor($root)]];
        foreach (['K' => self::KNOWN, 'U' => self::UNKNOWN] as $world => $partitionId) {
            $group = Group::create(['name' => 'Partition Admins', 'partition_id' => $partitionId, 'is_active' => true]);
            $group->assignPermission($admin->record_id);
            $padmin = $make('ix_padmin_'.$world, $partitionId);
            $group->addUser($padmin->record_id);
            $out[$world] = [$padmin, $this->tokenFor($padmin)];
        }

        return $out;
    }

    private function tokenFor(IdentityUser $user): string
    {
        $now = time();

        return JWT::encode([
            'iss' => config('jwt.oidc.issuer', 'https://auth.test.local'), 'aud' => 'solari',
            'iat' => $now - 60, 'nbf' => $now - 60, 'exp' => $now + 86400, 'original_iat' => $now - 60,
            'jti' => md5('ix-jti|'.$user->record_id), 'sid' => md5('ix-sid|'.$user->record_id), 'sub' => $user->record_id,
            'partition_id' => $user->partition_id, 'username' => $user->username,
            'is_system_user' => $user->isSystemUser(), 'is_active' => true,
        ], (string) file_get_contents(base_path('tests/fixtures/oidc-test-private.pem')), 'RS256', (string) config('jwt.oidc.key_id', 'test-key-1'));
    }

    /** An admin's request in the world of $partitionId, as $who ('system' or the world's partition admin). */
    private function asAdmin(array $admins, string $who, string $partitionId, string $method, string $uri, ?array $body = null): TestResponse
    {
        $this->flushHeaders();
        [, $token] = $admins[$who === 'system' ? 'system' : ($partitionId === self::KNOWN ? 'K' : 'U')];
        $this->withServerVariables(['REMOTE_ADDR' => $partitionId === self::KNOWN ? '10.9.0.1' : '10.9.0.2']);

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'X-Partition-ID' => $partitionId])->json($method, $uri, $body ?? []);
    }

    /**
     * seen() with what an administration answer carries by nature blanked as well: the pivot rows'
     * ids, the account's id ($same) and its time stamps (each world's rows are written a moment
     * apart).
     */
    private function seenByAdmin(TestResponse $response, string $partitionId, array $same): array
    {
        [$status, $body, $headers] = $this->seen($response, $partitionId);
        $blank = function (mixed $value) use (&$blank, $same): mixed {
            if (is_array($value)) {
                $out = [];
                foreach ($value as $k => $v) {
                    $out[$k] = in_array($k, ['user_id', 'group_id', 'id'], true) || (is_string($k) && str_ends_with($k, '_at')) ? '*' : $blank($v);
                }

                return $out;
            }

            return in_array($value, $same, true) ? 'SAME' : $value;
        };

        return [$status, $blank($body), $headers];
    }

    /** Every AUTH_MODE: each admin property's input is played in each of them. */
    private const MODES = ['passwords_only', 'hybrid', 'passkeys_only'];

    /** The deployment's AUTH_MODE (passkeys.enabled as config/passkeys.php derives it). */
    private static function useMode(string $mode): void
    {
        config(['passkeys.mode' => $mode, 'passkeys.enabled' => $mode !== 'passwords_only']);
    }

    public function test_admin_creation_tells_nothing_of_the_address(): void
    {
        $admins = $this->admins();

        $this->property(20)->forAll(
            Generators::elements('ix@example.test', 'IX@example.test'),
            Generators::elements('system', 'partition'),
            Generators::elements(null, 'Ada'),
            Generators::bool(),
        )->then(function (string $address, string $who, ?string $firstName, bool $resend) use ($admins): void {
            foreach (self::MODES as $mode) {
                self::useMode($mode);
                $username = 'ixnew'.++$this->run;

                $play = function (string $partitionId) use ($address, $who, $firstName, $resend, $username, $admins): array {
                    $created = $this->asAdmin($admins, $who, $partitionId, 'POST', '/api/users', array_filter([
                        'username' => $username, 'email' => $address, 'first_name' => $firstName, 'partition_id' => $partitionId,
                    ], fn ($v) => $v !== null));
                    if ($partitionId === self::UNKNOWN) { // non-vacuous: the free address's creation works
                        $this->assertSame(201, $created->status(), 'the creation itself works (else the worlds agree on nothing): '.$created->getContent());
                    }
                    $id = (string) $created->json('result.record_id');
                    $transcript = [$this->seenByAdmin($created, $partitionId, [$id])];
                    if ($resend) {
                        $resent = $this->asAdmin($admins, $who, $partitionId, 'POST', "/api/users/{$id}/password-reset-link");
                        if ($partitionId === self::UNKNOWN) { // non-vacuous: the invitation goes out again, in every mode
                            $this->assertSame(200, $resent->status(), 'the re-send itself works: '.$resent->getContent());
                        }
                        $transcript[] = $this->seenByAdmin($resent, $partitionId, [$id]);
                    }
                    $transcript[] = $this->seenByAdmin($this->asAdmin($admins, $who, $partitionId, 'GET', "/api/users/{$id}"), $partitionId, [$id]);

                    return $transcript;
                };

                $this->assertSameTranscripts($play(self::KNOWN), $play(self::UNKNOWN), [$address, $who, $firstName, $resend, $mode]);
            }
        });
    }

    public function test_admin_proposal_tells_nothing_of_the_address(): void
    {
        $admins = $this->admins();

        $this->property(20)->forAll(
            Generators::elements('ix@example.test', 'IX@example.test'),
            Generators::elements('system', 'partition'),
            Generators::bool(), // the target has a verified address (it confirms) or none (a system user approves)
        )->then(function (string $address, string $who, bool $verified) use ($admins): void {
            foreach (self::MODES as $mode) {
                self::useMode($mode);
                $run = ++$this->run;
                $targets = [];
                foreach ([self::KNOWN, self::UNKNOWN] as $partitionId) {
                    $target = IdentityUser::create(['partition_id' => $partitionId, 'username' => 'ixtgt'.$run,
                        'email' => $verified ? "target{$run}@example.test" : null, 'password_hash' => self::PASSWORD,
                        'password_required' => true, 'is_active' => true, 'email_verified_at' => $verified ? now() : null]);
                    $target->partitions()->attach($partitionId);
                    $targets[$partitionId] = (string) $target->record_id;
                }

                $play = function (string $partitionId) use ($address, $who, $verified, $admins, $targets, $run, $mode): array {
                    $id = $targets[$partitionId];
                    $proposed = $this->asAdmin($admins, $who, $partitionId, 'PUT', "/api/users/{$id}", ['email' => $address]);
                    // non-vacuous: in the world where the address is free each step works (the other
                    // world's answers are compared with these below)
                    $free = $partitionId === self::UNKNOWN;
                    if ($free) {
                        $this->assertSame(200, $proposed->status(), 'the proposal itself works');
                    }
                    $transcript = [$this->seenByAdmin($proposed, $partitionId, [$id])];
                    $agreed = null;
                    if ($verified) {
                        // the account's verified address confirms (the newest confirmation link it got
                        // in this world: the other world's target is asked only after this one plays)
                        $mail = Mail::sent(EmailChangeProposedMail::class, fn ($m) => $m->hasTo("target{$run}@example.test"))->last();
                        if ($free) {
                            $this->assertNotNull($mail, 'the verified address was asked');
                        }
                        if ($mail === null) {
                            $transcript[] = 'no confirmation link was mailed'; // differs from the free world's
                        } else {
                            parse_str((string) parse_url($mail->confirmUrl, PHP_URL_QUERY), $query);
                            $this->flushHeaders();
                            // an anonymous request: the test app keeps the admin's guard from the request
                            // before (a fresh request in production has no user; with one, PartitionScope
                            // would deny the account's lookup)
                            $this->app['auth']->forgetGuards();
                            // an address of its own for every run: confirm-change is behind
                            // EmailRateLimitMiddleware, per address and path, at most 100 a minute
                            // whatever the config asks; deep mode's ~100 confirmations from one
                            // address within a minute (on real time: this property sets no clock)
                            // answered 429 on a fast machine
                            $this->withServerVariables(['REMOTE_ADDR' => sprintf('10.%d.%d.%d', 10 + intdiv($run, 250), $run % 250, $partitionId === self::KNOWN ? 1 : 2)]);
                            $agreed = $this->postJson('/api/auth/email/confirm-change', ['token' => (string) $query['token']]);
                            $transcript[] = $this->seen($agreed, $partitionId);
                        }
                    } else {
                        $agreed = $this->asAdmin($admins, 'system', $partitionId, 'POST', "/api/users/{$id}/email-proposal/approve");
                        $transcript[] = $this->seenByAdmin($agreed, $partitionId, [$id]);
                    }
                    if ($free) {
                        $this->assertSame(200, $agreed?->status(), 'the confirmation / approval itself works: '.$agreed?->getContent());
                    }
                    $transcript[] = $this->seenByAdmin($this->asAdmin($admins, $who, $partitionId, 'GET', "/api/users/{$id}"), $partitionId, [$id]);

                    // the admin's "send a link": the mode's link (passkeys_only: the recovery link) to
                    // the verified address only - the account's own, or (none) nothing
                    $link = $this->asAdmin($admins, $who, $partitionId, 'POST', "/api/users/{$id}/password-reset-link");
                    if ($free) {
                        $this->assertSame($verified ? 200 : 422, $link->status(), 'the link itself is the mode\'s: '.$link->getContent());
                        if ($verified) {
                            $this->assertSame($mode === 'passkeys_only'
                                ? 'A recovery link has been sent to the email address on the account: its holder sets up a new passkey with it.'
                                : 'A password reset link has been sent to the email address on the account.', $link->json('result.message'));
                        }
                    }
                    $transcript[] = $this->seenByAdmin($link, $partitionId, [$id]);

                    return $transcript;
                };

                $this->assertSameTranscripts($play(self::KNOWN), $play(self::UNKNOWN), [$address, $who, $verified, $mode]);
            }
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
