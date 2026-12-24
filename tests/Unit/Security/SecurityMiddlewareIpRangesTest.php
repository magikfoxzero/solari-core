<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Http\Request;
use NewSolari\Core\Security\SecurityMiddleware;
use Tests\TestCase;

/**
 * The IP allow and deny lists (security.ip_whitelist / ip_blacklist) match an address exactly or
 * by CIDR range, IPv4 and IPv6, to the bit: a range admits every address inside it and none
 * outside, an address never matches a range of the other family, and a range whose subnet is no
 * address matches nothing. And the fields kept unsanitized (security.raw_fields) are exactly the
 * ones listed: a plain name at the top level, a dotted path at its depth.
 */
class SecurityMiddlewareIpRangesTest extends TestCase
{
    /** @param  list<string>  $whitelist */
    private function admitted(string $ip, array $whitelist, array $blacklist = []): bool
    {
        config(['security.ip_whitelist' => $whitelist, 'security.ip_blacklist' => $blacklist]);
        $request = Request::create('/api/notes', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);

        $status = (new SecurityMiddleware)->handle($request, fn () => response('passed'))->getStatusCode();
        $this->assertContains($status, [200, 403]);

        return $status === 200;
    }

    public function test_an_ipv4_range_admits_exactly_its_addresses(): void
    {
        $range = ['192.168.1.0/24'];
        foreach (['192.168.1.0', '192.168.1.1', '192.168.1.127', '192.168.1.128', '192.168.1.200', '192.168.1.255'] as $inside) {
            $this->assertTrue($this->admitted($inside, $range), "{$inside} is in 192.168.1.0/24");
        }
        foreach (['192.168.0.1', '192.168.0.255', '192.168.2.0', '192.168.3.1', '10.0.0.1'] as $outside) {
            $this->assertFalse($this->admitted($outside, $range), "{$outside} is not in 192.168.1.0/24");
        }

        $this->assertTrue($this->admitted('10.1.2.3', ['10.0.0.0/8']));
        $this->assertFalse($this->admitted('11.0.0.0', ['10.0.0.0/8']));
        $this->assertTrue($this->admitted('172.16.5.4', ['172.16.5.4/32']));
        $this->assertFalse($this->admitted('172.16.5.5', ['172.16.5.4/32']));
        $this->assertTrue($this->admitted('203.0.113.9', ['0.0.0.0/0']), '/0 is every IPv4 address');
    }

    public function test_an_ipv4_deny_range_refuses_exactly_its_addresses(): void
    {
        $this->assertFalse($this->admitted('198.51.100.77', [], ['198.51.100.64/26']));
        $this->assertTrue($this->admitted('198.51.100.63', [], ['198.51.100.64/26']));
        $this->assertTrue($this->admitted('198.51.100.128', [], ['198.51.100.64/26']));
    }

    public function test_an_ipv6_range_admits_exactly_its_addresses(): void
    {
        $this->assertTrue($this->admitted('2001:db8::1', ['2001:db8::/32']));
        $this->assertTrue($this->admitted('2001:db8:ffff:ffff::1', ['2001:db8::/32']));
        $this->assertFalse($this->admitted('2001:db9::1', ['2001:db8::/32']));

        // a mask that is not a whole number of bytes
        $this->assertTrue($this->admitted('2001:db8:8000::1', ['2001:db8:8000::/33']));
        $this->assertTrue($this->admitted('2001:db8:ffff::1', ['2001:db8:8000::/33']));
        $this->assertFalse($this->admitted('2001:db8:7fff::1', ['2001:db8:8000::/33']));

        $this->assertTrue($this->admitted('2001:db8::5', ['2001:db8::5/128']));
        $this->assertFalse($this->admitted('2001:db8::6', ['2001:db8::5/128']));
        $this->assertTrue($this->admitted('2001:db8::6', ['2001:db8::6']), 'an exact address');
    }

    public function test_an_address_never_matches_a_range_of_the_other_family(): void
    {
        $this->assertFalse($this->admitted('192.168.1.5', ['::/0']));
        $this->assertFalse($this->admitted('2001:db8::1', ['0.0.0.0/0']));
        // an IPv4-mapped address is the IPv4 one (this said false until 2026-12-24: a blocked client passed as ::ffff:...)
        $this->assertTrue($this->admitted('::ffff:192.168.1.5', ['192.168.1.0/24']));
        $this->assertFalse($this->admitted('::ffff:192.168.1.5', ['::/0']));
    }

    public function test_a_range_whose_subnet_is_no_address_matches_nothing(): void
    {
        foreach (['999.1.1.1/0', 'not-an-ip/0', '192.168.1/24'] as $range) {
            $this->assertFalse($this->admitted('192.168.1.5', [$range]), "{$range} admits nothing");
            $this->assertTrue($this->admitted('192.168.1.5', [], [$range]), "{$range} denies nothing");
        }
        $this->assertFalse($this->admitted('2001:db8::1', ['2001:db8::zz/32']));
    }

    // ---- security.raw_fields -------------------------------------------------------------------------

    /** @param  array<string, mixed>  $body */
    private function sanitized(array $body): array
    {
        $request = Request::create('/api/prompts', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'], json_encode($body));

        $response = (new SecurityMiddleware)->handle($request, fn (Request $r) => response()->json($r->json()->all()));

        return json_decode((string) $response->getContent(), true);
    }

    public function test_a_dotted_raw_field_is_kept_at_its_path_whatever_else_the_list_holds(): void
    {
        config(['security.raw_fields' => ['prompt_text', 'prompts.*.prompt_text', 'settings.system_prompt']]);

        $out = $this->sanitized([
            'prompts' => [['prompt_text' => 'Reply in <answer>tags</answer>']],
            'settings' => ['system_prompt' => 'Use <b>bold</b>', 'title' => '<b>T</b>'],
        ]);

        $this->assertSame('Reply in <answer>tags</answer>', $out['prompts'][0]['prompt_text']);
        $this->assertSame('Use <b>bold</b>', $out['settings']['system_prompt']);
        $this->assertSame('T', $out['settings']['title'], 'a sibling that is not listed is sanitized');
    }

    public function test_a_key_path_is_read_by_position_whatever_its_keys(): void
    {
        // isRawField(array|string $fieldKey): "key path (any keys: they are renumbered)"
        config(['security.raw_fields' => ['prompt_text', 'prompts.*.prompt_text']]);
        $isRawField = new \ReflectionMethod(SecurityMiddleware::class, 'isRawField');
        $middleware = new SecurityMiddleware;

        $this->assertTrue($isRawField->invoke($middleware, ['field' => 'prompt_text']));
        $this->assertTrue($isRawField->invoke($middleware, [3 => 'prompts', 7 => '0', 9 => 'prompt_text']));
        $this->assertFalse($isRawField->invoke($middleware, [3 => 'prompts', 7 => '0', 9 => 'title']));
    }

    public function test_a_top_level_key_spelled_like_a_dotted_raw_field_is_sanitized(): void
    {
        config(['security.raw_fields' => ['prompts.*.prompt_text']]);

        $out = $this->sanitized(['prompts.*.prompt_text' => '<img src=x onerror=alert(1)>hi']);

        $this->assertSame('hi', $out['prompts.*.prompt_text'], 'a dotted entry names a nested path, never a top-level key');
    }
}
