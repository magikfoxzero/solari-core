<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Http\Request;
use NewSolari\Core\Security\SecurityMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An IP list entry whose CIDR mask is not a whole number of bits within its family's range
 * ('10.0.0.0/', '10.0.0.0/abc', '10.0.0.0/-8', '10.0.0.0/33', '2001:db8::/129', or two masks,
 * '10.0.0.0/8/16') is no range: it matches nothing, as an entry whose subnet is no address
 * already does.
 *
 * The mask was read with (int): '' and 'abc' became /0 and a negative mask a shift past every
 * bit, so such an entry matched EVERY address of its family - an allow list with one typo admitted
 * every client, a deny list refused everyone; a mask over 32 (IPv4) threw ArithmeticError ("Bit
 * shift by negative number": every request answered 500), and one over 128 (IPv6) read past the
 * end of the address.
 */
class SecurityMiddlewareMalformedRangeTest extends TestCase
{
    /**
     * The HTTP status the middleware answers a GET from $ip with these lists configured.
     *
     * @param  list<string>  $whitelist
     * @param  list<string>  $blacklist
     */
    private function answer(string $ip, array $whitelist, array $blacklist = []): int
    {
        config(['security.ip_whitelist' => $whitelist, 'security.ip_blacklist' => $blacklist]);
        $request = Request::create('/api/notes', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);

        return (new SecurityMiddleware)->handle($request, fn () => response('passed'))->getStatusCode();
    }

    /** @return array<string, array{0: string, 1: string}> range, an address its subnet would cover */
    public static function malformedRanges(): array
    {
        return [
            'IPv4, no mask' => ['10.0.0.0/', '192.168.1.5'],
            'IPv4, a word' => ['10.0.0.0/abc', '192.168.1.5'],
            'IPv4, digits and a word' => ['10.0.0.0/8x', '10.1.2.3'],
            'IPv4, -1' => ['10.0.0.0/-1', '192.168.1.5'],
            'IPv4, -8' => ['10.0.0.0/-8', '192.168.1.5'],
            'IPv4, 33' => ['10.0.0.0/33', '10.0.0.0'],
            'IPv4, two masks' => ['10.0.0.0/8/16', '10.1.2.3'],
            'IPv6, no mask' => ['2001:db8::/', '2001:db9::1'],
            'IPv6, a word' => ['2001:db8::/abc', '2001:db9::1'],
            'IPv6, -1' => ['2001:db8::/-1', '2001:db9::1'],
            'IPv6, -8' => ['2001:db8::/-8', '2001:db9::1'],
            'IPv6, 129' => ['2001:db8::/129', '2001:db8::'],
            'IPv6, 200' => ['2001:db8::/200', '2001:db8::'],
        ];
    }

    #[DataProvider('malformedRanges')]
    public function test_an_allow_list_entry_with_a_malformed_mask_admits_no_one(string $range, string $ip): void
    {
        $this->assertSame(403, $this->answer($ip, [$range]), "{$range} admitted {$ip}");
    }

    #[DataProvider('malformedRanges')]
    public function test_a_deny_list_entry_with_a_malformed_mask_denies_no_one(string $range, string $ip): void
    {
        $this->assertSame(200, $this->answer($ip, [], [$range]), "{$range} denied {$ip}");
    }

    public function test_masks_at_the_bounds_still_match(): void
    {
        $this->assertSame(200, $this->answer('203.0.113.9', ['0.0.0.0/0']));
        $this->assertSame(200, $this->answer('10.0.0.1', ['10.0.0.1/32']));
        $this->assertSame(403, $this->answer('10.0.0.2', ['10.0.0.1/32']));
        $this->assertSame(200, $this->answer('2001:db9::1', ['::/0']));
        $this->assertSame(200, $this->answer('2001:db8::1', ['2001:db8::1/128']));
        $this->assertSame(403, $this->answer('2001:db8::2', ['2001:db8::1/128']));
    }
}
