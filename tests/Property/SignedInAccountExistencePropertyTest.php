<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/TenantWorld.php';
require_once __DIR__.'/Support/RouteSweep.php';

use Eris\Generators;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Core\Tests\Property\Support\RouteSweep;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use PHPUnit\Framework\Attributes\Test;

/**
 * What a SIGNED-IN user learns of other accounts (triage A-14, 2026-12-06; the owner's rule since
 * wave 2: no account-existence oracles - PLAN 10 answer 15 fixed the public routes, IDENT-18). A
 * signed-in user may learn what her role lets her see: the accounts she can already list in her
 * partition (a member: `GET api/users/simple`, the active users of her partition; a partition admin:
 * `GET api/users`, every user of it). Anything beyond that - an account of another partition, an
 * account of hers she cannot list (inactive, for a member), a deleted account - must be
 * indistinguishable from one that never existed: the same status, the same body (her own request's
 * name, address or id blanked) and the same timing class.
 *
 * The world is TenantWorld's (partitions A and B, every module's tables seeded, real RS256 tokens
 * through the production authentication middleware, each request rolled back), with five target
 * accounts: `present` (an active member of A, a_peer), `foreign` (mallory: B's member),
 * `visitor` (b_visitor: homed in B, with a membership row for A - one of B's people only, the
 * owner's rule of 2026-12-07: identity's Support\PartitionPeople), `inactive` (A's inactive member),
 * `gone` (an account of A deleted through `DELETE api/users/{id}` before the sweep), and `ghost`
 * (an id, username and address no account ever had). Every route in
 * self::routes() - every route that takes a user id, a username or an address from the caller (the
 * inventory test below holds the list against the code) - is played as alice (a_member, every
 * permission but partitions.admin) and as A's partition admin, once per target, and the transcripts
 * are compared:
 *
 *  - status and body: the body with the request's own identifiers of the target replaced by
 *    TARGET_ID / TARGET_NAME / TARGET_EMAIL, every other UUID and every time stamp blanked;
 *  - the timing class: the work done before the response (RequestHandled) - SQL statements, mails
 *    sent, jobs queued, outgoing HTTP calls. Work after the response (mail the owner of a taken
 *    address gets, deferred callbacks) is not observable in the answer's timing and is not compared.
 *    CPU-only work (a password hash) is not counted.
 *
 * A target the actor can list may answer differently (that is the rule); so may a username check on
 * a target of the actor's own partition (owner, answer 15: usernames are public handles), marked
 * `handle`. Public routes that take an address or a name (forgot password, recovery, resend, passkey
 * options) are played anonymously after the signed-in ones: every target, `present` included, must
 * answer alike there (IDENT-18's rule) - and each request forgets the signed-in user first
 * (RouteSweep::forgetUser), because within one test Auth::user() survives into a later anonymous
 * request, where PartitionScope would then hide another partition's account and the comparison would
 * pass for the wrong reason (BACKLOG, OWNER-ID-2). Non-vacuity, asserted: on every route some
 * actor's `present` transcript differs from `ghost`'s (the route reaches the lookup), unless the route
 * says why not; on the public routes the work after the response (the mail to the account) differs
 * for `present` and for `foreign` - mallory's account, in her own partition, found by an anonymous
 * request.
 */
final class SignedInAccountExistencePropertyTest extends PropertyTestCase
{
    use RefreshDatabase;
    use RouteSweep;

    /** The password TenantWorld gives every user. */
    private const PASSWORD = 'pbt-iam-password';

    /** The actors who sign in: alice (a member holding every permission but partitions.admin) and A's partition admin. */
    private const ACTORS = ['a_member', 'a_admin'];

    /** @var array<string, array{id: string, username: string, email: string, partition: string}> */
    private array $targets = [];

    /** @var array<string, array<string, true>> actor => the ids it can list */
    private array $visible = [];

    private int $queries = 0;

    private int $mails = 0;

    private int $mailsAfter = 0;

    private int $queriesAfter = 0;

    private bool $handled = false;

    /** @var list<string> the REPORTED leaks' transcripts, as this run saw them (printed with the summary) */
    private array $reportedSeen = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            // the sweep's requests come from one test, many per route: no limit may answer for it
            'ratelimits.write.standard' => ['max_attempts' => 100000, 'decay_minutes' => 1],
            'ratelimits.global.max_attempts' => 100000,
            'ratelimits.global.max_attempts_limit' => 100000,
            'ratelimits.auth.login' => ['max_attempts' => 100000, 'decay_minutes' => 1],
            'ratelimits.passkey.authenticate' => ['max_attempts' => 100000, 'decay_minutes' => 1],
            'ratelimits.email' => ['max_attempts' => 100000, 'decay_minutes' => 1],
            'passkeys.mode' => 'hybrid',
            'passkeys.enabled' => true,
        ]);
        $this->setUpWorld();
        // The friends service's block check (private messages, chat invitations) answers "no
        // block": with the sweep's default upstream (every call a 503) those routes answered 503
        // before their own lookup of the user, for every target alike - nothing to compare.
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        Http::preventStrayRequests();
        Http::fake([
            '*/api/internal/user-blocks/has-between*' => Http::response(['has_block' => false]),
            '*' => Http::response(['value' => false, 'result' => 'pbt: upstream unavailable'], 503),
        ]);
        $this->seedTargets();
        // the baseline the sweep's write checks compare with, now that the targets are there
        $this->baseline = $this->world->snapshot();

        DB::listen(function () {
            if ($this->listening) {
                $this->handled ? $this->queriesAfter++ : $this->queries++;
            }
        });
        Event::listen(MessageSending::class, function () {
            if ($this->listening) {
                $this->handled ? $this->mailsAfter++ : $this->mails++;
            }
        });
        Event::listen(RequestHandled::class, function () {
            $this->handled = true;
        });
    }

    /**
     * The targets: a_peer (an active member of A, made here), mallory (b_member), A's inactive
     * member, a_gone (made here, then deleted by A's admin through the route), and two accounts
     * that never existed (one warms the route up, one is compared). Every real one has a verified
     * address (a reset or recovery link goes to a verified address only).
     */
    private function seedTargets(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        foreach (['a_peer', 'a_gone'] as $key) {
            $id = TenantWorld::userId($key);
            $mark = TenantWorld::marker(TenantWorld::A, 'identity_users', $key);
            DB::table('identity_users')->insert([
                'record_id' => $id, 'partition_id' => TenantWorld::A, 'username' => $mark.'user', 'email' => $mark.'@example.com',
                'password_hash' => bcrypt(self::PASSWORD), 'password_required' => true, 'first_name' => $mark.'first', 'last_name' => $mark.'last',
                'is_active' => true, 'is_system_user' => false, 'deleted' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('identity_user_partitions')->insert(['user_id' => $id, 'partition_id' => TenantWorld::A]);
            DB::table('identity_user_groups')->insert(['user_id' => $id, 'group_id' => $this->world->groups[TenantWorld::A]['members']]);
        }
        // b_visitor: homed in B, in B's members group, with membership rows for B and for A - a row
        // grants nothing (identity's Support\PartitionPeople): A's members cannot tell her from an
        // account that never existed. Until the owner's rule of 2026-12-07 such a row made her A's
        // member: a task assignee, a friend invitee, removable by A's admin there.
        $visitor = TenantWorld::userId('b_visitor');
        $mark = TenantWorld::marker(TenantWorld::B, 'identity_users', 'b_visitor');
        DB::table('identity_users')->insert([
            'record_id' => $visitor, 'partition_id' => TenantWorld::B, 'username' => $mark.'user', 'email' => $mark.'@example.com',
            'password_hash' => bcrypt(self::PASSWORD), 'password_required' => true, 'first_name' => $mark.'first', 'last_name' => $mark.'last',
            'is_active' => true, 'is_system_user' => false, 'deleted' => false, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('identity_user_partitions')->insert([['user_id' => $visitor, 'partition_id' => TenantWorld::B], ['user_id' => $visitor, 'partition_id' => TenantWorld::A]]);
        DB::table('identity_user_groups')->insert(['user_id' => $visitor, 'group_id' => $this->world->groups[TenantWorld::B]['members']]);
        DB::table('identity_users')->whereIn('record_id', array_map([TenantWorld::class, 'userId'], ['a_peer', 'b_member', 'b_visitor', 'a_inactive', 'a_gone']))
            ->update(['email_verified_at' => $now]);

        // a_gone: deleted the way the app deletes an account
        [$status, , $info] = $this->sendAndJudge('a_admin', 'DELETE', 'api/users/'.TenantWorld::userId('a_gone'), null, [], true, 'setup: delete a_gone');
        $this->assertSame(200, $status, 'the deletion itself works: '.($info['body'] ?? ''));
        // sendAndJudge rolls its request back: delete again, for good, outside it
        $this->deleteForGood(TenantWorld::userId('a_gone'));

        foreach (['present' => 'a_peer', 'foreign' => 'b_member', 'visitor' => 'b_visitor', 'inactive' => 'a_inactive', 'gone' => 'a_gone'] as $class => $key) {
            $p = str_starts_with($key, 'b_') ? TenantWorld::B : TenantWorld::A;
            $mark = TenantWorld::marker($p, 'identity_users', $key);
            $this->targets[$class] = ['id' => TenantWorld::userId($key), 'username' => $mark.'user', 'email' => $mark.'@example.com', 'partition' => $p];
        }
        foreach (['warm' => 'ghost-warm', 'ghost' => 'ghost'] as $class => $seed) {
            $mark = 'qqzmk'.substr(md5($seed), 0, 6);
            $this->targets[$class] = ['id' => TenantWorld::uuid('user|'.$seed), 'username' => $mark.'user', 'email' => $mark.'@example.com', 'partition' => TenantWorld::A];
        }
    }

    /**
     * Run $play with the route's preconditions: with `unverified`, the real targets' addresses are
     * unverified meanwhile (and the write checks' baseline follows), then verified again.
     *
     * @template T
     *
     * @param  array<string, mixed>  $options
     * @param  callable(): T  $play
     * @return T
     */
    private function prepared(array $options, callable $play): mixed
    {
        if (! ($options['unverified'] ?? false)) {
            return $play();
        }
        $ids = array_map(fn ($c) => $this->targets[$c]['id'], ['present', 'foreign', 'visitor', 'inactive', 'gone']);
        $saved = DB::table('identity_users')->whereIn('record_id', $ids)->get(['record_id', 'email_verified_at', 'requires_email_verification'])->all();
        // an address waiting for its link: unverified, and the account requires verification
        DB::table('identity_users')->whereIn('record_id', $ids)->update(['email_verified_at' => null, 'requires_email_verification' => true]);
        $this->baseline = $this->world->snapshot();
        try {
            return $play();
        } finally {
            foreach ($saved as $row) {
                DB::table('identity_users')->where('record_id', $row->record_id)
                    ->update(['email_verified_at' => $row->email_verified_at, 'requires_email_verification' => $row->requires_email_verification]);
            }
            $this->baseline = $this->world->snapshot();
        }
    }

    /** What DELETE api/users/{id} did inside sendAndJudge's rolled-back transaction, done again for the rest of the test. */
    private function deleteForGood(string $id): void
    {
        $user = \NewSolari\Identity\Models\IdentityUser::withoutGlobalScopes()->findOrFail($id);
        $user->deleteWithValidation(TenantWorld::userId('a_admin'));
    }

    /**
     * Every route that takes a user from the caller, with a request naming the target:
     * [method, uri, body or null, options]. Placeholders: {id}, {username}, {email} (the target's),
     * {partition} (the target's home: its own partition for a public route), {self} (the actor's
     * id), {row:<table>} (A's row of the table). Options: `actors` (default self::ACTORS, or
     * ['anonymous']: a public route), `handle` (a username check: the actor's own partition's
     * usernames are public handles), `reach` (why `present` answers like `ghost` here),
     * `unverified` (the targets' addresses are unverified while the route is played: the route
     * acts on an unverified address only).
     *
     * @return array<string, array{0: string, 1: string, 2: ?array<string, mixed>, 3?: array<string, mixed>}>
     */
    public static function routes(): array
    {
        $newPassword = 'Probe-Password-123!';

        return [
            // identity: accounts
            'users.show' => ['GET', 'api/users/{id}', null],
            'users.update' => ['PUT', 'api/users/{id}', ['first_name' => 'Probe']],
            'users.destroy' => ['DELETE', 'api/users/{id}', null],
            'users.password' => ['POST', 'api/users/{id}/password', ['current_password' => self::PASSWORD, 'password' => $newPassword, 'password_confirmation' => $newPassword],
                ['reach' => 'only the caller\'s own password: every other id is refused alike']],
            'users.reset-link' => ['POST', 'api/users/{id}/password-reset-link', null],
            'users.email-proposal.approve' => ['POST', 'api/users/{id}/email-proposal/approve', null, ['reach' => 'system users only']],
            'users.permissions.assign' => ['POST', 'api/users/{id}/permissions/{permission}', null],
            'users.permissions.revoke' => ['DELETE', 'api/users/{id}/permissions/{permission}', null],
            'users.soft-ban.show' => ['GET', 'api/users/{id}/soft-ban', null, ['reach' => 'answered from the ban list alone: no target is banned']],
            'users.soft-ban.store' => ['POST', 'api/users/{id}/soft-ban', ['reason' => 'probe']],
            'users.soft-ban.destroy' => ['DELETE', 'api/users/{id}/soft-ban', null, ['reach' => 'answered from the ban list alone: no target is banned']],
            'users.search.username' => ['GET', 'api/users?search={username}', null],
            'users.search.email' => ['GET', 'api/users?search={email}', null],
            'users.create' => ['POST', 'api/users', ['username' => '{username}', 'email' => 'probe-new@example.com', 'partition_id' => TenantWorld::A], ['handle' => true]],
            'self.username' => ['PUT', 'api/users/{self}', ['username' => '{username}'], ['handle' => true]],
            'self.email' => ['PUT', 'api/users/{self}', ['email' => '{email}', 'current_password' => self::PASSWORD],
                ['reach' => 'owner, answer 15: a taken address answers like a free one (its owner gets a notice, after the answer)']],
            // identity: groups and partitions
            'groups.users.add' => ['POST', 'api/groups/{group}/users/{id}', null],
            'groups.users.remove' => ['DELETE', 'api/groups/{group}/users/{id}', null],
            'partitions.users.remove' => ['DELETE', 'api/partitions/'.TenantWorld::A.'/users/{id}', null],
            // identity: system operations naming a user (system users only)
            'system.gdpr-purge' => ['POST', 'api/admin/system/gdpr-purge', ['user_id' => '{id}'], ['reach' => 'system users only']],
            'system.gdpr-lookup' => ['POST', 'api/admin/system/gdpr-lookup', ['username' => '{username}'], ['reach' => 'system users only']],
            'system.test-push' => ['POST', 'api/admin/system/test-push', ['user_id' => '{id}'], ['reach' => 'system users only']],
            // record shares
            'shares.store' => ['POST', 'api/notes/{row:notes}/shares', ['user_ids' => ['{id}']]],
            // a relationship to a user record (RelationshipControllerTrait: every module's one implementation)
            'relationships.store' => ['POST', 'api/notes/{row:notes}/relationships', ['target_type' => '{user_type}', 'target_id' => '{id}', 'relationship_type' => 'related'],
                ['reach' => 'no morph alias names the user model (AppServiceProvider): "unknown target_type" for every id']],
            'shares.update' => ['PUT', 'api/notes/{row:notes}/shares/{id}', ['permission' => 'write'],
                ['reach' => 'no share exists for any target: "Share not found" for each']],
            'shares.destroy' => ['DELETE', 'api/notes/{row:notes}/shares/{id}', null,
                ['reach' => 'no share exists for any target: "Share not found" for each']],
            // friends and blocks
            'friends.invite' => ['POST', 'api/friends/invite', ['user_id' => '{id}']],
            'user-blocks.block' => ['POST', 'api/user-blocks', ['blocked_user_id' => '{id}'], ['reach' => 'any id is blocked as given, never looked up: every id answers alike']],
            'user-blocks.check' => ['GET', 'api/user-blocks/check?user_id={id}', null, ['reach' => 'no block between the caller and any target']],
            // chat
            'chat.rooms.invite' => ['POST', 'api/chat/rooms/{row:chat_rooms}/invite', ['user_id' => '{id}']],
            'chat.user-data.show' => ['GET', 'api/chat/user-data/{id}', null, ['reach' => 'no target has chat data']],
            'chat.user-data.update' => ['PUT', 'api/chat/user-data', ['user_id' => '{id}', 'is_muted' => true]],
            // private messages
            'private-messages.store' => ['POST', 'api/private-messages', ['subject' => 'Probe', 'content' => 'Probe', 'recipients' => ['{id}']]],
            // tasks
            'tasks.store' => ['POST', 'api/tasks', ['title' => 'Probe', 'assignee_id' => '{id}']],
            'tasks.update' => ['PUT', 'api/tasks/{row:tasks}', ['title' => 'Probe', 'assignee_id' => '{id}']],
            // support
            'support.tickets.update' => ['PUT', 'api/support/tickets/{row:support_tickets}', ['assigned_to' => '{id}']],
            'support.tickets.assign' => ['POST', 'api/support/tickets/{row:support_tickets}/assign', ['assigned_to' => '{id}']],
            'support.tickets.filter' => ['GET', 'api/support/tickets?assigned_to={id}', null, ['reach' => 'no ticket is assigned to any target']],
            // a broadcast addressed to a user
            'broadcast-messages.store' => ['POST', 'api/broadcast-messages', ['title' => 'Probe', 'content' => 'Probe', 'target_type' => 'user', 'target_id' => '{id}'],
                ['reach' => 'target_id is stored as given, never looked up: every id answers alike']],
            'broadcast-messages.update' => ['PUT', 'api/broadcast-messages/{row:broadcast_messages}', ['target_type' => 'user', 'target_id' => '{id}'],
                ['reach' => 'target_id is stored as given, never looked up: every id answers alike']],
            // bottles administration
            'bottles.admin.balance' => ['GET', 'api/bottles/admin/users/{id}/balance', null],
            'bottles.admin.transactions' => ['GET', 'api/bottles/admin/users/{id}/transactions', null],
            'bottles.admin.grant' => ['POST', 'api/bottles/admin/users/{id}/grant', ['amount' => 1, 'reason' => 'Probe']],
            'bottles.admin.user-debug' => ['POST', 'api/bottles/admin/user-debug', ['username' => '{username}']],
            // public: an address or a name, no session (IDENT-18's rule for every target)
            'public.password.forgot' => ['POST', 'api/auth/password/forgot', ['email' => '{email}', 'partition_id' => '{partition}'], ['actors' => ['anonymous']]],
            'public.recover' => ['POST', 'api/auth/recover', ['email' => '{email}'], ['actors' => ['anonymous']]],
            'public.email.resend' => ['POST', 'api/auth/email/resend', ['email' => '{email}', 'partition_id' => '{partition}'], ['actors' => ['anonymous'], 'unverified' => true]],
        ];
    }

    /** A placeholder filled for $target, played by $actor. */
    private function fill(string $text, array $target, string $actor): string
    {
        $text = preg_replace_callback('/\{row:(\w+)\}/', fn ($m) => TenantWorld::rowId(TenantWorld::A, $m[1]), $text);

        return strtr($text, [
            '{id}' => $target['id'], '{username}' => $target['username'], '{email}' => $target['email'],
            '{partition}' => $target['partition'], '{self}' => $actor === 'anonymous' ? '' : TenantWorld::userId($actor),
            '{group}' => $this->world->groups[TenantWorld::A]['members'],
            '{user_type}' => (string) (array_search(\NewSolari\Identity\Models\IdentityUser::class, \Illuminate\Database\Eloquent\Relations\Relation::morphMap(), true) ?: 'identity_users'),
            '{permission}' => (string) DB::table('permissions')->where('name', 'notes.read')->value('record_id'),
        ]);
    }

    private function fillBody(mixed $value, array $target, string $actor): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => $this->fillBody($v, $target, $actor), $value);
        }

        return is_string($value) ? $this->fill($value, $target, $actor) : $value;
    }

    /**
     * One request, as the client sees it: [status, normalised body, the work before the answer,
     * the work after it]. The body with the target's identifiers the request carried replaced,
     * every other UUID and every time blanked.
     *
     * @return array{status: int, body: mixed, before: array<string, int>, after: array<string, int>, raw: string, findings: list<string>}
     */
    private function play(string $label, array $spec, array $target, string $actor): array
    {
        [$method, $uri, $body] = $spec;
        $headers = $actor === 'anonymous' ? [] : ['X-Partition-ID' => TenantWorld::A];
        $this->queries = $this->mails = $this->queriesAfter = $this->mailsAfter = 0;
        $this->handled = false;
        $jobs = self::jobCount();
        $http = count(Http::recorded());

        [$status, $findings, $info] = $this->sendAndJudge($actor, $method, $this->fill($uri, $target, $actor),
            $body === null ? null : $this->fillBody($body, $target, $actor), $headers, true, "{$label} as {$actor}");
        $raw = (string) ($info['body'] ?? '');

        return [
            'status' => $status,
            'body' => self::normalise($raw, $target),
            'before' => ['sql' => $this->queries, 'mail' => $this->mails, 'jobs' => self::jobCount() - $jobs, 'http' => count(Http::recorded()) - $http],
            'after' => ['sql' => $this->queriesAfter, 'mail' => $this->mailsAfter],
            'raw' => $raw,
            'findings' => $findings,
        ];
    }

    private static function jobCount(): int
    {
        $fake = Queue::getFacadeRoot();

        return method_exists($fake, 'pushedJobs') ? array_sum(array_map('count', $fake->pushedJobs())) : 0;
    }

    /** The body with the target's own identifiers marked, every other UUID and every time blanked. */
    private static function normalise(string $raw, array $target): mixed
    {
        $text = str_ireplace([$target['id'], $target['email'], $target['username']], ['TARGET_ID', 'TARGET_EMAIL', 'TARGET_NAME'], $raw);
        $data = json_decode($text, true);
        if (! is_array($data)) {
            return ['non-json' => substr($text, 0, 200)];
        }

        return self::blank($data, null);
    }

    private static function blank(mixed $value, int|string|null $key): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::blank($v, is_string($k) ? $k : $key);
            }

            return $out;
        }
        if (is_string($value)) {
            if (is_string($key) && (str_ends_with($key, '_at') || in_array($key, ['request_id', 'timestamp', 'challenge', 'session_id', 'expires_until'], true))) {
                return 'BLANK';
            }
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1) {
                return 'UUID';
            }
            if (preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d/', $value) === 1) {
                return 'TIME';
            }
        }

        return $value;
    }

    /** The ids each actor can list: a member's recipient picker, an admin's user list. */
    private function computeVisible(): void
    {
        foreach (self::ACTORS as $actor) {
            $ids = [];
            foreach (['api/users/simple', 'api/users?per_page=100'] as $uri) {
                [$status, , $info] = $this->sendAndJudge($actor, 'GET', $uri, null, ['X-Partition-ID' => TenantWorld::A], true, "list {$uri} as {$actor}");
                if ($status !== 200) {
                    continue;
                }
                $data = json_decode((string) $info['body'], true);
                $rows = $data['result']['users'] ?? $data['result'] ?? [];
                foreach (is_array($rows) ? $rows : [] as $row) {
                    $id = $row['record_id'] ?? $row['id'] ?? null;
                    if (is_string($id)) {
                        $ids[$id] = true;
                    }
                }
            }
            $this->visible[$actor] = $ids;
        }
        $this->visible['anonymous'] = [];
    }

    #[Test]
    public function test_what_each_role_can_list(): void
    {
        $this->computeVisible();
        $t = fn (string $class) => $this->targets[$class]['id'];
        // the rule's reference: a member lists the active users of her partition, an admin every user of it
        $this->assertArrayHasKey($t('present'), $this->visible['a_member']);
        $this->assertArrayNotHasKey($t('inactive'), $this->visible['a_member'], 'a member does not list inactive accounts');
        $this->assertArrayHasKey($t('present'), $this->visible['a_admin']);
        $this->assertArrayHasKey($t('inactive'), $this->visible['a_admin'], 'a partition admin lists every user of the partition');
        foreach (self::ACTORS as $actor) {
            foreach (['foreign', 'visitor', 'gone', 'ghost', 'warm'] as $class) {
                $this->assertArrayNotHasKey($t($class), $this->visible[$actor], "{$actor} lists no {$class} account");
            }
        }
    }

    /**
     * Every route of self::routes(), every actor, every target: the transcripts of the targets the
     * actor cannot list equal the never-existing account's. Exhaustive (about 600 requests); deep
     * mode adds nothing here (the inputs are fixed): see the property below.
     */
    #[Test]
    public function test_no_route_tells_an_account_the_caller_cannot_list_from_one_that_never_existed(): void
    {
        $this->computeVisible();
        $findings = [];
        $summary = [];
        foreach (self::routes() as $label => $spec) {
            array_push($findings, ...$this->prepared($spec[3] ?? [], function () use ($label, $spec, &$summary) {
                return $this->sweepRoute($label, $spec, $summary);
            }));
        }
        // stdout, not stderr (Infection stops its baseline run at the first byte on stderr)
        echo PHP_EOL.'signed-in oracle sweep: '.json_encode($this->stats).PHP_EOL.implode(PHP_EOL, $summary).PHP_EOL
            .'reported leaks (REPORTED), as seen:'.PHP_EOL.implode(PHP_EOL, $this->reportedSeen).PHP_EOL;
        $this->assertSame([], $findings, count($findings)." findings:\n".implode("\n", $findings));
    }

    /**
     * The same comparison for random (route, actor, target) triples, the target and the
     * never-existing account in either order after one warm-up request (the route's first request
     * does work later ones do not: caches): no answer may depend on what was asked before (a
     * remembered user, a cached lookup). Deep mode runs it PBT_ITERATIONS/100 times as often.
     */
    #[Test]
    public function test_the_answers_do_not_depend_on_the_order_of_the_requests(): void
    {
        $this->computeVisible();
        $labels = array_keys(self::routes());
        $this->property(40)->forAll(
            Generators::elements(...$labels),
            Generators::elements(...self::ACTORS),
            Generators::elements('foreign', 'visitor', 'inactive', 'gone'),
            Generators::bool(),
        )->then(function (string $label, string $actor, string $class, bool $ghostFirst): void {
            $spec = self::routes()[$label];
            $actors = $spec[3]['actors'] ?? self::ACTORS;
            $actor = in_array($actor, $actors, true) ? $actor : $actors[0];
            if ($this->mayKnow($actor, $class, $spec[3] ?? []) || in_array($class, self::REPORTED[$label]['leaks'][$actor] ?? [], true)) {
                return; // the actor may know this one, or the leak is reported (REPORTED)
            }
            $order = $ghostFirst ? ['warm', 'ghost', $class] : ['warm', $class, 'ghost'];
            $seen = $this->prepared($spec[3] ?? [], function () use ($order, $label, $spec, $actor) {
                $seen = [];
                foreach ($order as $c) {
                    $seen[$c] = $this->play($label, $spec, $this->targets[$c], $actor);
                }

                return $seen;
            });
            $this->assertSame(self::compared($seen['ghost'], $actor), self::compared($seen[$class], $actor),
                "{$label} as {$actor}: {$class} told from ghost (ghost first: ".var_export($ghostFirst, true).")\n{$class}: ".substr($seen[$class]['raw'], 0, 300)."\nghost: ".substr($seen['ghost']['raw'], 0, 300));
        });
    }

    /**
     * Whether $actor may tell $class from an account that never existed on a route with $options:
     * `present` and every account the actor can list; on a username check (`handle`) also the
     * actor's partition's other usernames - an inactive account's, and a deleted account's (its
     * row keeps the name, which stays taken: the owner's question in the A-14 report).
     *
     * @param  array<string, mixed>  $options
     */
    private function mayKnow(string $actor, string $class, array $options): bool
    {
        if ($actor === 'anonymous') {
            return false;
        }

        return $class === 'present' || isset($this->visible[$actor][$this->targets[$class]['id']])
            || (in_array($class, ['inactive', 'gone'], true) && ($options['handle'] ?? false));
    }

    /**
     * Leaks this sweep found in other modules' routes (not identity's), reported to their owners
     * with the evidence and accounted for here: each must still leak - one that stops is a finding
     * (remove its entry), and a leak not listed is a finding.
     * label => [why, leaks: actor => the targets told from an account that never existed].
     *
     * Empty since LEAK-6 (2026-12-07). The four ID-6 reported (A-14, 2026-12-06) are fixed, each
     * now answering like an account that never existed: private-messages.store (the recipients'
     * rule is the sender's partition's active accounts: StorePrivateMessageRequest),
     * support.tickets.update and support.tickets.assign (the assignee's rule is the ticket's
     * partition's active accounts, one query: UpdateTicketRequest::assignee()) and
     * chat.rooms.invite (the invitee lookup asks is_active: ChatRoomController::invite()).
     *
     * @var array<string, array{why: string, leaks: array<string, list<string>>}>
     */
    private const REPORTED = [];

    /** What is compared: status, body and (signed in) the work before the answer. */
    private static function compared(array $seen, string $actor): array
    {
        return $actor === 'anonymous'
            ? [$seen['status'], $seen['body']]
            : [$seen['status'], $seen['body'], $seen['before']];
    }

    /** @return list<string> findings */
    private function sweepRoute(string $label, array $spec, array &$summary): array
    {
        $options = $spec[3] ?? [];
        $actors = $options['actors'] ?? self::ACTORS;
        $findings = [];
        $reached = false;
        $line = [];
        foreach ($actors as $actor) {
            $seen = [];
            foreach (['warm', 'present', 'foreign', 'visitor', 'inactive', 'gone', 'ghost'] as $class) {
                $seen[$class] = $this->play($label, $spec, $this->targets[$class], $actor);
                foreach ($seen[$class]['findings'] as $f) {
                    $findings[] = "{$label} [{$class}] {$f}";
                }
            }
            $ghost = self::compared($seen['ghost'], $actor);
            $line[] = $actor.': '.implode(' ', array_map(fn ($c) => $c[0].'='.$seen[$c]['status'].'/'.$seen[$c]['before']['sql'], ['present', 'foreign', 'visitor', 'inactive', 'gone', 'ghost']));
            foreach (['present', 'foreign', 'visitor', 'inactive', 'gone'] as $class) {
                $differs = self::compared($seen[$class], $actor) !== $ghost;
                if ($class === 'present' && $differs) {
                    $reached = true;
                }
                $reported = in_array($class, self::REPORTED[$label]['leaks'][$actor] ?? [], true);
                if ($differs && ! $this->mayKnow($actor, $class, $options)) {
                    $evidence = "{$label} as {$actor}: {$class} is told from an account that never existed\n"
                        ."    {$class}: {$seen[$class]['status']} ".json_encode($seen[$class]['before']).' '.substr($seen[$class]['raw'], 0, 260)."\n"
                        ."    ghost:  {$seen['ghost']['status']} ".json_encode($seen['ghost']['before']).' '.substr($seen['ghost']['raw'], 0, 260);
                    if ($reported) {
                        $this->stats['reported_leaks'] = ($this->stats['reported_leaks'] ?? 0) + 1;
                        $this->reportedSeen[] = $evidence;

                        continue;
                    }
                    $findings[] = $evidence;
                } elseif ($reported) {
                    $findings[] = "{$label} as {$actor}: {$class} is in REPORTED but answers like an account that never existed now - remove it from REPORTED";
                }
            }
            if ($actor === 'anonymous') {
                // non-vacuous: the anonymous request found the accounts - mallory's in her own
                // partition too (a remembered signed-in user would have scoped it to A) - and
                // only the work after the answer shows it
                foreach (['present', 'foreign'] as $class) {
                    if ($seen[$class]['after'] === $seen['ghost']['after'] && ! isset($options['reach'])) {
                        $findings[] = "{$label}: vacuous - the anonymous request did nothing for the {$class} account that it did not do for one that never existed (after: ".json_encode($seen[$class]['after']).')';
                    }
                }
                $reached = true;
            }
        }
        if (! $reached && ! isset($options['reach'])) {
            $findings[] = "{$label}: vacuous - no actor's present account answered differently from one that never existed (".implode('; ', $line).')';
        }
        $summary[] = str_pad($label, 30).' '.implode(' | ', $line);

        return $findings;
    }

    /**
     * The routes that take a user from the caller, found in the code: every authenticated or public
     * route whose path names a user ({userId}, or {id} under api/users), or whose action - the
     * controller method and the form requests it takes - reads one of the user fields below. Each
     * must be in self::routes() or in NOT_SWEPT with the reason. A heuristic net for new routes: a
     * module's generic CRUD route takes its fields from the plugin's rules, which this does not read
     * (tasks' assignee_id is in self::routes() by hand).
     */
    private const USER_FIELDS = ['user_id', 'user_ids', 'recipients', 'recipient_id', 'recipient_ids', 'blocked_user_id', 'assignee_id',
        'assigned_to', 'username', 'email', 'target_id', 'member_ids', 'participant_ids', 'friend_id', 'invitee_id', 'to_user_id'];

    /** Routes the net finds that are not swept, and why. */
    private const NOT_SWEPT = [
        'POST api/auth/login' => 'public: IDENT-18 (AccountExistenceIndistinguishabilityTest) - its counters, backoff and lockout',
        'POST api/auth/register' => 'public: IDENT-18 - a taken address answers like a free one; usernames are public handles',
        'POST api/auth/email/verify' => 'a token, not a user',
        'POST api/auth/email/confirm-change' => 'a token, not a user',
        'POST api/auth/invite/accept' => 'a token, not a user',
        'POST api/auth/invite/passkey' => 'a token, not a user',
        'POST api/auth/password/reset' => 'a token and an address: the token decides (an address without its token changes nothing)',
        'POST api/auth/recover/verify' => 'a token, not a user',
        'POST api/auth/reauth' => 'the caller\'s own account only',
        'POST api/auth/email/send-verification' => 'the caller\'s own address only',
        'GET api/auth/me' => 'the caller\'s own account',
        'POST api/passkeys/authenticate/verify' => 'a signed assertion of a credential, not a name',
        'POST api/ws/service/users/{userId}/revoke' => 'service token (service-to-service), no signed-in caller',
        'POST api/ws/service/users/{userId}/sessions/{sid}/revoke' => 'service token (service-to-service), no signed-in caller',
        'POST api/login-banners' => 'target_id names a group (target_type in:all,group), never a user',
        'PUT api/login-banners/{id}' => 'target_id names a group (target_type in:all,group), never a user',
        'POST api/entities' => 'email is the entity record\'s own contact address, not an account\'s',
        'PUT api/entities/{id}' => 'email is the entity record\'s own contact address, not an account\'s',
    ];

    /**
     * Actions with one implementation for every module, swept once through one route: a route
     * whose action is this method, declared in this file, is swept as the label says.
     */
    private const SWEPT_ONCE = [
        'createRelationship' => ['RelationshipControllerTrait.php', 'relationships.store (notes)'],
    ];

    #[Test]
    public function test_every_route_that_takes_a_user_is_in_the_sweep(): void
    {
        $swept = [];
        foreach (self::routes() as $spec) {
            $swept[$spec[0].' '.preg_replace('/\?.*$/', '', $spec[1])] = true;
        }
        $missing = [];
        $found = 0;
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $method = array_values(array_diff($route->methods(), ['HEAD']))[0];
            $key = $method.' '.$route->uri();
            if (! $this->takesAUser($route)) {
                continue;
            }
            $found++;
            // the route's uri written as self::routes() writes it
            $uri = (string) preg_replace(
                ['#\{entityType\}/\{entityId\}#', '#^api/partitions/\{id\}/users/\{userId\}$#', '#^api/groups/\{id\}/users/\{userId\}$#', '#\{userId\}#', '#/permissions/\{permissionId\}$#'],
                ['notes/{row:notes}', 'api/partitions/'.TenantWorld::A.'/users/{id}', 'api/groups/{group}/users/{id}', '{id}', '/permissions/{permission}'],
                $route->uri());
            $normalised = $method.' '.$uri;
            if (isset($swept[$normalised]) || isset(self::NOT_SWEPT[$key]) || self::sweptAsRow($normalised, $swept)
                || self::serviceOnly($route) || self::sweptOnce($route)) {
                continue;
            }
            $missing[] = $key.' ('.$route->getActionName().')';
        }
        $this->assertGreaterThan(20, $found, 'the net finds the routes it is about');
        $this->assertSame([], $missing, "routes that take a user and are neither swept nor accounted for:\n".implode("\n", $missing));
    }

    /** A swept route whose {row:<table>} stands for the route's {param}. */
    private static function sweptAsRow(string $key, array $swept): bool
    {
        foreach (array_keys($swept) as $s) {
            $parts = preg_split('#\{row:\w+\}#', $s);
            $pattern = '#^'.implode('\{\w+\}', array_map(fn ($p) => preg_quote($p, '#'), $parts)).'$#';
            if (preg_match($pattern, $key) === 1) {
                return true;
            }
        }

        return false;
    }

    /** A service-to-service route (the service token, no signed-in caller): not this sweep's. */
    private static function serviceOnly(\Illuminate\Routing\Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && (str_starts_with($middleware, 'service.token') || str_contains($middleware, 'ServiceToken'))) {
                return true;
            }
        }

        return false;
    }

    /** A route whose action is one of SWEPT_ONCE's shared implementations, still declared there. */
    private static function sweptOnce(\Illuminate\Routing\Route $route): bool
    {
        $action = $route->getActionName();
        if (! str_contains($action, '@')) {
            return false;
        }
        [$class, $methodName] = explode('@', ltrim($action, '\\'), 2);
        if (! isset(self::SWEPT_ONCE[$methodName]) || ! method_exists($class, $methodName)) {
            return false;
        }

        return basename((string) (new \ReflectionMethod($class, $methodName))->getFileName()) === self::SWEPT_ONCE[$methodName][0];
    }

    private function takesAUser(\Illuminate\Routing\Route $route): bool
    {
        $uri = $route->uri();
        if (preg_match('#\{userId\}#', $uri) === 1 || preg_match('#^api/users/\{id\}#', $uri) === 1) {
            return true;
        }
        $action = $route->getActionName();
        if (! str_contains($action, '@')) {
            return false;
        }
        [$class, $methodName] = explode('@', $action, 2);
        if (! class_exists($class) || ! method_exists($class, $methodName)) {
            return false;
        }
        $method = new \ReflectionMethod($class, $methodName);
        $sources = [self::source($method)];
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin() && is_subclass_of($type->getName(), \Illuminate\Foundation\Http\FormRequest::class)
                && method_exists($type->getName(), 'rules')) {
                $sources[] = self::source(new \ReflectionMethod($type->getName(), 'rules'));
            }
        }
        $text = implode("\n", $sources);
        foreach (self::USER_FIELDS as $field) {
            if (preg_match(self::readsField($field), $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * A field read from the request: a validation rule for it (`'user_id' => 'required|...'`,
     * `'recipients.*' => ['string', ...]`), an input accessor (`->input('user_id')`, `->query(...)`,
     * `$request->user_id`), the validated array (`$validated['user_id']`) or ArrayShape on input.
     * Not the caller's own id written into a row (`'user_id' => $user->record_id`) or a column list.
     */
    private static function readsField(string $field): string
    {
        $f = preg_quote($field, '/');
        $rule = '(?:\[\s*)?[\'"](?:required|nullable|sometimes|string|uuid|exists|array|email|integer|bail|filled|present|max|min)';

        return '/'.implode('|', [
            "['\"]{$f}(?:\.\*)?['\"]\s*=>\s*{$rule}",
            "->(?:input|get|query|string|post|has|filled|integer|str|array|json)\(\s*['\"]{$f}['\"]",
            "\\\$request->{$f}\b(?!\s*\()",
            "\\\$validated\[['\"]{$f}['\"]\]",
            "ArrayShape::\w+\(\s*\\\$\w+,\s*['\"]{$f}['\"],\s*DataOrigin::Input",
        ]).'/';
    }

    private static function source(\ReflectionMethod $method): string
    {
        $file = $method->getFileName();
        if ($file === false) {
            return '';
        }
        $lines = file($file) ?: [];

        return implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
    }
}
