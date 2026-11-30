<?php

namespace NewSolari\Core\Security;

/**
 * Timing parity for a password check against an account that does not exist.
 *
 * A sign-in for an unknown username must cost what one for a known username with a wrong
 * password costs, or the answer time tells which usernames exist. Real hashes are bcrypt at
 * hashing.bcrypt.rounds (Hash::make() with Laravel's default driver; no app sets HASH_DRIVER),
 * and bcrypt's cost is the "$2y$NN$" prefix of the hash: the stand-in is a fixed salt and digest
 * under the configured cost, so password_verify() runs the full key schedule at that cost and
 * then fails. The cost is read from the config on every call, never fixed in code.
 *
 * One implementation for the three stand-ins there were (2026-11-29):
 *  - core's AuthenticationMiddleware, header-credential login: a fixed cost-10 hash, about four
 *    times faster than a real cost-12 check (BCRYPT_ROUNDS=12 in every environment); that login
 *    has since been removed (2026-11-29);
 *  - identity's CredentialVerifier (POST /api/auth/login, the oauth password grant): already at
 *    the configured cost, its own copy of this; it is the user of this class now;
 *  - webos/app/Http/Controllers/Auth/LoginController: the same cost-10 hash; unrouted, deleted.
 */
final class PasswordTiming
{
    /** 22 salt and 31 digest characters of bcrypt's alphabet. */
    private const SALT_AND_DIGEST = 'Kb3xV9yqN2mQ7tR4wZ8sLuJcHf1dG6aPe5oIiYlTnXrBvC0kD.Ms2';

    /** The bcrypt cost real hashes are made with (hashing.bcrypt.rounds), within bcrypt's 4..31. */
    public static function cost(): int
    {
        // Laravel's hashing config is env('BCRYPT_ROUNDS', 12), not cast: an int or the digits as
        // written; anything else is a misconfiguration Hash::make() fails on too (a logged 500)
        $rounds = config('hashing.bcrypt.rounds', 12);
        $cost = match (true) {
            is_int($rounds) => $rounds,
            is_string($rounds) && ctype_digit($rounds) => (int) $rounds,
            default => throw new \InvalidArgumentException('Configuration value for key [hashing.bcrypt.rounds] must be a whole number.'),
        };

        return max(4, min(31, $cost));
    }

    /** A bcrypt hash at the configured cost, to check a password against when there is no account. */
    public static function dummyHash(): string
    {
        return sprintf('$2y$%02d$', self::cost()).self::SALT_AND_DIGEST;
    }

    /**
     * Spend what IdentityUser::authenticate() spends on a wrong password: one bcrypt
     * verification at the configured cost.
     */
    public static function burn(string $password): void
    {
        password_verify($password, self::dummyHash());
    }
}
