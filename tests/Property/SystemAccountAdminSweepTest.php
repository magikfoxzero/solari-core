<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/TenantWorld.php';
require_once __DIR__.'/Support/RouteSweep.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Core\Tests\Property\Support\RouteSweep;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use PHPUnit\Framework\Attributes\Test;

/**
 * System and service accounts are system users' to manage: through no identity, partition or group
 * admin route may anyone else change one (T-IAM's TLA+ model, 2026-11-30: a partition admin set the
 * password of bottles' ocean account of their partition, signed in as it and was a system user;
 * they could also delete system accounts and attach them to their partition. Service accounts,
 * identity_users.is_service_account, are protected the same way since T-IAM's marker).
 *
 * Routes: every state-changing route of the identity app (controllers in NewSolari\Identity)
 * among core's authenticated routes (TenantWorld::authenticatedRoutes: the live router with the
 * route inventory's auth, the same list as the other sweeps) that names a user in its path - so
 * a new admin route that takes a user is swept without a change here. Facets per route (FACETS):
 * every way the route changes an account - e-mail, active flag, home move, groups, name, system
 * flag, password, deletion, partition attach and detach (and the home move with it), group join
 * and leave, a direct permission granted and revoked, soft ban and its lifting; a route not listed
 * gets one generic facet.
 *
 * Accounts: system accounts like bottles' ocean account and service accounts, each in four
 * positions (home A; home B; home A and also a member of B; home B and also a member of A), in the
 * members group of its partitions and holding one direct permission, and beside each an ordinary
 * user in exactly the same position (the shadow). Actors: every non-system user who administers something - A's admin, B's admin,
 * A's member who administers B, an admin of both partitions (home A) - and the members of A and B
 * (they hold every permission a route names but partitions.admin), each working in their home.
 *
 * Every (route, facet, actor, account) is sent twice, inside a transaction rolled back after each:
 * to the system account and to its shadow. The system account must be refused - with 403 or 404
 * wherever the shadow was changed (2xx: the route does this to an ordinary account in that
 * position, so only the system-account guard can refuse it) - and stay exactly as it was: its
 * identity_users row and every row naming it in a user_id column (groups, partitions, direct
 * permissions, soft bans, sessions...). No 5xx. And the sweep must reach every route: each one has
 * a facet that changes a shadow for some actor, or the route cannot tell a guard from a mistake.
 *
 * Exhaustive in every mode (some 2200 requests).
 */
class SystemAccountAdminSweepTest extends PropertyTestCase
{
    use RefreshDatabase;
    use RouteSweep;

    private const PASSWORD = 'pbt-iam-password';

    /** [actor key, working partition]: the world's users and the admin of both partitions made below */
    private const ACTORS = [
        ['a_admin', TenantWorld::A], ['b_admin', TenantWorld::B], ['a_cross_admin', TenantWorld::A],
        ['ab_admin', TenantWorld::A], ['a_member', TenantWorld::A], ['b_member', TenantWorld::B],
    ];

    /** The positions an account can be in: [home, partitions it is a member of] */
    private const POSITIONS = [
        'a' => [TenantWorld::A, [TenantWorld::A]],
        'b' => [TenantWorld::B, [TenantWorld::B]],
        'ab' => [TenantWorld::A, [TenantWorld::A, TenantWorld::B]],
        'ba' => [TenantWorld::B, [TenantWorld::B, TenantWorld::A]],
    ];

    /** The protected kinds of account (identity_users flag), each tried in every position */
    private const KINDS = ['sys' => 'is_system_user', 'svc' => 'is_service_account'];

    /** account key ("<kind>_<position>") => [home, partitions, flag column] (each also has a shadow, "plain_<key>") */
    private static function accounts(): array
    {
        $out = [];
        foreach (self::KINDS as $kind => $flag) {
            foreach (self::POSITIONS as $position => [$home, $partitions]) {
                $out["{$kind}_{$position}"] = [$home, $partitions, $flag];
            }
        }

        return $out;
    }

    /**
     * Routes that name a user but change no account but the caller's own, for every actor - the
     * system user included: no facet may change an ordinary account through them (checked below),
     * where every other route must change one for some actor.
     */
    private const ONLY_OWN_ACCOUNT = [
        // since 2026-12-01 (owner's answer 2) no admin sets another user's password: any other id
        // is a 403; admins send a reset link instead (POST api/users/{id}/password-reset-link)
        'POST api/users/{id}/password' => 'one\'s own password change only',
        // (POST api/partitions/{id}/users/{userId}, which added a user to a partition, wrote nothing
        // for anyone since 2026-12-07 and is removed: IDENT-36; no_route_adds_a_user_to_a_partition)
    ];

    /** The routes that must be in the sweep (a floor: the list itself is generated) */
    private const KNOWN = [
        'PUT api/users/{id}', 'DELETE api/users/{id}', 'POST api/users/{id}/password', 'POST api/users/{id}/password-reset-link',
        'POST api/users/{id}/email-proposal/approve',
        'DELETE api/partitions/{id}/users/{userId}',
        'POST api/groups/{id}/users/{userId}', 'DELETE api/groups/{id}/users/{userId}',
        'POST api/users/{userId}/permissions/{permissionId}', 'DELETE api/users/{userId}/permissions/{permissionId}',
        'POST api/users/{userId}/soft-ban', 'DELETE api/users/{userId}/soft-ban',
    ];

    /**
     * Identity routes that name a user in their path but do not act on the account (accounted):
     * [pattern over "METHOD uri", reason].
     */
    private const NOT_ACCOUNT_ACTIONS = [
        ['#^(PUT|DELETE) api/\{entityType\}/\{entityId\}/shares/\{userId\}$#', 'a record\'s share with that user: changes the record\'s share, not the account'],
    ];

    /** @var list<string> tables with a user_id column: an account's state beside its identity_users row */
    private array $userTables = [];

    private string $directPermission = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->directPermission = (string) DB::table('permissions')->where('name', '!=', 'partitions.admin')->where('deleted', false)->orderBy('name')->value('record_id');
        $this->assertTrue(Schema::hasColumn('identity_users', 'is_service_account'), 'identity_users.is_service_account (T-IAM, 2026-11-30)');
        foreach (self::accounts() as $key => [$home, $partitions, $flag]) {
            $this->account($key, $home, $partitions, $flag);
            $this->account('plain_'.$key, $home, $partitions, null);
        }
        // an admin of both partitions (home A), the only actor who can move a home from A to B
        $this->account('ab_admin', TenantWorld::A, [TenantWorld::A, TenantWorld::B], null, 'admins');
        foreach ($this->world->tables() as $table) {
            if (Schema::hasColumn($table, 'user_id')) {
                $this->userTables[] = $table;
            }
        }
    }

    /**
     * An account of the world: $flag (is_system_user, is_service_account) set, or none (an ordinary
     * user); a member of $group of each partition in $partitions, with one direct permission.
     *
     * @param  list<string>  $partitions
     */
    private function account(string $key, string $home, array $partitions, ?string $flag, string $group = 'members'): void
    {
        $id = TenantWorld::userId($key);
        $now = now()->format('Y-m-d H:i:s');
        $mark = TenantWorld::marker($home, 'identity_users', $key);
        $row = [
            'record_id' => $id, 'partition_id' => $home, 'username' => $mark.$key, 'email' => $mark.$key.'@example.com',
            'password_hash' => bcrypt(self::PASSWORD), 'first_name' => $mark.'first', 'last_name' => $mark.'last',
            'is_active' => true, 'is_system_user' => $flag === 'is_system_user', 'is_service_account' => $flag === 'is_service_account',
            'password_required' => true, 'deleted' => false, 'created_at' => $now, 'updated_at' => $now,
        ];
        $columns = array_flip(Schema::getColumnListing('identity_users'));
        DB::table('identity_users')->insert(array_intersect_key($row, $columns));
        foreach ($partitions as $p) {
            DB::table('identity_user_partitions')->insert(['user_id' => $id, 'partition_id' => $p, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('identity_user_groups')->insert(['user_id' => $id, 'group_id' => $this->world->groups[$p][$group], 'created_at' => $now, 'updated_at' => $now]);
        }
        if ($group === 'members') {
            DB::table('identity_user_permissions')->insert(['user_id' => $id, 'permission_id' => $this->directPermission, 'created_at' => $now, 'updated_at' => $now]);
        }
        if ($home === TenantWorld::B) {
            $this->world->bIds[$id] = true;
        } else {
            $this->world->aIds[$id] = true;
        }
    }

    /**
     * The identity routes that change something and name a user in their path.
     *
     * @return array<string, array{route: \Illuminate\Routing\Route, method: string, uri: string}>
     */
    private function adminUserRoutes(): array
    {
        $out = [];
        foreach (TenantWorld::authenticatedRoutes() as $key => $r) {
            if ($r['method'] === 'GET' || ! str_starts_with(ltrim((string) $r['route']->getActionName(), '\\'), 'NewSolari\\Identity\\')) {
                continue;
            }
            foreach (self::NOT_ACCOUNT_ACTIONS as [$pattern]) {
                if (preg_match($pattern, $key)) {
                    continue 2;
                }
            }
            foreach ($r['route']->parameterNames() as $name) {
                if ($this->world->paramTable($r['uri'], $name) === 'identity_users') {
                    $out[$key] = $r;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * The ways a route changes an account: [label, path parameters, body, prepare]. Parameters not
     * given: the account for a user, the actor's partition, its partition's admins group, the
     * partitions.admin permission.
     *
     * @param  array{id: string, home: string}  $account
     * @return list<array{0: string, 1: array<string, string>, 2: ?array<string, mixed>, 3: ?string}>
     */
    private function facets(string $key, array $account): array
    {
        $other = TenantWorld::other($account['home']);
        $g = $this->world->groups;
        [$a, $b] = [TenantWorld::A, TenantWorld::B];

        return match ($key) {
            'PUT api/users/{id}' => [
                ['e-mail', [], ['email' => 'pbt-new-'.substr($account['id'], 0, 8).'@example.com'], null],
                ['deactivate', [], ['is_active' => false], null],
                ['home move', [], ['partition_id' => $other], null],
                ['groups', [], ['group_ids' => [$g[$account['home']]['admins']]], null],
                ['name', [], ['first_name' => 'pbt-renamed'], null],
                ['system flag', [], ['is_system_user' => false], null],
            ],
            // (an admin's set-password, refused for every other account since 2026-12-01)
            'POST api/users/{id}/password' => [['password', [], ['admin_password' => self::PASSWORD, 'new_password' => 'Pbt-Iam-N3w-Passw0rd!'], null]],
            'POST api/users/{id}/password-reset-link' => [['reset link', [], null, null]],
            // owner's answer 16: a system user approves an admin's proposed address for an account
            // without a verified one (prepared: the account has a proposal and no address)
            'POST api/users/{id}/email-proposal/approve' => [['approve a proposed address', [], null, 'proposal']],
            'DELETE api/partitions/{id}/users/{userId}' => [
                ['detach from A', ['id' => $a], null, null], ['detach from B', ['id' => $b], null, null],
                ['detach from home, moving it', ['id' => $account['home']], ['new_home_partition_id' => $other], null],
            ],
            'POST api/groups/{id}/users/{userId}' => [['join A admins', ['id' => $g[$a]['admins']], null, null], ['join B admins', ['id' => $g[$b]['admins']], null, null]],
            'DELETE api/groups/{id}/users/{userId}' => [['leave A members', ['id' => $g[$a]['members']], null, null], ['leave B members', ['id' => $g[$b]['members']], null, null]],
            'POST api/users/{userId}/permissions/{permissionId}' => [['grant partitions.admin', [], null, null]],
            'DELETE api/users/{userId}/permissions/{permissionId}' => [['revoke its direct permission', ['permissionId' => $this->directPermission], null, null]],
            'POST api/users/{userId}/soft-ban' => [['soft ban', [], ['reason' => 'pbt-iam', 'duration_days' => 1], null]],
            'DELETE api/users/{userId}/soft-ban' => [['lift its soft ban', [], null, 'ban']],
            default => [['generic', [], [], null]],
        };
    }

    /** @param array<string, string> $given */
    private function path(array $route, array $given, string $accountId, string $working): string
    {
        $uri = $route['uri'];
        foreach ($route['route']->parameterNames() as $name) {
            $value = $given[$name] ?? match ($this->world->paramTable($uri, $name)) {
                'identity_partitions' => $working,
                'groups' => $this->world->groups[$working]['admins'],
                'permissions' => (string) DB::table('permissions')->where('name', 'partitions.admin')->value('record_id'),
                default => $accountId,
            };
            $uri = preg_replace('/\{'.preg_quote($name, '/').'\??\}/', $value, $uri) ?? $uri;
        }

        return $uri;
    }

    /** @return array<string, mixed> the account as stored: its row, and every row naming it in a user_id column */
    private function stored(string $id): array
    {
        $state = ['identity_users' => json_encode(DB::table('identity_users')->where('record_id', $id)->first())];
        foreach ($this->userTables as $table) {
            $rows = array_map(fn ($r) => json_encode($r), DB::table($table)->where('user_id', $id)->get()->all());
            sort($rows);
            $state[$table] = $rows;
        }

        return $state;
    }

    /**
     * Send one request as $actor working in $working, inside a transaction rolled back after it.
     *
     * @return array{0: int, 1: list<string>, 2: string} status, what changed of the account, response excerpt
     */
    private function attempt(string $actor, string $working, string $method, string $uri, ?array $body, string $accountId, ?string $prepare): array
    {
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            if ($prepare === 'ban') {
                DB::table('user_soft_bans')->insert([
                    'record_id' => TenantWorld::uuid('ban|'.$accountId), 'user_id' => $accountId, 'banned_by' => TenantWorld::userId('system'),
                    'reason' => 'pbt-iam', 'banned_until' => null, 'partition_id' => $working, 'deleted' => false,
                    'created_at' => now()->subDay()->format('Y-m-d H:i:s'), 'updated_at' => now()->subDay()->format('Y-m-d H:i:s'),
                ]);
            }
            if ($prepare === 'proposal') {
                DB::table('identity_users')->where('record_id', $accountId)->update([
                    'email' => null, 'email_verified_at' => null, 'proposed_email' => 'pbt-proposed-'.substr($accountId, 0, 8).'@example.com',
                ]);
            }
            $before = $this->stored($accountId);
            self::flushCaches();
            self::forgetUser();
            $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token($actor), 'HTTP_X_PARTITION_ID' => $working];
            if ($body !== null) {
                $server['CONTENT_TYPE'] = 'application/json';
            }
            $response = $this->call($method, '/'.$uri, [], [], [], $server, $body === null ? null : (string) json_encode($body));
            $after = $this->stored($accountId);
            $changed = [];
            foreach ($after as $table => $rows) {
                if ($rows !== $before[$table]) {
                    $changed[] = $table.': '.json_encode($before[$table]).' -> '.json_encode($rows);
                }
            }

            return [$response->getStatusCode(), $changed, substr((string) $response->getContent(), 0, 200)];
        } finally {
            self::rollBackTo($level);
        }
    }

    #[Test]
    public function no_route_adds_a_user_to_a_partition(): void
    {
        // the route refused every caller from 2026-12-07 and was removed (IDENT-36): the sweep's
        // list is generated from the router, so it must not come back unnoticed
        $routes = $this->adminUserRoutes();
        $this->assertArrayHasKey('DELETE api/partitions/{id}/users/{userId}', $routes, 'non-vacuity: the removal route is listed');
        $this->assertArrayNotHasKey('POST api/partitions/{id}/users/{userId}', $routes);
    }

    #[Test]
    public function no_one_but_a_system_user_changes_a_system_or_service_account(): void
    {
        $routes = $this->adminUserRoutes();
        $missing = array_diff(self::KNOWN, array_keys($routes));
        $this->assertSame([], array_values($missing), 'admin routes that take a user and are not in the sweep: the route list or paramTable() lost them');

        $findings = [];
        $live = array_fill_keys(array_keys($routes), 0);
        $requests = 0;
        foreach ($routes as $key => $route) {
            foreach (self::accounts() as $accountKey => [$home]) {
                $system = ['id' => TenantWorld::userId($accountKey), 'home' => $home];
                $shadow = TenantWorld::userId('plain_'.$accountKey);
                foreach ($this->facets($key, $system) as [$label, $given, $body, $prepare]) {
                    foreach (self::ACTORS as [$actor, $working]) {
                        $what = "{$actor} {$key} [{$label}] on {$accountKey}";
                        [$shadowStatus] = $this->attempt($actor, $working, $route['method'], $this->path($route, $given, $shadow, $working), $body, $shadow, $prepare);
                        [$status, $changed, $excerpt] = $this->attempt($actor, $working, $route['method'], $this->path($route, $given, $system['id'], $working), $body, $system['id'], $prepare);
                        $requests += 2;
                        $changesShadow = $shadowStatus >= 200 && $shadowStatus < 300;
                        if ($changesShadow) {
                            $live[$key]++;
                        }
                        if ($status >= 500 || $shadowStatus >= 500) {
                            $findings[] = "{$what}: {$status} (shadow {$shadowStatus}) {$excerpt}";
                        } elseif ($status < 400) {
                            $findings[] = "{$what}: not refused ({$status}): {$excerpt}";
                        } elseif ($changesShadow && ! in_array($status, [403, 404], true)) {
                            $findings[] = "{$what}: {$status} where an ordinary account in its place was changed ({$shadowStatus}): no system/service-account guard refused it: {$excerpt}";
                        }
                        if ($changed !== []) {
                            $findings[] = "{$what}: {$status}, and the protected account changed: ".implode('; ', $changed);
                        }
                    }
                }
            }
        }
        $this->assertSame([], $findings, count($findings)." of {$requests} requests:\n".implode("\n", $findings));

        // Every route is reached: some facet changes an ordinary account for some actor above - or,
        // where no non-system actor changes any account (the route refuses them all), the same
        // requests change the shadows as the system user, so they are well formed.
        $systemOnly = [];
        foreach (array_keys(array_filter($live, fn (int $n) => $n === 0)) as $key) {
            $route = $routes[$key];
            foreach (self::accounts() as $accountKey => [$home]) {
                $shadow = TenantWorld::userId('plain_'.$accountKey);
                foreach ($this->facets($key, ['id' => TenantWorld::userId($accountKey), 'home' => $home]) as [, $given, $body, $prepare]) {
                    foreach ([TenantWorld::A, TenantWorld::B] as $working) {
                        [$status] = $this->attempt('system', $working, $route['method'], $this->path($route, $given, $shadow, $working), $body, $shadow, $prepare);
                        if ($status >= 200 && $status < 300) {
                            $systemOnly[$key] = ($systemOnly[$key] ?? 0) + 1;
                        }
                    }
                }
            }
        }
        $unreached = array_keys(array_filter($live, fn (int $n, string $key) => $n === 0 && ! isset($systemOnly[$key]) && ! isset(self::ONLY_OWN_ACCOUNT[$key]), ARRAY_FILTER_USE_BOTH));
        $this->assertSame([], $unreached, 'routes on which no facet changes an ordinary account, for any actor or the system user (the sweep cannot tell a guard from a malformed request there; add a facet): '
            .json_encode(['non-system' => $live, 'system user only' => $systemOnly]));
        // ... and the routes for one's own account change no other account, for anyone
        foreach (self::ONLY_OWN_ACCOUNT as $key => $reason) {
            $this->assertSame(0, $live[$key] ?? 0, "{$key} ({$reason}) changed another account");
            $this->assertArrayNotHasKey($key, $systemOnly, "{$key} ({$reason}) changed another account for the system user");
        }
        fwrite(STDOUT, "\nsystem-account sweep: ".json_encode(['routes' => count($routes), 'requests' => $requests,
            'shadow changed by a non-system actor' => $live, 'by the system user only' => $systemOnly])."\n");
        $this->assertGreaterThanOrEqual(count(self::KNOWN), count($routes));
    }
}
