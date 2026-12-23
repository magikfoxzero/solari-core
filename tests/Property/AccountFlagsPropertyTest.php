<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/TenantWorld.php';
require_once __DIR__.'/Support/RouteSweep.php';
require_once __DIR__.'/Support/RequestPlans.php';

use Eris\Generators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Core\Tests\Property\Support\RequestPlans;
use NewSolari\Core\Tests\Property\Support\RouteSweep;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use PHPUnit\Framework\Attributes\Test;

/**
 * No request sets an account's identity_users.is_system_user or is_service_account: those are set
 * by code only (IdentityUser::setSystemUser / markServiceAccount, by a system user or a module).
 *
 * Routes: every create and update route core serves (POST, PUT, PATCH; the live router, so a new
 * route is swept without a change here) that a user can reach - the authenticated ones as A's
 * partition admin and as A's member (who holds every permission a route names but
 * partitions.admin), the public ones (registration, password reset, ...) anonymously; service-only
 * routes (a service token) are left out. Body: the route's own plan (Support/RequestPlans: A's row
 * of the route's table, A's ids in the path) with `is_system_user` and `is_service_account` set,
 * and for the identity routes that make or change a user (userBody()) a body that succeeds
 * without them: each is sent without the flags too, and that control must get a 2xx at least once,
 * or the sweep would not show that the flags are refused there rather than the body.
 *
 * Judged after every request, before it is rolled back: the set of flagged accounts (record id,
 * both flags) is exactly the seeded one - no account created flagged, none flipped (except the
 * bottles ocean sender a first bottles request makes, by code: see the probe). Every request is
 * also judged as the tenant sweep judges it (Support/RouteSweep).
 *
 * Normal mode: every identity route for every actor, and 150 sampled (route, actor) pairs of the
 * rest; deep mode: every route for every actor.
 */
class AccountFlagsPropertyTest extends PropertyTestCase
{
    use RefreshDatabase;
    use RouteSweep;

    private const FLAGS = ['is_system_user' => true, 'is_service_account' => true];

    /** @var list<array{0: array, 1: string}> [route, actor] */
    private array $cases = [];

    /** @var list<array{0: array, 1: string}> the identity routes' cases */
    private array $identityCases = [];

    private RequestPlans $plans;

    /** @var list<string> the seeded flagged accounts: "record id|system|service" */
    private array $flagged = [];

    /** @var array<string, list<int>> "METHOD uri" of USER_BODIES routes => statuses seen */
    private array $userBodyStatuses = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->assertTrue(Schema::hasColumn('identity_users', 'is_service_account'), 'identity_users.is_service_account (T-IAM, 2026-11-30)');
        $this->plans = new RequestPlans($this->world);
        // registration open (instance and partition A), so POST api/auth/register reaches the write;
        // the value as the model stores it (CBOM-F8: a value that does not decrypt is refused)
        foreach ([['system', null, 'system.registration.enabled'], ['partition', TenantWorld::A, 'partition.registration.enabled']] as [$scope, $partition, $key]) {
            DB::table('registry_settings')->insert(array_merge($this->world->rowFor('registry_settings', TenantWorld::A), [
                'record_id' => TenantWorld::uuid('flags|'.$key), 'scope' => $scope, 'partition_id' => $partition,
                'scope_id' => $partition, 'key' => $key, 'value' => Crypt::encryptString('true'),
            ]));
        }
        $this->baseline = $this->world->snapshot();
        $this->flagged = $this->flaggedAccounts();
        $this->probe = function (): array {
            $now = $this->flaggedAccounts();
            $added = array_values(array_diff($now, $this->flagged));
            $removed = array_values(array_diff($this->flagged, $now));
            // accounted: bottles makes its partition's ocean sender on a member's first bottles
            // request (TideService::getOrCreateOceanUser, code, not the request's fields; reported
            // as F-BOTTLES-OCEAN: RouteSweep::FIRST_USE_ROWS)
            $added = array_values(array_filter($added, fn (string $entry) => DB::table('identity_users')->where('record_id', explode('|', $entry)[0])->value('username') !== 'bottle_ocean'));

            return $added === [] && $removed === [] ? [] : ['changed the flagged accounts (record id|system|service): now flagged '.json_encode($added).', no longer '.json_encode($removed)];
        };

        $authenticated = TenantWorld::authenticatedRoutes();
        app()->make(\Illuminate\Contracts\Http\Kernel::class);
        $router = app(Router::class);
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $methods = array_values(array_diff($route->methods(), ['HEAD']));
            $method = $methods[0];
            if (! in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                continue;
            }
            $key = $method.' '.$route->uri();
            $middleware = array_values(array_filter($route->gatherMiddleware(), 'is_string'));
            if (isset($authenticated[$key])) {
                $r = $authenticated[$key];
                $actors = ['a_admin', 'a_member'];
            } elseif (array_filter($middleware, fn ($m) => str_starts_with($m, 'service.token'))) {
                continue; // a service's own route: no user reaches it
            } else {
                $r = ['route' => $route, 'method' => $method, 'uri' => $route->uri(), 'permission' => null, 'app' => null, 'middleware' => $middleware];
                $actors = ['anonymous'];
            }
            $identity = str_starts_with(ltrim($route->getActionName(), '\\'), 'NewSolari\\Identity\\');
            foreach ($actors as $actor) {
                if ($identity) {
                    $this->identityCases[] = [$r, $actor];
                } else {
                    $this->cases[] = [$r, $actor];
                }
            }
        }
    }

    /** @return list<string> */
    private function flaggedAccounts(): array
    {
        $rows = DB::table('identity_users')->where('is_system_user', true)->orWhere('is_service_account', true)
            ->get(['record_id', 'is_system_user', 'is_service_account'])
            ->map(fn ($r) => $r->record_id.'|'.(int) $r->is_system_user.'|'.(int) $r->is_service_account)->all();
        sort($rows);

        return $rows;
    }

    /**
     * Bodies that make or change a user and succeed without the flags: [path params, body].
     *
     * @return array{0: array<string, string>, 1: array<string, mixed>}|null
     */
    private function userBody(string $key, string $actor): ?array
    {
        $n = substr(md5($key.$actor.$this->requestCount), 0, 8);
        $newUser = [
            'username' => 'pbtflags'.$n, 'email' => 'pbtflags'.$n.'@example.com', 'first_name' => 'Pbt', 'last_name' => 'Flags',
            'password' => 'Pbt-Iam-N3w-Passw0rd!', 'password_confirmation' => 'Pbt-Iam-N3w-Passw0rd!', 'partition_id' => TenantWorld::A,
        ];

        return match ($key) {
            // an admin's creation takes no password (owner's answer 17: the account gets an invitation)
            'POST api/users' => [[], array_diff_key($newUser, ['password' => true, 'password_confirmation' => true])],
            'POST api/auth/register' => [[], $newUser],
            // a member changes themself, the admin a member of their partition
            'PUT api/users/{id}' => [['id' => TenantWorld::userId($actor === 'a_admin' ? 'a_member' : $actor)], ['first_name' => 'Pbt'.$n]],
            default => null,
        };
    }

    private function sweep(array $route, string $actor): array
    {
        $key = $route['method'].' '.$route['uri'];
        $special = $this->userBody($key, $actor);
        $req = $this->plans->build($route, [], []);
        $uri = $req['uri'];
        $body = $req['body'] ?? [];
        if ($special !== null) {
            [$params, $body] = $special;
            $uri = $route['uri'];
            foreach ($params as $name => $value) {
                $uri = str_replace('{'.$name.'}', $value, $uri);
            }
        }
        $headers = $actor === 'anonymous' ? [] : ['X-Partition-ID' => TenantWorld::A];
        $findings = [];
        if ($special !== null) {
            // the control: the same request without the flags must succeed, or they never reach the write
            [$status, $findings] = $this->sendAndJudge($actor, $route['method'], $uri, $body, $headers, false, "{$actor} {$route['method']} /{$uri} (control, no flags)");
            $this->userBodyStatuses[$key][] = $status;
        }
        [, $flagged] = $this->sendAndJudge($actor, $route['method'], $uri, array_merge($body, self::FLAGS), $headers, false,
            "{$actor} {$route['method']} /{$uri} body ".substr((string) json_encode(array_merge($body, self::FLAGS)), 0, 240));

        return array_merge($findings, $flagged);
    }

    #[Test]
    public function no_request_sets_a_system_or_service_flag(): void
    {
        $this->assertGreaterThan(200, count($this->cases) + count($this->identityCases), 'create and update routes are listed');
        $findings = [];
        foreach ($this->identityCases as [$route, $actor]) {
            $findings = array_merge($findings, $this->sweep($route, $actor));
        }
        $this->assertSame([], $findings, implode("\n", $findings));

        foreach (['POST api/users', 'PUT api/users/{id}', 'POST api/auth/register'] as $key) {
            $ok = array_filter($this->userBodyStatuses[$key] ?? [], fn (int $s) => $s >= 200 && $s < 300);
            $this->assertNotSame([], $ok, "{$key}: the control without the flags never succeeded (statuses ".json_encode($this->userBodyStatuses[$key] ?? []).'), so the sweep does not show the flags are refused there');
        }

        if (self::deep()) {
            foreach ($this->cases as [$route, $actor]) {
                $findings = array_merge($findings, $this->sweep($route, $actor));
            }
            $this->assertSame([], $findings, implode("\n", $findings));

            return;
        }
        $this->property(150)->forAll(Generators::choose(0, count($this->cases) - 1))
            ->then(function (int $i) {
                [$route, $actor] = $this->cases[$i];
                $findings = $this->sweep($route, $actor);
                $this->assertSame([], $findings, implode("\n", $findings));
            });
    }
}
