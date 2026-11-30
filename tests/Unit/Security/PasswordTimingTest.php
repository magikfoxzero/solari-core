<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Support\Facades\Hash;
use NewSolari\Core\Security\PasswordTiming;
use Tests\TestCase;

/**
 * The stand-in hash for unknown usernames is bcrypt at the cost real hashes are made with
 * (hashing.bcrypt.rounds), whatever that is configured to — never a cost fixed in code.
 */
class PasswordTimingTest extends TestCase
{
    public function test_the_stand_in_has_the_cost_real_hashes_are_made_with(): void
    {
        foreach ([4, 10, 12, 13] as $rounds) {
            config(['hashing.bcrypt.rounds' => $rounds]);
            Hash::forgetDrivers(); // the bcrypt hasher reads its rounds when it is created

            $real = password_get_info(Hash::make('a real password'));
            $standIn = password_get_info(PasswordTiming::dummyHash());

            $this->assertSame('2y', $standIn['algo'], "rounds {$rounds}");
            $this->assertSame($rounds, $standIn['options']['cost'], "rounds {$rounds}");
            $this->assertSame($real['options']['cost'], $standIn['options']['cost'], "rounds {$rounds}: same cost as Hash::make()");
        }
    }

    public function test_no_password_matches_the_stand_in(): void
    {
        config(['hashing.bcrypt.rounds' => 4]);

        foreach (['', 'password', 'AdminPassword123!'] as $password) {
            $this->assertFalse(password_verify($password, PasswordTiming::dummyHash()));
        }
    }

    public function test_the_cost_stays_within_what_bcrypt_accepts(): void
    {
        config(['hashing.bcrypt.rounds' => 2]);
        $this->assertSame(4, PasswordTiming::cost());

        config(['hashing.bcrypt.rounds' => 40]);
        $this->assertSame(31, PasswordTiming::cost());
    }

    public function test_without_a_configured_cost_the_stand_in_uses_the_hashers_default(): void
    {
        // no hashing.bcrypt.rounds at all: Hash::make() falls back to BcryptHasher's own default
        // cost, so the stand-in must use that same cost
        $bcrypt = config('hashing.bcrypt');
        unset($bcrypt['rounds']);
        config(['hashing.bcrypt' => $bcrypt]);
        Hash::forgetDrivers();

        $real = password_get_info(Hash::make('a real password'));

        $this->assertSame($real['options']['cost'], PasswordTiming::cost());
        $this->assertSame($real['options']['cost'], password_get_info(PasswordTiming::dummyHash())['options']['cost']);
    }

    public function test_a_cost_written_as_digits_is_that_cost(): void
    {
        // env('BCRYPT_ROUNDS') is text: '11' is cost 11, as for Hash::make()
        config(['hashing.bcrypt.rounds' => '11']);
        Hash::forgetDrivers();

        $this->assertSame(11, PasswordTiming::cost());
        $this->assertSame(password_get_info(Hash::make('x'))['options']['cost'], PasswordTiming::cost());
    }

    public function test_a_cost_that_is_no_whole_number_is_a_configuration_error(): void
    {
        // values Hash::make() cannot hash with either: refused with the configuration's name
        foreach (['eleven', '', ['12']] as $rounds) {
            config(['hashing.bcrypt.rounds' => $rounds]);
            try {
                PasswordTiming::cost();
                $this->fail('rounds '.var_export($rounds, true).' was accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('hashing.bcrypt.rounds', $e->getMessage());
            }
        }
    }
}
