<?php

namespace NewSolari\Core\Tests\Unit\Security;

use NewSolari\Core\Security\PasswordTiming;
use Tests\TestCase;

/**
 * PasswordTiming::burn() is a sign-in for an unknown username costing what a wrong password for a
 * known one costs: one bcrypt verification at the configured cost (identity's CredentialVerifier
 * calls it). Its only effect is the time it takes, so the time is what is checked: at cost 12 a
 * bcrypt verification runs 2^12 rounds of its key schedule, hundreds of milliseconds on this
 * hardware and never under 20; a burn that verified nothing would take microseconds.
 */
class PasswordTimingBurnTest extends TestCase
{
    public function test_burn_spends_a_bcrypt_verification_at_the_configured_cost(): void
    {
        config(['hashing.bcrypt.rounds' => 12]);

        $start = hrtime(true);
        PasswordTiming::burn('a wrong password');
        $milliseconds = (hrtime(true) - $start) / 1e6;

        $this->assertGreaterThan(20.0, $milliseconds, 'a cost-12 bcrypt verification was spent');
    }
}
