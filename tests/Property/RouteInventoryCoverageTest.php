<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/TenantWorld.php';

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Router;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the IAM sweeps (TenantIsolationPropertyTest, PermissionMatrixPropertyTest) cover, accounted
 * route by route against the inventory of every app (verification/smt/inventory/routes/*.json,
 * `route:list` of each running container: verification/smt/inventory/refresh.sh): every route of
 * every app is one core serves too (core loads every module package, with the same middleware:
 * swept in-process when it authenticates), or one listed in NOT_IN_CORE with what covers it.
 */
class RouteInventoryCoverageTest extends TestCase
{
    /** Inventory routes core does not serve => what covers them instead. */
    private const NOT_IN_CORE = [
        'GET api/health' => 'each module service\'s static health answer: no authentication, no data (tenant_isolation_smoke.py calls it on the live stack)',
        'POST api/oauth/token' => 'identity service only: the OAuth grants authenticate by their own credentials (identity\'s suite); tenant_isolation_smoke.py: a token for another partition is refused',
        'POST api/oauth/revoke' => 'identity service only: revokes the presented token (identity\'s suite)',
        'GET api/oauth/userinfo' => 'identity service only: the bearer token\'s own user (tenant_isolation_smoke.py: shows nothing of the other partition)',
        'POST api/oauth/partition-switch' => 'identity service only: tenant_isolation_smoke.py: switching to a partition the user is not in is refused',
        'GET .well-known/openid-configuration' => 'identity service only: static discovery document',
        'GET .well-known/jwks.json' => 'identity service only: the public signing keys',
    ];

    /**
     * Inventory routes core serves only in debug mode => why. The inventory is read from the running
     * stack (local: APP_DEBUG=true); this suite runs with release settings (APP_DEBUG=false).
     */
    private const DEBUG_ONLY = [
        'GET _scramble/dev-tools/devtools.js' => 'Scramble\'s dev-tools asset, registered only when scramble.dev_tools.enabled (SCRAMBLE_DEV_TOOLS, else APP_DEBUG); public_routes.txt lists it (RestrictedDocsAccess)',
    ];

    /** @return array<string, list<string>> "METHOD uri" => apps whose inventory lists it */
    private static function inventory(): array
    {
        $dir = base_path('../verification/smt/inventory/routes');
        $out = [];
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $app = basename($file, '.json');
            $data = json_decode((string) file_get_contents($file), true);
            foreach ($data['routes'] ?? [] as $route) {
                foreach ($route['methods'] as $method) {
                    if ($method !== 'HEAD') {
                        $out[$method.' '.$route['uri']][] = $app;
                    }
                }
            }
        }
        ksort($out);

        return $out;
    }

    #[Test]
    public function every_route_of_every_app_is_swept_in_core_or_accounted_for(): void
    {
        // The inventory is generated from the running stack and git-ignored: a fresh checkout (the
        // clean room) has none. Skipped with the reason then, never passed silently; verify-all
        // refreshes it before the suites and fails a run in which this test is skipped.
        if ((glob(base_path('../verification/smt/inventory/routes').'/*.json') ?: []) === []) {
            $this->markTestSkipped('route inventory missing: run verification/smt/inventory/refresh.sh');
        }
        $inventory = self::inventory();
        $this->assertGreaterThan(30, count(array_unique(array_merge(...array_values($inventory)))), 'the inventory has every app (refresh.sh)');

        $this->app->make(HttpKernel::class);
        $core = [];
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $core[$method.' '.$route->uri()] = true;
                }
            }
        }

        $unaccounted = [];
        foreach ($inventory as $key => $apps) {
            if (! isset($core[$key]) && ! isset(self::NOT_IN_CORE[$key]) && ! isset(self::DEBUG_ONLY[$key])) {
                $unaccounted[] = $key.' ('.implode(', ', $apps).')';
            }
        }
        $this->assertSame([], $unaccounted, 'routes an app serves that core does not and nothing here accounts for');

        $listedButServed = array_values(array_filter(array_keys(self::NOT_IN_CORE), fn ($k) => isset($core[$k])));
        $this->assertSame([], $listedButServed, 'NOT_IN_CORE lists routes core serves now: they are swept, remove them');

        $authenticated = TenantWorld::authenticatedRoutes();
        $this->assertGreaterThan(700, count($authenticated));
    }

    /**
     * Every route core serves is swept here (authenticated), or is one Z3-IAM classifies as
     * public on purpose (verification/smt/inventory/public_routes.txt, m11_route_policy.py) or
     * service-only (a service-token middleware). No route both: an authenticated route listed as
     * public, or one in neither class, is a disagreement between the two classifications.
     */
    #[Test]
    public function the_sweep_and_z3_iam_classify_every_route_alike(): void
    {
        $file = base_path('../verification/smt/inventory/public_routes.txt');
        if (! is_file($file)) {
            $this->markTestSkipped('no public_routes.txt (Z3-IAM)');
        }
        $public = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            // fields: apps | methods | uri | reason; methods and uri hold "a|b" themselves, so the
            // split is on the separator with its spaces
            $fields = array_map('trim', explode(' | ', $line));
            if (count($fields) < 4) {
                continue;
            }
            [$apps, $methods, $uri] = $fields;
            if ($apps !== '*' && ! in_array('core', array_map('trim', explode(',', $apps)), true)) {
                continue;
            }
            $regex = '#^'.strtr(preg_quote($uri, '#'), ['\(' => '(', '\)' => ')', '\|' => '|']).'$#';
            $public[] = [array_map('trim', explode('|', $methods)), $regex];
        }
        $this->assertNotSame([], $public);

        $this->app->make(HttpKernel::class);
        $router = $this->app->make(Router::class);
        $authenticated = TenantWorld::authenticatedRoutes();
        $unclassified = [];
        $both = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $methods = array_values(array_diff($route->methods(), ['HEAD']));
            $key = $methods[0].' '.$route->uri();
            $isPublic = false;
            foreach ($public as [$ms, $regex]) {
                if (array_intersect($methods, $ms) !== [] && preg_match($regex, $route->uri())) {
                    $isPublic = true;
                }
            }
            $service = false;
            foreach ($router->gatherRouteMiddleware($route) as $m) {
                if (is_string($m) && (str_contains($m, 'VerifyServiceToken') || str_contains($m, 'service.token'))) {
                    $service = true;
                }
            }
            if (isset($authenticated[$key]) && $isPublic) {
                $both[] = $key;
            } elseif (! isset($authenticated[$key]) && ! $isPublic && ! $service) {
                $unclassified[] = $key;
            }
        }
        $this->assertSame([], $both, 'authenticated routes that public_routes.txt lists as public');
        $this->assertSame([], $unclassified, 'routes neither swept (authenticated) nor public nor service-only');
    }
}
