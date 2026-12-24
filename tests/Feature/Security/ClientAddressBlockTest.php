<?php

namespace NewSolari\Core\Tests\Feature\Security;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Through webos's real kernel: an address block (SECURITY_IP_BLACKLIST) holds for every spelling of the
 * client's address, and no header a client writes takes it past a block or gets somebody else
 * blocked, whether or not its address lies in a range TRUSTED_PROXIES trusts.
 *
 * The web server's mod_remoteip has already put the client into REMOTE_ADDR and leaves in
 * X-Forwarded-For what the client itself wrote. The lists read REMOTE_ADDR because core's global
 * middleware runs before TrustProxies; with TrustProxies first, the "trusted range" cases fail (the
 * header would be believed a second time). On the code before AddressList the mapped cases failed.
 */
class ClientAddressBlockTest extends TestCase
{
    private const BLOCKED = ['203.0.113.0/24', '10.0.0.9', '2001:db8:bad::/48'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['security.ip_blacklist' => self::BLOCKED, 'security.ip_whitelist' => []]);
        Route::get('/api/test-client-address', fn () => response()->json(['value' => true]));
        $this->app->make(Kernel::class); // sets the app's own proxies, which the test then replaces
        TrustProxies::at(['10.0.0.0/8']);
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        parent::tearDown();
    }

    /** @return array<string, array{string, int}> client address, status */
    public static function clients(): array
    {
        return [
            'blocked' => ['203.0.113.7', 403],
            'blocked, mapped' => ['::ffff:203.0.113.7', 403],
            'blocked, mapped in hex, upper case' => ['::FFFF:CB00:7107', 403],
            'blocked, IPv6 in upper case' => ['2001:DB8:BAD::1', 403],
            'blocked, in a trusted range' => ['10.0.0.9', 403],
            'free' => ['198.51.100.1', 200],
            'free, mapped' => ['::ffff:198.51.100.1', 200],
            'free, in a trusted range' => ['10.0.0.8', 200],
        ];
    }

    #[DataProvider('clients')]
    public function test_no_header_of_the_client_changes_the_answer(string $client, int $status): void
    {
        $forged = [null, '198.51.100.1', '203.0.113.7', '10.0.0.9', '203.0.113.7, 198.51.100.1', '198.51.100.1, 203.0.113.7',
            "203.0.113.7, {$client}", "198.51.100.1, {$client}", '198.51.100.1, 10.0.0.1', '203.0.113.7, 10.0.0.1'];
        $answers = [];
        foreach ($forged as $value) {
            Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR); // static: a web request starts without
            $headers = $value === null ? [] : ['X-Forwarded-For' => $value, 'X-Real-IP' => $value, 'CF-Connecting-IP' => $value, 'Forwarded' => "for={$value}"];
            $answers[$value ?? 'none'] = $this->withServerVariables(['REMOTE_ADDR' => $client])
                ->withHeaders($headers)->getJson('/api/test-client-address')->getStatusCode();
            $this->flushHeaders();
        }
        $this->assertSame(array_fill_keys(array_keys($answers), $status), $answers);
    }
}
