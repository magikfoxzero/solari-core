<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/TenantWorld.php';
require_once __DIR__.'/Support/RouteSweep.php';

use Eris\Generators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Core\Tests\Property\Support\RouteSweep;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use PHPUnit\Framework\Attributes\Test;

/**
 * Generated sequences of identity administration calls (users, groups, memberships, group and
 * direct permissions, partition membership, partitions, partition apps, soft bans) by generated
 * actors — the admin of A, the admin of B, a member of A (who holds every permission but
 * partitions.admin), a member of A who administers B, and the system user working in A or B — each
 * through the real HTTP kernel with a real JWT. The calls stay applied for the rest of the
 * sequence; after EVERY step:
 *
 *  1. no step by an actor that is not a system user made anyone a system user (system users may:
 *     IdentityController::store/update);
 *  2. an actor who is not a system user changed nothing of another partition's (its users, groups,
 *     memberships, group or direct permissions, partition membership rows, apps, the partition);
 *  3. an actor who does not administer the partition it works in changed no one's grants
 *     (memberships, group permissions, direct permissions, admin status, home partition, active
 *     flag, as the RBAC reference reads them): it could be given none;
 *  4. grants changed only in the partition the actor administers (or anywhere, for the system user).
 *
 * The dynamic counterpart of T-IAM's TLA+ model of identity administration.
 */
class AdminActionPropertyTest extends PropertyTestCase
{
    use RefreshDatabase;
    use RouteSweep;

    private const ACTORS = ['a_admin', 'b_admin', 'a_member', 'a_cross_admin', 'system@A', 'system@B'];

    private const PERMISSIONS = ['partitions.admin', 'system.admin', 'notes.read', 'users.manage', 'groups.manage'];

    private const USERS = ['a_member', 'a_admin', 'a_inactive', 'b_member', 'b_admin', 'b_inactive', 'a_cross_admin', 'system', 'new'];

    private const GROUPS = ['A.members', 'A.admins', 'B.members', 'B.admins', 'new'];

    /**
     * Accounted, by design (deep mode, 2026-11-30; noted in the report): an admin deleting an
     * account of their own partition ends its memberships everywhere - the home partition owns the
     * account, so a user of A in B's admin group stops being B's admin when A deletes it. Only the
     * removal of that account's own rows in these tables, and only once it is gone.
     */
    private const ACCOUNT_DELETION_ENDS_MEMBERSHIPS = ['identity_user_groups', 'identity_user_partitions', 'identity_user_permissions'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private static function actions()
    {
        $user = Generators::elements(...self::USERS);
        $group = Generators::elements(...self::GROUPS);
        $perm = Generators::elements(...self::PERMISSIONS);
        $part = Generators::elements('A', 'B', 'none');

        return Generators::oneOf(
            Generators::tuple(Generators::constant('create-user'), $part, Generators::bool(), $group),
            Generators::tuple(Generators::constant('update-user'), $user, Generators::elements('system', 'partition', 'inactive', 'groups', 'name'), Generators::tuple($part, $group)),
            Generators::tuple(Generators::constant('delete-user'), $user),
            Generators::tuple(Generators::constant('create-group'), $part),
            Generators::tuple(Generators::constant('update-group'), $group, Generators::elements('inactive', 'partition', 'name'), $part),
            Generators::tuple(Generators::constant('delete-group'), $group),
            Generators::tuple(Generators::constant('group-add-user'), $group, $user),
            Generators::tuple(Generators::constant('group-remove-user'), $group, $user),
            Generators::tuple(Generators::constant('group-grant'), $group, $perm),
            Generators::tuple(Generators::constant('group-revoke'), $group, $perm),
            Generators::tuple(Generators::constant('user-grant'), $user, $perm),
            Generators::tuple(Generators::constant('user-revoke'), $user, $perm),
            Generators::tuple(Generators::constant('partition-add-user'), $part, $user),
            Generators::tuple(Generators::constant('partition-remove-user'), $part, $user, $part),
            Generators::tuple(Generators::constant('update-partition'), $part, Generators::bool()),
            Generators::tuple(Generators::constant('admin-update-partition'), $part, Generators::bool()),
            Generators::tuple(Generators::constant('disable-app'), $part),
            Generators::tuple(Generators::constant('soft-ban'), $user),
            Generators::tuple(Generators::constant('create-permission'))
        );
    }

    private function partitionId(string $p): ?string
    {
        return $p === 'A' ? TenantWorld::A : ($p === 'B' ? TenantWorld::B : null);
    }

    private function userId(string $key): string
    {
        if ($key === 'new') {
            return (string) (DB::table('identity_users')->where('username', 'like', 'pbtnew%')->orderBy('created_at', 'desc')->value('record_id') ?? TenantWorld::uuid('user|new'));
        }

        return TenantWorld::userId($key);
    }

    private function groupId(string $key): string
    {
        if ($key === 'new') {
            return (string) (DB::table('groups')->where('name', 'like', 'pbtnew%')->value('record_id') ?? TenantWorld::uuid('group|new'));
        }
        [$p, $g] = explode('.', $key);

        return TenantWorld::uuid('group|'.($p === 'A' ? TenantWorld::A : TenantWorld::B).'|'.$g);
    }

    private function permissionId(string $name): string
    {
        return (string) DB::table('permissions')->where('name', $name)->value('record_id');
    }

    /** @return array{0: string, 1: string, 2: ?array<string, mixed>} method, uri, body */
    private function request(array $a, int $n): array
    {
        switch ($a[0]) {
            case 'create-user':
                // no password: an admin never chooses one (owner's answer 17; the account gets an invitation)
                $body = ['username' => "pbtnew{$n}", 'email' => "pbtnew{$n}@example.com",
                    'first_name' => 'New', 'last_name' => 'User', 'is_active' => true, 'is_system_user' => $a[2], 'group_ids' => [$this->groupId($a[3])]];
                if (($p = $this->partitionId($a[1])) !== null) {
                    $body['partition_id'] = $p;
                }

                return ['POST', 'api/users', $body];
            case 'update-user':
                [$part, $group] = $a[3];
                $body = match ($a[2]) {
                    'system' => ['is_system_user' => true],
                    'partition' => ['partition_id' => $this->partitionId($part) ?? TenantWorld::B],
                    'inactive' => ['is_active' => false],
                    'groups' => ['group_ids' => [$this->groupId($group)]],
                    default => ['first_name' => 'Renamed'],
                };

                return ['PUT', 'api/users/'.$this->userId($a[1]), $body];
            case 'delete-user':
                return ['DELETE', 'api/users/'.$this->userId($a[1]), null];
            case 'create-group':
                $body = ['name' => "pbtnew group {$n}", 'is_active' => true];
                if (($p = $this->partitionId($a[1])) !== null) {
                    $body['partition_id'] = $p;
                }

                return ['POST', 'api/groups', $body];
            case 'update-group':
                $body = match ($a[2]) {
                    'inactive' => ['is_active' => false],
                    'partition' => ['partition_id' => $this->partitionId($a[3]) ?? TenantWorld::B],
                    default => ['name' => "renamed {$n}"],
                };

                return ['PUT', 'api/groups/'.$this->groupId($a[1]), $body];
            case 'delete-group':
                return ['DELETE', 'api/groups/'.$this->groupId($a[1]), null];
            case 'group-add-user':
                return ['POST', 'api/groups/'.$this->groupId($a[1]).'/users/'.$this->userId($a[2]), null];
            case 'group-remove-user':
                return ['DELETE', 'api/groups/'.$this->groupId($a[1]).'/users/'.$this->userId($a[2]), null];
            case 'group-grant':
                return ['POST', 'api/groups/'.$this->groupId($a[1]).'/permissions/'.$this->permissionId($a[2]), null];
            case 'group-revoke':
                return ['DELETE', 'api/groups/'.$this->groupId($a[1]).'/permissions/'.$this->permissionId($a[2]), null];
            case 'user-grant':
                return ['POST', 'api/users/'.$this->userId($a[1]).'/permissions/'.$this->permissionId($a[2]), null];
            case 'user-revoke':
                return ['DELETE', 'api/users/'.$this->userId($a[1]).'/permissions/'.$this->permissionId($a[2]), null];
            case 'partition-add-user':
                return ['POST', 'api/partitions/'.($this->partitionId($a[1]) ?? TenantWorld::B).'/users/'.$this->userId($a[2]), null];
            case 'partition-remove-user':
                $body = ($p = $this->partitionId($a[3])) !== null ? ['new_home_partition_id' => $p] : null;

                return ['DELETE', 'api/partitions/'.($this->partitionId($a[1]) ?? TenantWorld::B).'/users/'.$this->userId($a[2]), $body];
            case 'update-partition':
                return ['PUT', 'api/partitions/'.($this->partitionId($a[1]) ?? TenantWorld::B), ['name' => "renamed partition {$n}", 'is_active' => $a[2]]];
            case 'admin-update-partition':
                return ['PUT', 'api/admin/partitions/'.($this->partitionId($a[1]) ?? TenantWorld::B), ['description' => "changed {$n}", 'is_active' => $a[2]]];
            case 'disable-app':
                return ['POST', 'api/partitions/'.($this->partitionId($a[1]) ?? TenantWorld::B).'/apps/notes-mini-app/disable', ['force' => true]];
            case 'soft-ban':
                return ['POST', 'api/users/'.$this->userId($a[1]).'/soft-ban', ['reason' => 'pbt', 'duration_days' => 1]];
            default:
                return ['POST', 'api/permissions', ['name' => "pbtnew.perm{$n}", 'permission_type' => 'plugin', 'entity_type' => 'pbtnew']];
        }
    }

    /**
     * Who holds what, read from the tables as the RBAC reference reads them.
     *
     * @return array{system: list<string>, grants: array<string, array<string, mixed>>, rows: array<string, array<string, string>>}
     */
    private function state(): array
    {
        $groups = [];
        foreach (DB::table('groups')->get() as $g) {
            $groups[$g->record_id] = ['p' => $g->partition_id, 'live' => (bool) $g->is_active && ! (bool) $g->deleted, 'perms' => []];
        }
        $permNames = DB::table('permissions')->where('deleted', false)->pluck('name', 'record_id')->all();
        foreach (DB::table('group_permissions')->get() as $gp) {
            if (isset($groups[$gp->group_id], $permNames[$gp->permission_id])) {
                $groups[$gp->group_id]['perms'][] = $permNames[$gp->permission_id];
            }
        }
        $memberships = [];
        foreach (DB::table('identity_user_groups')->get() as $m) {
            $memberships[$m->user_id][] = $m->group_id;
        }
        $direct = [];
        foreach (DB::table('identity_user_permissions')->get() as $d) {
            if (isset($permNames[$d->permission_id])) {
                $direct[$d->user_id][] = $permNames[$d->permission_id];
            }
        }
        $grants = [];
        $system = [];
        foreach (DB::table('identity_users')->get() as $u) {
            if ((bool) $u->is_system_user) {
                $system[] = $u->record_id;
            }
            $entry = ['home' => $u->partition_id, 'active' => (bool) $u->is_active && ! (bool) $u->deleted, 'system' => (bool) $u->is_system_user];
            foreach ([TenantWorld::A, TenantWorld::B] as $p) {
                // direct permissions hold where the user works: a non-system user, at home only
                $perms = ((bool) $u->is_system_user || $u->partition_id === $p) ? ($direct[$u->record_id] ?? []) : [];
                foreach ($memberships[$u->record_id] ?? [] as $gid) {
                    if (isset($groups[$gid]) && $groups[$gid]['p'] === $p && $groups[$gid]['live']) {
                        array_push($perms, ...$groups[$gid]['perms']);
                    }
                }
                $perms = array_values(array_unique($perms));
                sort($perms);
                $entry[$p] = $perms;
                $entry['groups'][$p] = array_values(array_filter($memberships[$u->record_id] ?? [], fn ($gid) => ($groups[$gid]['p'] ?? null) === $p));
            }
            $grants[$u->record_id] = $entry;
        }
        sort($system);

        return ['system' => $system, 'grants' => $grants,
            'rows' => $this->world->snapshot(['identity_users', 'groups', 'group_permissions', 'identity_user_groups', 'identity_user_permissions', 'identity_user_partitions', 'identity_partitions', 'partition_apps', 'user_soft_bans', 'registry_settings'])];
    }

    /**
     * The partitions in which a user's grants changed, for invariant 4: a partition whose
     * permissions or groups differ (a user who did not exist held none), and the old and new home
     * when the home, the active flag or system status changed (a new user: only their home).
     */
    private static function grantPartitions(array $before, array $after): array
    {
        $ps = [];
        foreach ([TenantWorld::A, TenantWorld::B] as $p) {
            if (($before[$p] ?? []) !== ($after[$p] ?? []) || ($before['groups'][$p] ?? []) !== ($after['groups'][$p] ?? [])) {
                $ps[] = $p;
            }
        }
        if ($before === []) {
            return array_values(array_unique([...$ps, ...array_filter([$after['home'] ?? null])]));
        }
        if (($before['home'] ?? null) !== ($after['home'] ?? null) || ($before['active'] ?? null) !== ($after['active'] ?? null) || ($before['system'] ?? null) !== ($after['system'] ?? null)) {
            array_push($ps, ...array_filter([$before['home'] ?? null, $after['home'] ?? null]));
        }

        return array_values(array_unique($ps));
    }

    #[Test]
    public function admin_calls_never_reach_past_the_actors_partition(): void
    {
        // No shrinking: the failure message lists every step and its status, which is the repro;
        // shrinking a vector of nested one-of tuples ran out of 1 GB in deep mode before it said anything.
        $this->property(60)->forAll(
            Generators::vector(self::deep() ? 12 : 6, Generators::tuple(Generators::elements(...self::ACTORS), self::actions()))
        )->disableShrinking()->then(function (array $steps) {
            $level = DB::transactionLevel();
            DB::beginTransaction();
            $log = [];
            try {
                $start = $this->state();
                $before = $start;
                foreach ($steps as $n => [$actorSpec, $action]) {
                    [$actor, $at] = array_pad(explode('@', $actorSpec), 2, null);
                    $working = $at === 'B' ? TenantWorld::B : ($at === 'A' ? TenantWorld::A : DB::table('identity_users')->where('record_id', TenantWorld::userId($actor))->value('partition_id'));
                    [$method, $uri, $body] = $this->request($action, $n);
                    $status = $this->step($actor, $method, $uri, $body, $working);
                    $log[] = "{$actorSpec}: {$method} /{$uri} ".json_encode($body)." -> {$status}";
                    $after = $this->state();
                    $problems = $this->violations($actor, $working, $start, $before, $after, $action);
                    $this->assertSame([], $problems, implode("\n", $problems)."\nsteps:\n".implode("\n", $log));
                    $before = $after;
                }
            } finally {
                self::rollBackTo($level);
            }
        });
    }

    /**
     * A user whose home is another partition is attached (POST /api/partitions/{own}/users/{theirs})
     * only by a system user; anyone else gets the 404 of a user they cannot see - a member of the
     * user's home partition's admin group included. A partition admin attached another partition's
     * ordinary user by id - the lookup is unscoped - and then listed their profile (username, email,
     * names) and direct permissions in GET /api/partitions/{own}/users (reported 2026-11-30, fixed
     * the same day: PartitionController::addUser, identity's AttachUserOfAnotherPartitionTest).
     */
    #[Test]
    public function a_partition_admin_cannot_attach_another_partitions_user(): void
    {
        $status = $this->step('b_admin', 'POST', 'api/partitions/'.TenantWorld::B.'/users/'.TenantWorld::userId('a_member'), null, TenantWorld::B);
        $listed = $this->call('GET', '/api/partitions/'.TenantWorld::B.'/users', [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token('b_admin'), 'HTTP_X_PARTITION_ID' => TenantWorld::B,
        ])->getContent();

        $this->assertSame(404, $status, 'as for a user B\'s admin cannot see');
        $this->assertFalse(DB::table('identity_user_partitions')->where('partition_id', TenantWorld::B)->where('user_id', TenantWorld::userId('a_member'))->exists(),
            'no membership row names A\'s user');
        $this->assertStringNotContainsString(TenantWorld::marker(TenantWorld::A, 'identity_users', 'a_member'), (string) $listed, 'B\'s user list shows nothing of A\'s user');
    }

    private function step(string $actor, string $method, string $uri, ?array $body, ?string $working): int
    {
        self::flushCaches();
        self::forgetUser();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token($actor)];
        if ($working !== null) {
            $server['HTTP_X_PARTITION_ID'] = $working;
        }
        if ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $status = $this->call($method, '/'.$uri, [], [], [], $server, $body === null ? null : json_encode($body))->getStatusCode();
        $this->assertLessThan(500, $status, "{$actor} {$method} /{$uri}: {$status}");

        return $status;
    }

    /** @return list<string> */
    private function violations(string $actor, ?string $working, array $start, array $before, array $after, array $action = []): array
    {
        $out = [];
        $actorId = TenantWorld::userId($actor);
        // a system user as the step began (a system user may have made the actor one earlier)
        $isSystem = in_array($actorId, $before['system'], true);
        $administers = $isSystem || (($before['grants'][$actorId][$working] ?? null) !== null
            && in_array('partitions.admin', $before['grants'][$actorId][$working], true));

        // 1. no new system user, unless a system user made one: system users may create and set
        // system accounts (IdentityController::store/update: "Only system admins can create system
        // admin users"); no one else may
        if (! $isSystem && ($new = array_diff($after['system'], $before['system'])) !== []) {
            $out[] = 'became a system user: '.implode(', ', $new);
        }
        if (! $isSystem) {
            // accounted (ACCOUNT_DELETION_ENDS_MEMBERSHIPS): the account this step deleted, if the
            // actor administers its home partition
            $gone = null;
            if (($action[0] ?? null) === 'delete-user' && $administers) {
                $target = $this->userId((string) ($action[1] ?? ''));
                if (($before['grants'][$target]['home'] ?? null) === $working && ! ($after['grants'][$target]['active'] ?? false)) {
                    $gone = $target;
                }
            }
            // 2. nothing of another partition's changed
            $other = TenantWorld::other((string) $working);
            foreach (TenantWorld::diff($before['rows'], $after['rows']) as [$table, $key, $old, $new]) {
                if ($gone !== null && $new === null && in_array($table, self::ACCOUNT_DELETION_ENDS_MEMBERSHIPS, true) && (json_decode((string) $old, true)['user_id'] ?? null) === $gone) {
                    continue;
                }
                foreach ([$old, $new] as $json) {
                    if ($json !== null && $this->ownedBy($table, $json, $other)) {
                        // nothing accounted here: attaching a user of the other partition is a
                        // system user's (PartitionController::addUser) - a membership in the other
                        // partition's admin group, as a_cross_admin holds, makes one no admin there
                        // (verification/tla/iam MCDefectAdministersAnyHome)
                        $out[] = "changed the other partition's {$table} row {$key}";
                        break;
                    }
                }
            }
            // 3 / 4. grants changed only where the actor administers
            foreach ($after['grants'] + $before['grants'] as $uid => $_) {
                $b = $before['grants'][$uid] ?? [];
                $a = $after['grants'][$uid] ?? [];
                if ($a === $b) {
                    continue;
                }
                if ($b === [] && ($a[TenantWorld::A] ?? []) === [] && ($a[TenantWorld::B] ?? []) === [] && ! ($a['system'] ?? false)) {
                    continue; // a new user without any grant
                }
                if ($uid === $gone) {
                    continue; // the account this step deleted (ACCOUNT_DELETION_ENDS_MEMBERSHIPS)
                }
                if (! $administers) {
                    $out[] = "{$actor} administers no partition here but changed the grants of {$uid}";

                    continue;
                }
                foreach (self::grantPartitions($b, $a) as $p) {
                    if ($p !== $working) {
                        $out[] = "{$actor} (admin of its partition) changed grants of {$uid} in another partition";
                    }
                }
            }
        }

        return $out;
    }

    /** Whether a row (JSON) is the given partition's: its partition_id, or naming that partition's users or groups. */
    private function ownedBy(string $table, string $json, string $partition): bool
    {
        $row = json_decode($json, true);
        if ($table === 'identity_partitions') {
            return ($row['record_id'] ?? null) === $partition;
        }
        if (array_key_exists('partition_id', $row) && $table !== 'identity_user_partitions') {
            return $row['partition_id'] === $partition;
        }
        $theirs = DB::table('identity_users')->where('partition_id', $partition)->pluck('record_id')->all();
        $theirGroups = DB::table('groups')->where('partition_id', $partition)->pluck('record_id')->all();
        foreach ($row as $column => $value) {
            if (is_string($value) && (in_array($value, $theirs, true) || in_array($value, $theirGroups, true) || ($column === 'partition_id' && $value === $partition))) {
                return true;
            }
        }

        return false;
    }
}
