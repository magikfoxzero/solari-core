<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/TenantWorld.php';
require_once __DIR__.'/Support/RouteSweep.php';
require_once __DIR__.'/Support/RequestPlans.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Core\Tests\Property\Support\RequestPlans;
use NewSolari\Core\Tests\Property\Support\RouteSweep;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use PHPUnit\Framework\Attributes\Test;

/**
 * Must change password, across every app core serves (verification/tla/iam InvMustChange): while
 * an account's identity_users.password_change_required is set, every authenticated route of every
 * module - the live router, so a new route is swept without a change here - answers 403 with
 * `password_change_required: true`, except the account's own password change, reading its own
 * account and ending its own sessions (the reference below, written from the policy, not read from
 * the middleware). The microservices run this same middleware class; the notes service's own
 * suite checks one of them (MustChangePasswordRefusedTest).
 *
 * Every authenticated route, as A's member (every permission a route names but partitions.admin)
 * and as A's partition admin, both flagged, with an RS256 token through AuthenticationMiddleware;
 * each request is also judged as the tenant sweep judges it (Support/RouteSweep): a refused request
 * changed no row, no 5xx, nothing of B's shown. The control: with the flag cleared the same token
 * reaches the routes (the probe answers 200), so the refusals are the flag's.
 */
class MustChangePasswordSweepTest extends PropertyTestCase
{
    use RefreshDatabase;
    use RouteSweep;

    private const ACTORS = ['a_member', 'a_admin'];

    private const PROBE = 'api/modules/frontend-manifest';

    private RequestPlans $plans;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->assertTrue(Schema::hasColumn('identity_users', 'password_change_required'), 'identity_users.password_change_required (migration 2026_11_30_000040)');
        $this->setFlag(true);
        $this->baseline = $this->world->snapshot();
        $this->plans = new RequestPlans($this->world);
    }

    private function setFlag(bool $on): void
    {
        DB::table('identity_users')->whereIn('record_id', array_map(fn (string $a) => TenantWorld::userId($a), self::ACTORS))
            ->update(['password_change_required' => $on]);
    }

    /** The policy: what a flagged account may still do (its own id only for the change). */
    private static function allowed(string $method, string $uri, string $actor): bool
    {
        return in_array("{$method} {$uri}", ['GET api/auth/me', 'POST api/auth/logout', 'POST api/auth/logout-everywhere'], true)
            || ($method === 'POST' && $uri === 'api/users/'.TenantWorld::userId($actor).'/password');
    }

    /** @return array{0: int, 1: list<string>, 2: bool} status, findings, refused with the code */
    private function send(string $actor, string $method, string $uri, array $body): array
    {
        [$status, $findings, $info] = $this->sendAndJudge($actor, $method, $uri, $body, ['X-Partition-ID' => TenantWorld::A]);
        $json = json_decode((string) ($info['body'] ?? ''), true);
        $coded = $status === 403 && is_array($json) && ($json['password_change_required'] ?? null) === true;

        return [$status, $findings, $coded];
    }

    #[Test]
    public function test_every_route_but_the_change_refuses_a_flagged_account(): void
    {
        $routes = TenantWorld::authenticatedRoutes();
        $this->assertGreaterThan(300, count($routes), 'the authenticated routes of every app core serves are listed');
        $findings = [];
        $refused = 0;
        foreach ($routes as $route) {
            foreach (self::ACTORS as $actor) {
                $req = $this->plans->build($route, [], []);
                $uris = [$req['uri']];
                if ($route['uri'] === 'api/users/{id}/password') {
                    // the change route with the actor's own id, and with someone else's
                    $uris = ['api/users/'.TenantWorld::userId($actor).'/password', 'api/users/'.TenantWorld::userId('a_inactive').'/password'];
                }
                foreach ($uris as $uri) {
                    [$status, $judged, $coded] = $this->send($actor, $route['method'], $uri, $req['body'] ?? []);
                    $findings = array_merge($findings, $judged);
                    $label = "{$actor} {$route['method']} /{$uri}";
                    if (self::allowed($route['method'], $uri, $actor)) {
                        if ($coded) {
                            $findings[] = "{$label}: refused, but the change (or what it needs) must get through";
                        }
                    } elseif (! $coded) {
                        $findings[] = "{$label}: {$status}, not the must-change-password refusal";
                    } else {
                        $refused++;
                    }
                }
            }
        }
        $this->assertSame([], $findings, implode("\n", $findings));
        $this->assertGreaterThan(600, $refused, 'refusals counted');

        // the control: cleared, the same tokens get through
        $this->setFlag(false);
        $this->baseline = $this->world->snapshot();
        foreach (self::ACTORS as $actor) {
            [$status, , $coded] = $this->send($actor, 'GET', self::PROBE, []);
            $this->assertSame(200, $status, "{$actor}: the probe after the flag is cleared");
            $this->assertFalse($coded);
        }
    }
}
