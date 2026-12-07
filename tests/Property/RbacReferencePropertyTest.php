<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Eris\Generators;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;

/**
 * The permission rule, as the documentation states it (docs/PERMISSIONS.md; the docblocks of
 * CheckPermission, AuthenticationMiddleware, CheckPartitionAppEnabled and PluginBase), written as an
 * independent reference and compared with the code over generated configurations: up to three
 * partitions (active or not), groups (each in a partition or none, active or not, soft-deleted or
 * not, with any of five permissions), users (home partition, system user or not, active or not,
 * direct permissions, memberships in any groups of any partition), soft-deleted permissions, and
 * per partition each probed app enabled or not and admin-only or not.
 *
 * The reference (R):
 *  - a permission is system-wide; a deleted one grants nothing;
 *  - a group belongs to one partition and grants its permissions there only, while it is active and
 *    not deleted ("Groups are partition-scoped"; "partitions.admin ... when assigned through a group
 *    belonging to the target partition"); a group without a partition is in none;
 *  - a direct user permission holds wherever the user works;
 *  - partition admin of P: through such a group of P holding partitions.admin, and P is the user's
 *    home partition (owner's rule, 2026-12-07: a non-system user acts in their home partition only);
 *  - a system user holds every permission and is admin everywhere;
 *  - a request: refused for an inactive account; a non-system user works in their home partition
 *    only, and not while it is deactivated; the route's app must be enabled in the partition the
 *    request works in (for system users too: "still subject to Layers 1 and 2"), and an admin-only
 *    app needs a system user or that partition's admin; then CheckPermission: system user, partition
 *    admin of the request's partition, or the permission.
 *
 * Checked against R: IdentityUser::hasPermission and isPartitionAdmin (evaluated as a request in
 * partition W sees them), PluginBase::checkUserPermission (in the user's home partition), and real
 * routes through the HTTP kernel with real JWTs (GET api/notes, api/notes/export, api/tasks,
 * api/people: auth.api, module.enabled, partition.app, permission:<name>).
 */
class RbacReferencePropertyTest extends PropertyTestCase
{
    use RefreshDatabase;

    private const PERMS = ['notes.read', 'notes.export', 'tasks.read', 'people.read', 'partitions.admin'];

    /** probed route => [uri, permission, app] */
    private const ROUTES = [
        'notes' => ['api/notes', 'notes.read', 'notes-mini-app'],
        'notes-export' => ['api/notes/export', 'notes.export', 'notes-mini-app'],
        'tasks' => ['api/tasks', 'tasks.read', 'tasks-mini-app'],
        'people' => ['api/people', 'people.read', 'people-mini-app'],
    ];

    private const APPS = ['notes-mini-app', 'tasks-mini-app', 'people-mini-app'];

    private static function pid(int $i): string
    {
        return sprintf('cccccccc-%04d-4ccc-8ccc-0000000000%02d', $i, $i);
    }

    private static function uid(int $i): string
    {
        return sprintf('dddddddd-%04d-4ddd-8ddd-0000000000%02d', $i, $i);
    }

    private static function gid(int $i): string
    {
        return sprintf('eeeeeeee-%04d-4eee-8eee-0000000000%02d', $i, $i);
    }

    private static function permId(string $name): string
    {
        return 'ffffffff-0000-4fff-8fff-'.substr(md5($name), 0, 12);
    }

    private static function often(int $trueIn, int $outOf)
    {
        return Generators::frequency([$trueIn, Generators::constant(true)], [$outOf - $trueIn, Generators::constant(false)]);
    }

    /**
     * A configuration from one generated seed: a flat list of small integers drawn from it (an
     * Mt19937 engine of its own, so Eris's sequence is untouched) and decoded by decode(). Eris
     * shrank a nested structure of associative arrays and subsets out of memory; a seed shrinks
     * cheaply, and the failure message prints the decoded configuration.
     */
    private static function configs()
    {
        $maxes = [7, 7, 7, 63];                                // partitions (7: deactivated); deleted permissions (a mask in 21-31)
        foreach (range(0, 4) as $_) {
            array_push($maxes, 6, 5, 7, 31);                   // group: partition (x % 3; 6: none), inactive at 5, deleted at 7, permission mask
        }
        foreach (range(0, 3) as $_) {
            array_push($maxes, 2, 7, 7, 63, 31);               // user: home, system at 7, inactive at 7, direct mask in 17-31, group mask
        }
        foreach ([0, 1, 2] as $_) {
            array_push($maxes, 11, 15);                        // apps: disabled mask in 5-7, admin-only mask in 6-7
        }
        foreach (range(1, self::deep() ? 24 : 8) as $_) {
            array_push($maxes, 3, 3, 3);                       // probe: user, header (3: none), route
        }

        return Generators::map(function (int $seed) use ($maxes) {
            $random = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));

            return self::decode(array_map(fn (int $max) => $random->getInt(0, $max), $maxes));
        }, Generators::choose(0, 2147483647));
    }

    /** @param list<int> $v */
    private static function decode(array $v): array
    {
        $i = 0;
        $next = function () use (&$v, &$i): int {
            return $v[$i++];
        };
        $mask = fn (int $m, array $items) => array_values(array_filter($items, fn ($k) => ($m >> $k) & 1, ARRAY_FILTER_USE_KEY));
        $cfg = ['partition_active' => [], 'groups' => [], 'users' => [], 'apps' => [], 'probes' => []];
        foreach ([0, 1, 2] as $_) {
            $cfg['partition_active'][] = $next() !== 7;
        }
        $d = $next();
        $cfg['deleted_perms'] = $d < 32 && $d > 20 ? $mask($d, self::PERMS) : [];
        foreach (range(0, 4) as $_) {
            $p = $next();
            $cfg['groups'][] = ['p' => $p === 6 ? null : $p % 3, 'active' => $next() !== 5, 'deleted' => $next() === 7, 'perms' => $mask($next(), self::PERMS)];
        }
        foreach (range(0, 3) as $_) {
            $home = $next();
            $system = $next() === 7;
            $active = $next() !== 7;
            $direct = $next();
            $cfg['users'][] = ['home' => $home, 'system' => $system, 'active' => $active,
                'direct' => $direct < 32 && $direct > 16 ? $mask($direct, self::PERMS) : [], 'groups' => $mask($next(), [0, 1, 2, 3, 4])];
        }
        foreach ([0, 1, 2] as $_) {
            $off = $next();
            $only = $next();
            $cfg['apps'][] = ['enabled' => $off < 8 && $off > 4 ? array_values(array_diff(self::APPS, $mask($off, self::APPS))) : self::APPS,
                'admin_only' => $only < 8 && $only > 5 ? $mask($only, self::APPS) : []];
        }
        $routes = array_keys(self::ROUTES);
        while ($i < count($v)) {
            $cfg['probes'][] = [$next(), $next(), $routes[$next()]];
        }

        return $cfg;
    }

    // ------------------------------------------------------------------ the reference

    private static function groupGrants(array $cfg, int $g, string $perm): bool
    {
        $group = $cfg['groups'][$g];

        return $group['p'] !== null && $group['active'] && ! $group['deleted']
            && in_array($perm, $group['perms'], true) && ! in_array($perm, $cfg['deleted_perms'], true);
    }

    private static function refHas(array $cfg, int $u, int $w, string $perm): bool
    {
        $user = $cfg['users'][$u];
        if ($user['system']) {
            return true;
        }
        if (in_array($perm, $user['direct'], true) && ! in_array($perm, $cfg['deleted_perms'], true)) {
            return true;
        }
        foreach ($user['groups'] as $g) {
            if ($cfg['groups'][$g]['p'] === $w && self::groupGrants($cfg, $g, $perm)) {
                return true;
            }
        }

        return false;
    }

    private static function refAdmin(array $cfg, int $u, int $w): bool
    {
        if ($cfg['users'][$u]['system']) {
            return true;
        }
        if ($cfg['users'][$u]['home'] !== $w) {
            return false;
        }
        foreach ($cfg['users'][$u]['groups'] as $g) {
            if ($cfg['groups'][$g]['p'] === $w && self::groupGrants($cfg, $g, 'partitions.admin')) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: bool, 1: string} allowed, and why not */
    private static function refAllowed(array $cfg, int $u, ?int $header, string $route): array
    {
        $user = $cfg['users'][$u];
        [, $perm, $app] = self::ROUTES[$route];
        if (! $user['active']) {
            return [false, 'inactive account'];
        }
        if (! $user['system']) {
            if ($header !== null && $header !== $user['home']) {
                return [false, 'not their partition'];
            }
            if (! $cfg['partition_active'][$user['home']]) {
                return [false, 'home partition deactivated'];
            }
        }
        $w = $header ?? $user['home'];
        if (! in_array($app, $cfg['apps'][$w]['enabled'], true)) {
            return [false, 'app disabled'];
        }
        if (in_array($app, $cfg['apps'][$w]['admin_only'], true) && ! self::refAdmin($cfg, $u, $w)) {
            return [false, 'admin-only app'];
        }
        if (self::refAdmin($cfg, $u, $w) || self::refHas($cfg, $u, $w, $perm)) {
            return [true, ''];
        }

        return [false, 'lacks '.$perm];
    }

    // ------------------------------------------------------------------ the world

    private function build(array $cfg): void
    {
        $now = '2026-11-29 12:00:00';
        foreach ([0, 1, 2] as $i) {
            DB::table('identity_partitions')->insert(['record_id' => self::pid($i), 'name' => "RBAC {$i}", 'is_active' => $cfg['partition_active'][$i], 'deleted' => false, 'created_at' => $now, 'updated_at' => $now]);
            app(\NewSolari\Core\Contracts\PartitionAppServiceContract::class)->initializeDefaults(self::pid($i), true);
            foreach (self::APPS as $app) {
                DB::table('partition_apps')->where('partition_id', self::pid($i))->where('plugin_id', $app)->update([
                    'is_enabled' => in_array($app, $cfg['apps'][$i]['enabled'], true),
                    'admin_only' => in_array($app, $cfg['apps'][$i]['admin_only'], true),
                ]);
            }
        }
        foreach (self::PERMS as $name) {
            DB::table('permissions')->insert(['record_id' => self::permId($name), 'name' => $name, 'permission_type' => 'plugin', 'entity_type' => explode('.', $name)[0],
                'deleted' => in_array($name, $cfg['deleted_perms'], true), 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach ($cfg['groups'] as $g => $group) {
            DB::table('groups')->insert(['record_id' => self::gid($g), 'name' => "g{$g}", 'partition_id' => $group['p'] === null ? null : self::pid($group['p']),
                'is_active' => $group['active'], 'deleted' => $group['deleted'], 'created_at' => $now, 'updated_at' => $now]);
            foreach ($group['perms'] as $name) {
                DB::table('group_permissions')->insert(['group_id' => self::gid($g), 'permission_id' => self::permId($name)]);
            }
        }
        foreach ($cfg['users'] as $u => $user) {
            DB::table('identity_users')->insert(['record_id' => self::uid($u), 'partition_id' => self::pid($user['home']), 'username' => "rbac{$u}",
                'email' => "rbac{$u}@example.com", 'password_hash' => 'x', 'is_active' => $user['active'], 'is_system_user' => $user['system'],
                'deleted' => false, 'created_at' => $now, 'updated_at' => $now]);
            foreach ($user['direct'] as $name) {
                DB::table('identity_user_permissions')->insert(['user_id' => self::uid($u), 'permission_id' => self::permId($name)]);
            }
            foreach ($user['groups'] as $g) {
                DB::table('identity_user_groups')->insert(['user_id' => self::uid($u), 'group_id' => self::gid($g)]);
            }
        }
    }

    /** Roll back to $level and release the savepoint (see RouteSweep::rollBackTo()). */
    private static function rollBackTo(int $level): void
    {
        while (DB::transactionLevel() > $level) {
            DB::rollBack();
        }
        if ($level > 0) {
            try {
                DB::unprepared('RELEASE SAVEPOINT trans'.($level + 1));
            } catch (\Throwable) {
            }
        }
    }

    /** No authenticated user (not Auth::forgetGuards(), which leaks: see RouteSweep::forgetUser()). */
    private static function forgetUser(): void
    {
        $guard = Auth::guard();
        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        }
    }

    /** A fresh user model, seen as a request working in partition $w sees it. */
    private function asSeenIn(int $u, int $w): IdentityUser
    {
        $request = Request::create('/api/pbt-rbac', 'GET');
        $request->attributes->set('partition_id', self::pid($w));
        app()->instance('request', $request);
        $user = IdentityUser::withoutGlobalScopes()->where('record_id', self::uid($u))->firstOrFail();
        Auth::setUser($user);

        return $user;
    }

    private function token(int $u): string
    {
        $now = time();

        return JWT::encode([
            'iss' => config('jwt.oidc.issuer', 'https://auth.test.local'), 'aud' => 'solari', 'iat' => $now - 60, 'nbf' => $now - 60,
            'exp' => $now + 3600, 'jti' => md5("rbac-jti-{$u}-".microtime()), 'sid' => md5("rbac-sid-{$u}"), 'sub' => self::uid($u),
        ], (string) file_get_contents(base_path('tests/fixtures/oidc-test-private.pem')), 'RS256', (string) config('jwt.oidc.key_id', 'test-key-1'));
    }

    /** @return list<string> every disagreement between the code and the reference */
    private function disagreements(array $cfg): array
    {
        $out = [];
        $plugin = app(\NewSolari\Notes\NotesPlugin::class);
        $originalRequest = app('request');
        foreach ($cfg['users'] as $u => $user) {
            foreach ([0, 1, 2] as $w) {
                foreach (self::PERMS as $perm) {
                    $code = $this->asSeenIn($u, $w)->hasPermission($perm);
                    $ref = self::refHas($cfg, $u, $w, $perm);
                    if ($code !== $ref) {
                        $out[] = "hasPermission(user {$u}, '{$perm}') in partition {$w}: code ".json_encode($code).', reference '.json_encode($ref);
                    }
                }
                $code = $this->asSeenIn($u, $w)->isPartitionAdmin(self::pid($w));
                $ref = self::refAdmin($cfg, $u, $w);
                if ($code !== $ref) {
                    $out[] = "isPartitionAdmin(user {$u}, partition {$w}): code ".json_encode($code).', reference '.json_encode($ref);
                }
            }
            // checkUserPermission: in the home partition (the only one a non-system user works in)
            foreach (self::PERMS as $perm) {
                $code = $plugin->checkUserPermission($this->asSeenIn($u, $user['home']), $perm);
                $ref = self::refAdmin($cfg, $u, $user['home']) || self::refHas($cfg, $u, $user['home'], $perm);
                if ($code !== $ref) {
                    $out[] = "checkUserPermission(user {$u}, '{$perm}') at home {$user['home']}: code ".json_encode($code).', reference '.json_encode($ref);
                }
            }
        }
        self::forgetUser();
        app()->instance('request', $originalRequest);

        foreach ($cfg['probes'] as [$u, $h, $route]) {
            $header = $h === 3 ? null : $h;
            [$allowed, $why] = self::refAllowed($cfg, $u, $header, $route);
            Cache::flush();
            // the shared store too: SharedCache keeps the partition-app flags of the last configuration
            Cache::store(\NewSolari\Core\Security\TokenRevocation::STORE)->flush();
            self::forgetUser();
            $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token($u)];
            if ($header !== null) {
                $server['HTTP_X_PARTITION_ID'] = self::pid($header);
            }
            $status = $this->call('GET', '/'.self::ROUTES[$route][0], [], [], [], $server)->getStatusCode();
            $ok = $allowed ? $status === 200 : $status === 403;
            if (! $ok) {
                $out[] = "GET /".self::ROUTES[$route][0]." as user {$u}, header ".json_encode($header).": {$status}, reference ".($allowed ? '200' : "403 ({$why})");
            }
        }

        return $out;
    }

    #[Test]
    public function the_code_decides_what_the_documented_rule_decides(): void
    {
        $this->property(100)->forAll(self::configs())->then(function (array $cfg) {
            $level = DB::transactionLevel();
            DB::beginTransaction();
            try {
                $this->build($cfg);
                $found = $this->disagreements($cfg);
            } finally {
                self::rollBackTo($level);
            }
            $this->assertSame([], $found, implode("\n", $found)."\nconfiguration: ".json_encode($cfg));
        });
    }
}
