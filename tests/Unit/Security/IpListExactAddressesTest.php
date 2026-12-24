<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use NewSolari\Core\Security\SecurityMiddleware;
use Tests\TestCase;

/**
 * An IP list entry without a mask is one address (MUT8-CORE, 2026-12-08: lines a coverage run of
 * core's suite left unrun):
 *
 *  - a deny list of addresses refuses exactly those, an allow list admits exactly those (the
 *    neighbouring address is another client);
 *  - an entry that is no address or range is reported and matches nobody; the others keep working
 *    (what a range holds: AddressListTest).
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

    public function test_a_malformed_entry_is_reported_and_neither_opens_nor_shuts_the_rest(): void
    {
        config(['security.ip_blacklist' => ['203.0.113.0/33', ' 203.0.113.7'], 'security.ip_whitelist' => []]);
        Log::spy();
        $this->assertSame([403, 200], [$this->statusFor('203.0.113.7'), $this->statusFor('203.0.113.8')]);
        Log::shouldHaveReceived('error')->with(
            'Security address list has entries that are no address or CIDR range; they match nobody',
            ['setting' => 'security.ip_blacklist', 'entries' => ['203.0.113.0/33']],
        )->twice();

        config(['security.ip_blacklist' => [], 'security.ip_whitelist' => ['typo']]);
        $this->assertSame(403, $this->statusFor('203.0.113.8'), 'an allow list with only a typo is not "no allow list"');
        Log::shouldHaveReceived('error')->with(\Mockery::any(), ['setting' => 'security.ip_whitelist', 'entries' => ['typo']])->once();
    }

    public function test_good_lists_report_nothing(): void
    {
        config(['security.ip_blacklist' => ['203.0.113.0/24'], 'security.ip_whitelist' => ['198.51.100.0/24']]);
        Log::spy();
        $this->assertSame([200, 403, 403], [$this->statusFor('198.51.100.7'), $this->statusFor('203.0.113.7'), $this->statusFor('192.0.2.1')]);
        Log::shouldNotHaveReceived('error');
    }

    public function test_a_client_address_that_cannot_be_read_is_refused_when_a_list_is_set(): void
    {
        config(['security.ip_blacklist' => ['203.0.113.7'], 'security.ip_whitelist' => []]);
        $this->assertSame(403, $this->statusFor('unknown'));
        config(['security.ip_blacklist' => []]);
        $this->assertSame(200, $this->statusFor('unknown'));
    }

    private function statusFor(string $clientIp): int
    {
        $request = Request::create('/api/notes', 'GET', [], [], [], ['REMOTE_ADDR' => $clientIp]);

        return (new SecurityMiddleware)->handle($request, fn () => response('passed'))->getStatusCode();
    }
}
