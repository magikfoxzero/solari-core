<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NewSolari\Core\Security\MaintenanceMode;
use Tests\TestCase;

/**
 * The maintenance 503 read the expected downtime as $state['retry'], but getState() names it
 * 'retry_after': every 503 said Retry-After: 300 (the default), whatever `enable(..., 120)` or
 * `artisan down --retry=120` had set.
 */
class MaintenanceModeRetryAfterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MaintenanceMode::disable();
    }

    protected function tearDown(): void
    {
        MaintenanceMode::disable();
        parent::tearDown();
    }

    public function test_the_503_carries_the_retry_after_maintenance_was_enabled_with(): void
    {
        MaintenanceMode::enable('Upgrading the database', 120);

        // an address outside app.maintenance_bypass_ips (Request::create() defaults to 127.0.0.1)
        $request = Request::create('/api/notes', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.1']);
        $request->headers->set('X-Test-Maintenance', '1'); // enforce maintenance in the testing env

        $response = (new MaintenanceMode)->handle($request, fn () => response('not in maintenance'));

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('120', $response->headers->get('Retry-After'));
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(120, $response->getData(true)['retry_after']);
        $this->assertSame('Upgrading the database', $response->getData(true)['result']);
    }
}
