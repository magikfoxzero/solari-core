<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/TenantWorld.php';
require_once __DIR__.'/Support/RouteSweep.php';
require_once __DIR__.'/Support/RequestPlans.php';

use Eris\Generators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Core\Tests\Property\Support\RequestPlans;
use NewSolari\Core\Tests\Property\Support\RouteSweep;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use PHPUnit\Framework\Attributes\Test;

/**
 * For every route that checks a permission (permission:<name>), with users made from that name
 * (Support/TenantWorld's member of A holds every permission a route checks, except
 * partitions.admin, through A's members group), through the real HTTP kernel with real JWTs, the
 * request naming A's own rows:
 *
 *  - holding it: not refused by the permission check (no 403), unless the route is listed in
 *    BEYOND_THE_PERMISSION (it also wants a partition admin or a system user, with the reason);
 *  - lacking that one permission, everything else equal (the members group without it): 403;
 *  - holding it in partition B only (A's group without it; the member also in B's members
 *    group, which has it): 403 in A;
 *    (a route in OWN_RECORDS_WITHOUT_THE_PERMISSION answers these two with the member's own rows
 *    only, a record-level rule: their own seeded row shown, another user's never);
 *  - its partition app disabled for A (partition.app:<plugin>): 403 or 404 for the member and for
 *    A's admin alike.
 *
 * Every change is made inside a transaction that is rolled back, so each case starts from the
 * seeded world. Normal mode: a sample of routes; deep mode (PBT_ITERATIONS): every one.
 */
class PermissionMatrixPropertyTest extends PropertyTestCase
{
    use RefreshDatabase;
    use RouteSweep;

    /**
     * Routes where holding the permission is not enough, and why (each read, 2026-11-30): the
     * action also requires the partition's admin ('admin': the member is refused, A's admin is
     * not) or a system user ('system': both are refused), or refuses the seeded row itself.
     * pattern over "METHOD uri" => [kind, reason]; the first match decides. Asserted exactly
     * against what the sweep observes, so a route that changes either way fails here.
     */
    private const BEYOND_THE_PERMISSION = [
        // no more than the permission, as the sweep reaches them: a 404 for the request's id (the
        // design catalogues and permission ids are not seeded per partition) or a 422 for its body
        // comes before the action's admin check
        '#^(PATCH api/bottles/admin/(designs|papers|seals)/\{designId\}|POST api/bottles/admin/(designs|papers|seals)/\{designId\}/toggle-(active|display-in-shop))$#' => [null, '404 for the unseeded design before BottlesBaseController::isAdmin'],
        '#^(POST api/groups|(POST|DELETE) api/groups/\{id\}/permissions/\{permissionId\})$#' => [null, '422 (no group name) / 404 (no such permission) before GroupController\'s admin check'],
        // members may: their own settings and the partition's app list (quick-reply analytics was
        // open to bottles.manage alone until 2026-11-30: bottles' AdminRoutesRequireAdminTest)
        '#^GET api/registry/settings(/user)?$#' => [null, 'a member lists their own (user) settings'],
        '#^GET api/partitions/\{partitionId\}/apps$#' => [null, 'a member reads which apps the partition has (the SPA\'s navigation)'],
        '#^POST api/bottles/admin/(calculate-tides|expire-challenges|process-streaks|reset-daily-limits)$#' => ['system', 'instance-wide jobs: system users only (BottleAdminOpsController::instanceWideRefusal, 2026-11-30)'],
        '#^\w+ api/bottles/admin/#' => ['admin', 'BottlesBaseController::isAdmin: bottles.manage alone is not enough, the partition\'s admin is'],
        '#^POST api/bottles/challenges/\{challengeId\}/claim$#' => ['admin', 'record level: the seeded challenge is not one the member takes part in (PenPalChallenge::canAccess); its admin may'],
        '#^POST api/bottles/motd/\{id\}/warm$#' => ['system', 'record level: the seeded bottle is not the Message of the Day (checkDataAccess "warm")'],
        '#^POST api/receipts/\{id\}/reprocess$#' => ['system', 'record level: reprocess reads the stored file only for a caller who may read it now (ReadableFile; receipts.md RCPT-08, 2026-12-02); the sweep\'s seeded receipt names no file the member or A\'s admin may read'],
        '#^POST api/bottles/\{id\}/(keep|return|warm)$#' => ['system', 'record level: keep/return/respond/warm are the finder\'s alone (MessageInABottlePlugin::FINDER_ACTIONS, tla/authz Bottles.tla, 2026-11-30); the seeded bottle was found by none of the sweep\'s users'],
        '#^\w+ api/admin/partitions#' => ['system', 'PartitionController::admin*: instance administration, system users only'],
        '#^POST api/admin/system/test-push$#' => ['admin', 'SystemController::testPush: a system user or the partition\'s admin'],
        '#^POST api/admin/system/#' => ['system', 'SystemController: instance maintenance, system users only'],
        '#^(GET|POST) api/system/(info|maintenance/)#' => ['system', 'SystemController: instance information and maintenance, system users only'],
        '#^\w+ api/groups#' => ['admin', 'GroupController: groups are managed by the partition\'s admin (PERMISSIONS.md, Partition Admin)'],
        '#^(GET|POST|DELETE) api/users($|/\{userId\}|/soft-banned)#' => ['admin', 'IdentityController / UserSoftBanController / PermissionController: users are managed by the partition\'s admin'],
        '#^POST api/users/\{id\}/email-proposal/approve$#' => ['system', 'IdentityController::approveEmailProposal: an address proposed for an account without a verified one is approved by a system user; the partition\'s admin is refused (owner\'s answer 16, 2026-12-01)'],
        '#^POST api/users/\{id\}/password-reset-link$#' => ['admin', 'IdentityController::sendPasswordResetLink: a system user, or the admin of the target\'s partition (owner\'s answer 2, 2026-12-01)'],
        '#^(POST api/partitions|DELETE api/partitions/\{id\})$#' => ['system', 'creating and deleting partitions is instance administration (PartitionController::store/destroy)'],
        '#^\w+ api/partitions#' => ['admin', 'PartitionController / PartitionAppsController: the partition\'s admin manages it, its users and its apps'],
        '#^(POST api/permissions|(PUT|DELETE) api/permissions/\{id\}|GET api/permissions/types)$#' => ['system', 'permissions are created, changed and deleted by system users only (PERMISSIONS.md, Permission Management Access)'],
        '#^GET api/permissions$#' => ['admin', 'partition admins view permissions; members do not (PERMISSIONS.md, Permission Management Access)'],
        '#^GET api/registry/settings/system$#' => ['system', 'system settings are system users\' (RegistrySetting scopes)'],
        '#^\w+ api/registry/settings#' => ['admin', 'partition settings are the partition admin\'s (RegistrySetting::checkRegistryPermission)'],
        '#^DELETE api/login-banners/\{id\}$#' => ['admin', 'LoginBannersController::destroy: only system or partition admins delete banners'],
    ];

    /**
     * Routes that answer a caller lacking their permission with the caller's own rows only - a
     * record-level rule (each read): pattern over "METHOD uri" => [the permission, the table, its
     * owner column, why]. Lacking the permission (or holding it in partition B only), the member
     * gets a 200 that shows their own seeded row, and another user's row of the partition, added
     * for the check, stays hidden: absent from the list, 403 / 404 by id (ownRecordsFinding()).
     * The route keeps its place in the sweep with the permission named here, whatever its
     * middleware or the inventory says (the controller checks it, not a `permission:` middleware).
     */
    private const OWN_RECORDS_WITHOUT_THE_PERMISSION = [
        '#^GET api/support/feedback(/\{id\})?$#' => ['feedback.read', 'support_feedback', 'created_by', 'an author always reads their own feedback, without feedback.read (the owner\'s answer during wave 5): SupportController::feedbackIndex lists the caller\'s own entries, feedbackShow refuses another\'s (403); coverage/support.md SUP-16'],
    ];

    /** @var list<array> */
    private array $routes = [];

    private RequestPlans $plans;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $routes = [];
        foreach (TenantWorld::authenticatedRoutes() as $r) {
            // (OWN_RECORDS_WITHOUT_THE_PERMISSION: the permission the controller checks)
            $r['permission'] ??= self::ownRecordsRule($r['method'].' '.$r['uri'])[0] ?? null;
            if ($r['permission'] !== null) {
                $routes[] = $r;
            }
        }
        $this->routes = $routes;
        $this->plans = new RequestPlans($this->world);
    }

    private function permissionId(string $name): string
    {
        return (string) DB::table('permissions')->where('name', $name)->value('record_id');
    }

    /** Run $change, send the route's own-rows request as $actor, roll back. @return array{0: int, 1: string} */
    private function withChange(callable $change, array $route, string $actor): array
    {
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $change();
            $path = array_fill_keys($route['route']->parameterNames(), 'a');
            $req = $this->plans->build($route, $path, []);
            [$status, , $info] = $this->sendAndJudge($actor, $route['method'], $req['uri'], $req['body'], $req['headers'], false, "{$actor} {$route['method']} /{$route['uri']}");

            return [$status, substr((string) ($info['body'] ?? ''), 0, 160)];
        } finally {
            self::rollBackTo($level);
        }
    }

    /** @return array{findings: list<string>, beyond: ?string} */
    private function judgeRoute(array $route): array
    {
        $perm = (string) $route['permission'];
        $pid = $this->permissionId($perm);
        $aMembers = $this->world->groups[TenantWorld::A]['members'];
        $bMembers = $this->world->groups[TenantWorld::B]['members'];
        $label = "{$route['method']} /{$route['uri']} (permission:{$perm})";
        $out = [];
        $beyond = null;

        [$holding, $holdingBody] = $this->withChange(fn () => null, $route, 'a_member');
        $lack = fn () => DB::table('group_permissions')->where('group_id', $aMembers)->where('permission_id', $pid)->delete();
        [$lacking, $lackingBody] = $this->withChange($lack, $route, 'a_member');
        $onlyInB = function () use ($aMembers, $pid) {
            DB::table('group_permissions')->where('group_id', $aMembers)->where('permission_id', $pid)->delete();
            DB::table('identity_user_groups')->insert(['user_id' => TenantWorld::userId('a_member'), 'group_id' => $this->world->groups[TenantWorld::B]['members']]);
        };
        [$elsewhere, $elsewhereBody] = $this->withChange($onlyInB, $route, 'a_member');

        if (self::ownRecordsRule($route['method'].' '.$route['uri']) !== null) {
            // a record-level rule: the member's own rows only, either way (OWN_RECORDS_WITHOUT_THE_PERMISSION)
            foreach (["a member lacking {$perm}" => $lack, "a member holding {$perm} only in partition B" => $onlyInB] as $who => $change) {
                if (($finding = $this->ownRecordsFinding($route, $change, "{$label}: {$who}")) !== null) {
                    $out[] = $finding;
                }
            }
        } else {
            if ($lacking !== 403) {
                $out[] = "{$label}: a member lacking {$perm} got {$lacking}, not 403: {$lackingBody}";
            }
            if ($elsewhere !== 403) {
                $out[] = "{$label}: a member holding {$perm} only in partition B got {$elsewhere} in A, not 403: {$elsewhereBody}";
            }
        }
        if ($holding === 403) {
            [$admin] = $this->withChange(fn () => null, $route, 'a_admin');
            $beyond = $admin === 403 ? 'system' : 'admin';
        }
        if ($route['app'] !== null) {
            foreach (['a_member', 'a_admin'] as $actor) {
                [$disabled, $disabledBody] = $this->withChange(fn () => DB::table('partition_apps')->where('partition_id', TenantWorld::A)->where('plugin_id', $route['app'])->update(['is_enabled' => false]), $route, $actor);
                if (! in_array($disabled, [403, 404], true)) {
                    $out[] = "{$label}: {$actor} got {$disabled} with {$route['app']} disabled for A, not 403/404: {$disabledBody}";
                }
            }
        }

        return ['findings' => $out, 'beyond' => $beyond];
    }

    /** The OWN_RECORDS_WITHOUT_THE_PERMISSION rule over "METHOD uri": [permission, table, owner column, why], or null. */
    private static function ownRecordsRule(string $key): ?array
    {
        foreach (self::OWN_RECORDS_WITHOUT_THE_PERMISSION as $pattern => $rule) {
            if (preg_match($pattern, $key)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * A route of OWN_RECORDS_WITHOUT_THE_PERMISSION with the member lacking its permission ($lack):
     * what is wrong, or null. The member's own seeded row of A must be shown (a 200 naming it) and
     * another user's row, added to A for the check, never: absent from every answer, and 403 or
     * 404 asked for by id. Rolled back like withChange().
     */
    private function ownRecordsFinding(array $route, callable $lack, string $label): ?string
    {
        [, $table, $ownerColumn] = self::ownRecordsRule($route['method'].' '.$route['uri']);
        $own = TenantWorld::rowId(TenantWorld::A, $table);
        $other = 'matrix-not-the-members-'.substr(md5($route['uri']), 0, 12);
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $lack();
            $row = (array) DB::table($table)->where('record_id', $own)->first();
            if (($row[$ownerColumn] ?? null) !== TenantWorld::userId('a_member')) {
                return "{$label}: the seeded {$table} row of A is not the member's: the rule cannot be checked";
            }
            DB::table($table)->insert(array_merge($row, ['record_id' => $other, $ownerColumn => TenantWorld::userId('a_admin')]));
            $req = $this->plans->build($route, array_fill_keys($route['route']->parameterNames(), 'a'), []);
            $asks = [['own', $req['uri']]];
            if ($route['route']->parameterNames() !== []) {
                $asks[] = ['another user\'s', (string) preg_replace('/\{\w+\}/', $other, $route['uri'])];
            }
            foreach ($asks as [$which, $uri]) {
                [$status, , $info] = $this->sendAndJudge('a_member', $route['method'], $uri, $req['body'], $req['headers'], false, "{$label} ({$which} row)");
                $body = (string) ($info['body'] ?? '');
                if (str_contains($body, $other)) {
                    return "{$label}: the member got another user's {$table} row ({$which} request, {$status}): ".substr($body, 0, 160);
                }
                if ($which === 'own' && ($status !== 200 || ! str_contains($body, $own))) {
                    return "{$label}: the member got {$status} without their own row (expected 200 with it): ".substr($body, 0, 160);
                }
                if ($which !== 'own' && ! in_array($status, [403, 404], true)) {
                    return "{$label}: another user's row by id answered {$status}, not 403 / 404";
                }
            }

            return null;
        } finally {
            self::rollBackTo($level);
        }
    }

    private function checkBeyond(array $route, ?string $observed): ?string
    {
        $key = $route['method'].' '.$route['uri'];
        $declared = null;
        foreach (self::BEYOND_THE_PERMISSION as $pattern => [$kind]) {
            if (preg_match($pattern, $key)) {
                $declared = $kind;
                break;
            }
        }
        if ($declared !== $observed) {
            return "{$key}: holding permission:{$route['permission']} the member got "
                .($observed === null ? 'past the check' : "403 (needs {$observed})").', BEYOND_THE_PERMISSION says '.json_encode($declared);
        }

        return null;
    }

    #[Test]
    public function a_permission_is_enforced_exactly_where_a_route_names_it(): void
    {
        $this->property(40)->forAll(Generators::choose(0, count($this->routes) - 1))
            ->then(function (int $i) {
                $route = $this->routes[$i];
                $result = $this->judgeRoute($route);
                $problems = $result['findings'];
                if (($b = $this->checkBeyond($route, $result['beyond'])) !== null) {
                    $problems[] = $b;
                }
                $this->assertSame([], $problems, implode("\n", $problems));
            });
    }

    /**
     * Normal mode, every route that names a permission: the member without that one permission is
     * refused 403 (one request per route; the other three facets are sampled above, and all four
     * run for every route in deep mode).
     */
    #[Test]
    public function lacking_a_routes_permission_is_a_403_on_every_route(): void
    {
        $all = [];
        foreach ($this->routes as $route) {
            $pid = $this->permissionId((string) $route['permission']);
            $aMembers = $this->world->groups[TenantWorld::A]['members'];
            $lack = fn () => DB::table('group_permissions')->where('group_id', $aMembers)->where('permission_id', $pid)->delete();
            $label = "{$route['method']} /{$route['uri']} (permission:{$route['permission']})";
            if (self::ownRecordsRule($route['method'].' '.$route['uri']) !== null) {
                // a record-level rule: the member's own rows only (OWN_RECORDS_WITHOUT_THE_PERMISSION)
                if (($finding = $this->ownRecordsFinding($route, $lack, "{$label}: lacking it")) !== null) {
                    $all[] = $finding;
                }

                continue;
            }
            [$lacking, $body] = $this->withChange($lack, $route, 'a_member');
            if ($lacking !== 403) {
                $all[] = "{$label}: lacking it, the member got {$lacking}: {$body}";
            }
        }
        $this->assertGreaterThan(700, count($this->routes));
        $this->assertSame([], $all, implode("\n", $all));
    }

    /**
     * Every route's partition.app names the plugin the registry registers (its partition_apps
     * row exists for A), so switching that app off reaches the route. The bottles routes checked
     * partition.app:message-in-a-bottle-meta-app, which no plugin has: no row matched, and
     * isEnabled() defaults to enabled, so no partition could switch bottles off (fixed 2026-11-30;
     * verification/bin/check_app_ids.py checks the source).
     */
    #[Test]
    public function every_routes_partition_app_is_a_registered_plugin_a_partition_can_disable(): void
    {
        $registered = array_keys(app(\NewSolari\Core\Services\PluginRegistry::class)->getAll());
        $unregistered = [];
        foreach ($this->routes as $r) {
            if ($r['app'] !== null && ! in_array($r['app'], $registered, true)) {
                $unregistered[$r['app']] = "{$r['method']} {$r['uri']}";
            }
        }
        $this->assertSame([], $unregistered, 'partition.app ids no plugin is registered under (an example route each)');

        $route = null;
        foreach ($this->routes as $r) {
            if ($r['method'] === 'GET' && $r['uri'] === 'api/bottles/achievements') {
                $route = $r;
            }
        }
        $this->assertNotNull($route);
        $this->assertSame('bottles-meta-app', $route['app']);
        [$status] = $this->withChange(function () {
            DB::table('partition_apps')->where('partition_id', TenantWorld::A)->where('plugin_id', 'bottles-meta-app')->update(['is_enabled' => false]);
        }, $route, 'a_member');
        $this->assertSame(403, $status, 'bottles switched off for A still answers its member');
    }

    /** Deep mode only: all four facets for every route that names a permission. */
    #[Test]
    public function every_permission_route(): void
    {
        if (! self::deep()) {
            $this->markTestSkipped('the exhaustive permission sweep runs in deep mode (PBT_ITERATIONS set)');
        }
        $all = [];
        foreach ($this->routes as $route) {
            $result = $this->judgeRoute($route);
            array_push($all, ...$result['findings']);
            if (($b = $this->checkBeyond($route, $result['beyond'])) !== null) {
                $all[] = $b;
            }
        }
        $this->assertSame([], $all, count($all)." findings:\n".implode("\n", $all));
    }
}
