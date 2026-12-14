<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Http\Request;
use NewSolari\Core\Security\SecurityMiddleware;
use Tests\TestCase;

/**
 * An IP list entry without a mask is one address (MUT8-CORE, 2026-12-08: lines a coverage run of
 * core's suite left unrun):
 *
 *  - a deny list of addresses refuses exactly those, an allow list admits exactly those (the
 *    neighbouring address is another client);
 *  - ipv6CidrMatch() (protected, for subclasses) matches nothing it cannot read as an address,
 *    on either side, even with a /0 mask, which matches every address it can read.
 */
class IpListExactAddressesTest extends TestCase
{
    public function test_an_entry_without_a_mask_is_exactly_one_address(): void
    {
        config(['security.ip_blacklist' => ['203.0.113.7', '2001:db8::7'], 'security.ip_whitelist' => []]);
        $this->assertSame([403, 200, 403, 200], [
            $this->statusFor('203.0.113.7'), $this->statusFor('203.0.113.8'), $this->statusFor('2001:db8::7'), $this->statusFor('2001:db8::8'),
        ], 'deny list');

        config(['security.ip_blacklist' => [], 'security.ip_whitelist' => ['10.1.2.3', '2001:db8::3']]);
        $this->assertSame([200, 403, 200, 403], [
            $this->statusFor('10.1.2.3'), $this->statusFor('10.1.2.4'), $this->statusFor('2001:db8::3'), $this->statusFor('2001:db8::4'),
        ], 'allow list');
    }

    public function test_ipv6_cidr_match_matches_nothing_it_cannot_read(): void
    {
        $middleware = new class extends SecurityMiddleware
        {
            public function ipv6Matches(string $ip, string $subnet, int $mask): bool
            {
                return $this->ipv6CidrMatch($ip, $subnet, $mask);
            }
        };

        $this->assertTrue($middleware->ipv6Matches('2001:db8::1', '::', 0), '/0: every address it can read');
        $this->assertTrue($middleware->ipv6Matches('2001:db8::1', '2001:db8::', 32));
        foreach ([['not-an-address', '::'], ['2001:db8::1', 'not-a-subnet'], ['', ''], ['2001:db8::1', '']] as [$ip, $subnet]) {
            $this->assertFalse($middleware->ipv6Matches($ip, $subnet, 0), "'$ip' in '$subnet/0'");
        }
    }

    private function statusFor(string $clientIp): int
    {
        $request = Request::create('/api/notes', 'GET', [], [], [], ['REMOTE_ADDR' => $clientIp]);

        return (new SecurityMiddleware)->handle($request, fn () => response('passed'))->getStatusCode();
    }
}
