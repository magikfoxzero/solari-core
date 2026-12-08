<?php

namespace NewSolari\Core\Tests\Property\Support\Crud;

require_once __DIR__.'/CrudRandom.php';
require_once __DIR__.'/CrudField.php';
require_once __DIR__.'/CrudSpec.php';
require_once __DIR__.'/CrudReference.php';
require_once __DIR__.'/CrudMismatch.php';
require_once __DIR__.'/../PropertyIterationsRollBack.php';

use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use NewSolari\Core\Tests\Property\Support\PropertyIterationsRollBack;

/**
 * The generic model-based CRUD harness for MiniAppBase modules (verification/PLAN.md section 5).
 *
 * Generated sequences of create, read, update, delete, restore, list, search and export, sent
 * through the module service's HTTP kernel the way production authenticates (an RS256 JWT through
 * core's AuthenticationMiddleware, never the test-only X-Test-User-Id), by five actors over two
 * partitions: A's owner, member and partition admin, B's member, and a system user (home A) who
 * works in A or selects B. After every step the response (status, record, list, search hits,
 * export rows) and the module's whole table are compared with CrudReference, an in-memory model of
 * the documented rules:
 *
 *  - a create stores exactly the accepted fields (defaults for the rest) in the working partition,
 *    owned by the caller; a refused body (field rules, null on a required field, a rule over
 *    several fields, a value taken in the partition) is a 422 and writes nothing;
 *  - an update changes exactly the fields sent: null clears a nullable field, a refused body
 *    changes nothing; partition_id, created_by, record_id, deleted and other server-owned keys in a
 *    body are ignored on create and update;
 *  - read / write / delete by id: 404 for no live record in the working partition (another
 *    partition's, a deleted one, an unknown id), 403 for a record of it one may not read / change;
 *  - list, search and export show exactly the live records of the working partition one may read
 *    (search: those whose search fields contain the term, ASCII case-insensitive, LIKE wildcards
 *    taken literally), with the stored values; list filters on the privacy flag, enum columns, ->filter()
 *    fields, `exclude_meta_app`, core's column rule where the spec opts in; unknown ones are ignored;
 *  - a deleted record stays in the table (deleted = 1, deleted_by = the caller), invisible
 *    everywhere, and a restore (the model's restore(): no HTTP route restores a mini-app record)
 *    brings it back unchanged;
 *  - no step answers 5xx.
 *
 * Sequences are decoded from one integer seed each (Eris is not a dependency of most module
 * services, and generated structures shrink badly as tuples: README). The run's seeds follow
 * PropertyTestCase's rules: PBT_SEED / ERIS_SEED (or 'random'), default 20261129; PBT_ITERATIONS
 * scales the number of sequences (deep mode). A failing sequence is shrunk (bounded: steps removed
 * in halves then one by one, then body keys removed; at most PBT_SHRINK_SECONDS, default 60, and
 * 400 replays) and reported as the steps that still fail, with what the model expected.
 *
 * Each sequence runs in a savepoint rolled back after it (PropertyIterationsRollBack), over the
 * world set up once per test: the two partitions, the actors, and four records made through the
 * API (A's owner: private, A's member: public, B's member: one of each).
 */
abstract class CrudPropertyTestCase extends \Tests\TestCase
{
    use PropertyIterationsRollBack;
    use RefreshDatabase;

    public const DEFAULT_SEED = 20261129;

    public const STANDARD_ITERATIONS = 100;

    public const PA = 'crud-partition-a';

    public const PB = 'crud-partition-b';

    /** The longest search term the routes take (ApiConstants::SEARCH_TERM_MAX_LENGTH). */
    public const SEARCH_MAX = 1000;

    abstract protected function crudSpec(): CrudSpec;

    protected CrudSpec $spec;

    private CrudReference $base;

    private bool $mysql = false;

    /** Whether this database takes '\' as LIKE's escape (MySQL does; SQLite has no default one). */
    private bool $likeEscapes = false;

    private bool $hasDeletedBy = false;

    private string $privateKey = '';

    /** @var array<string, string> */
    private array $tokens = [];

    /** @var array<string, array{id: string, home: string, system: bool, admin_of: list<string>}> */
    private array $actors = [];

    /** @var list<string> */
    private array $logged = [];

    private bool $listening = false;

    private int $requests = 0;

    /** @var array<string, int> outcome counts ("update 422") over the run */
    private array $reached = [];

    /** The actor and the model of the step that runs (CrudSpec::$view, $itemCheck). */
    private string $viewer = '';

    private ?CrudReference $current = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spec = $this->crudSpec();
        $this->mysql = DB::connection()->getDriverName() === 'mysql';
        $probe = DB::selectOne("SELECT CASE WHEN 'a_' LIKE 'a\\_' THEN 1 ELSE 0 END AS m");
        $this->likeEscapes = (int) ($probe->m ?? 0) === 1;
        $this->hasDeletedBy = Schema::hasColumn($this->spec->table, 'deleted_by');
        $names = array_map(fn (CrudField $f) => $f->name, $this->spec->fields);
        if ($this->spec->privacyField !== null) {
            $this->assertContains($this->spec->privacyField, $names, "{$this->spec->module}: the spec has no {$this->spec->privacyField} field");
        }
        $this->assertSame([], array_diff($this->spec->operations, CrudSpec::OPERATIONS), "{$this->spec->module}: unknown operations in the spec");
        foreach ($this->spec->fields as $f) {
            // a field that is no column would be compared with nothing
            $this->assertTrue(Schema::hasColumn($this->spec->table, $f->name), "{$this->spec->module}: the spec's field {$f->name} is not a column of {$this->spec->table}");
        }

        // tokens checked against a key made for this test (monorepo mode: the local public key)
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        $this->privateKey = $privateKey;
        $publicKeyPath = (string) tempnam(sys_get_temp_dir(), 'crud-oidc-');
        file_put_contents($publicKeyPath, openssl_pkey_get_details($key)['key']);
        config([
            'services.identity.endpoint' => null,
            'jwt.oidc.public_key_path' => $publicKeyPath,
            'jwt.oidc.issuer' => 'https://auth.test.local',
            // the service's .env may list words; generated text is judged by the CRUD rules only
            'security.naughty_words_list' => '',
            'services.anthropic.api_key' => null,
        ]);
        // nothing leaves the test; queued work is queued, not run (as after a response in production)
        Http::preventStrayRequests();
        if ($this->spec->upstream !== null) {
            // the spec's fake upstream first (CrudSpec::$upstream), then the catch-all
            Http::fake([...($this->spec->upstream)(), '*' => Http::response(['value' => false, 'result' => 'crud: upstream unavailable'], 503)]);
        } else {
            Http::fake(fn () => Http::response(['value' => false, 'result' => 'crud: upstream unavailable'], 503));
        }
        Queue::fake();
        Event::listen(\Illuminate\Log\Events\MessageLogged::class, function ($event) {
            if ($this->listening && in_array($event->level, ['error', 'critical', 'alert', 'emergency'], true)) {
                $context = $event->context;
                unset($context['trace'], $context['exception_trace']);
                $this->logged[] = $event->message.' '.substr((string) json_encode($context, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 600);
            }
        });

        $this->buildWorld();
        if ($this->spec->world !== null) {
            ($this->spec->world)($this, $this->actors);
        }
        $this->base = new CrudReference($this->spec, $this->actors, $this->mysql);
        $this->seedRecords();
    }

    // ================================================================ world

    private function buildWorld(): void
    {
        $partition = \NewSolari\Core\Support\IdentityModels::partition();
        $partition::create(['record_id' => self::PA, 'name' => 'CRUD harness A', 'is_active' => true]);
        $partition::create(['record_id' => self::PB, 'name' => 'CRUD harness B', 'is_active' => true]);

        $this->actors = [
            'a_owner' => ['id' => 'crud-user-a-owner', 'home' => self::PA, 'system' => false, 'admin_of' => []],
            'a_member' => ['id' => 'crud-user-a-member', 'home' => self::PA, 'system' => false, 'admin_of' => []],
            'a_admin' => ['id' => 'crud-user-a-admin', 'home' => self::PA, 'system' => false, 'admin_of' => [self::PA]],
            'b_member' => ['id' => 'crud-user-b-member', 'home' => self::PB, 'system' => false, 'admin_of' => []],
            'sys' => ['id' => 'crud-user-system', 'home' => self::PA, 'system' => true, 'admin_of' => []],
        ];
        $userModel = \NewSolari\Core\Support\IdentityModels::user();
        foreach ($this->actors as $name => $a) {
            $user = $userModel::create([
                'record_id' => $a['id'], 'partition_id' => $a['home'], 'username' => 'crud_'.$name,
                'email' => 'crud_'.$name.'@example.com', 'password_hash' => 'unused', 'is_active' => true,
            ]);
            $user->partitions()->attach($a['home']);
            if ($a['system']) {
                $user->setSystemUser(true);
            }
        }

        // the module's permissions, per partition, through a members group; partitions.admin through
        // an admins group of A
        $groupModel = \NewSolari\Identity\Models\Group::class;
        $permissionModel = \NewSolari\Identity\Models\Permission::class;
        // (an actor with withheld actions, CrudSpec::$withheld, is in a group of its own with the rest)
        foreach ([self::PA => ['a_owner', 'a_member', 'a_admin'], self::PB => ['b_member']] as $pid => $members) {
            $permissions = [];
            foreach (['create', 'read', 'update', 'delete', 'export', 'manage'] as $action) {
                $permissions[$action] = $permissionModel::create([
                    'record_id' => "crud-perm-{$pid}-{$action}", 'name' => $this->spec->permissionPrefix.'.'.$action,
                    'permission_type' => ucfirst($action), 'entity_type' => $this->spec->module, 'partition_id' => $pid,
                ])->record_id;
            }
            $groups = [];
            foreach ($members as $member) {
                $withheld = $this->spec->withheld[$member] ?? [];
                $key = $withheld === [] ? 'members' : $member;
                if (! isset($groups[$key])) {
                    $groups[$key] = $groupModel::create(['record_id' => "crud-group-{$pid}".($key === 'members' ? '' : "-{$key}"),
                        'name' => 'CRUD '.$key, 'partition_id' => $pid, 'is_active' => true]);
                    foreach ($permissions as $action => $permissionId) {
                        if (! in_array($action, $withheld, true)) {
                            $groups[$key]->assignPermission($permissionId);
                        }
                    }
                }
                $groups[$key]->addUser($this->actors[$member]['id']);
            }
        }
        $admins = $groupModel::create(['record_id' => 'crud-group-admins', 'name' => 'CRUD admins', 'partition_id' => self::PA, 'is_active' => true]);
        $adminPermission = $permissionModel::create([
            'record_id' => 'crud-perm-partitions-admin', 'name' => 'partitions.admin', 'permission_type' => 'Admin',
            'entity_type' => 'Partition', 'partition_id' => self::PA,
        ]);
        $admins->assignPermission($adminPermission->record_id);
        $admins->addUser($this->actors['a_admin']['id']);
    }

    /**
     * The seed records through the API (CrudSpec::$seedPlan; by default A's owner private, A's
     * member public, B's member one of each).
     */
    private function seedRecords(): void
    {
        // a word of its own in each seed's text fields, so a search can match one record alone
        $tokens = ['qoph', 'resh', 'shin', 'tav', 'aleph', 'beth'];
        foreach ($this->spec->seedPlan as $i => [$actor, $public, $seedHeader]) {
            $header = match ($seedHeader) { 'A' => self::PA, 'B' => self::PB, default => null };
            $body = $this->spec->seedBody;
            foreach ($this->spec->fields as $f) {
                if (isset($body[$f->name]) && is_string($body[$f->name])
                    && in_array($f->kind, [CrudField::STRING, CrudField::TEXT, CrudField::RICH], true)
                    && ($f->max === null || mb_strlen($body[$f->name]) + 5 <= $f->max)) {
                    $body[$f->name] .= ' '.$tokens[$i];
                }
            }
            if ($this->spec->privacyField !== null) {
                $body[$this->spec->privacyField] = $public;
            }
            $outcomes = [];
            foreach ($body as $k => $v) {
                $outcomes[$k] = ['ok', $v];
            }
            $partition = $this->base->workingPartition($actor, $header);
            $eval = $this->base->evaluate('create', $outcomes, null, $partition, null, $this->actors[$actor]['id']);
            $this->assertTrue($eval['ok'], 'the spec\'s seed body is not valid by its own rules: '.implode('; ', $eval['reasons']));
            $plan = null;
            if ($this->spec->bodyExtra !== null) {
                [$extra, $why, $plan] = ($this->spec->bodyExtra)(null, $this->base, $actor, $partition, 'create');
                $this->assertSame([], $why, "the spec's seed keys for {$actor} are refused by its own rules");
                $body = $extra + $body;
            }
            [$status, $json, $text] = $this->send($actor, $header, 'POST', $this->spec->basePath, $body);
            $item = $this->itemOf($json, 'create');
            $this->assertSame($this->spec->createStatus, $status, "seed create as {$actor} answered {$status}: ".substr($text, 0, 800));
            $this->assertIsArray($item, 'seed create: no result.'.$this->spec->itemKey.': '.substr($text, 0, 800));
            $id = (string) $item['record_id'];
            $this->base->records[$id] = [
                'partition' => $partition, 'owner' => $this->actors[$actor]['id'],
                'updated_by' => $this->spec->updatedByOnCreate ? $this->actors[$actor]['id'] : null,
                'fields' => $this->fillAssigned($eval['values'], $item, $this->base, $partition, "seed {$i}"), 'deleted' => false, 'deleted_by' => null,
            ];
            $this->base->order[] = $id;
            if ($this->spec->created !== null) {
                $this->base->records[$id] = ($this->spec->created)($this->base, $actor, $this->base->records[$id], $plan);
            }
        }
        $this->base->outcomes = [];
    }

    // ================================================================ the property

    /**
     * Run $normal sequences (scaled in deep mode); fail with the shrunk counterexample. Every
     * outcome in $mustReach (e.g. "update 403") must occur at least once in the run, so the
     * generator is shown to reach the refusals it is meant to test.
     *
     * @param  list<string>  $mustReach
     */
    protected function runCrudProperty(int $normal, array $mustReach = self::MUST_REACH): void
    {
        $seed = self::masterSeed();
        $count = self::iterations($normal);
        $master = new CrudRandom($seed);
        $steps = 0;
        $this->reached = [];
        // an accepted create's own status (CrudSpec::$createStatus: an import's 202)
        $mustReach = array_map(fn (string $o) => $o === 'create 201' ? 'create '.$this->spec->createStatus : $o, $mustReach);
        if ($this->spec->forbiddenStatus !== 403) { // the module answers no 403 (it hides the record)
            $mustReach = array_values(array_filter($mustReach, fn (string $o) => ! str_ends_with($o, ' 403')));
        }
        // outcomes of operations the module does not offer, and those its spec names unreachable
        $needs = ['restore' => 'delete', 'cross-partition 404' => null, 'null cleared' => 'update', 'list hit' => 'list',
            'search hit' => 'search', 'search miss' => 'search'];
        $mustReach = array_values(array_filter($mustReach, function (string $o) use ($needs): bool {
            if (in_array($o, $this->spec->unreachable, true)) {
                return false;
            }
            $op = array_key_exists($o, $needs) ? $needs[$o] : explode(' ', $o)[0];
            if ($op !== null && ! in_array($op, CrudSpec::OPERATIONS, true)) {
                return true; // a spec's own outcome (an action's, a view's, a hook's): its caller asked for it
            }
            if ($o === 'cross-partition 404') {
                return $this->spec->offers('show') || $this->spec->offers('update') || $this->spec->offers('delete');
            }

            return $op === null || ($this->spec->offers($op) && ($o !== 'restore' || $this->spec->offers('restore')));
        }));
        if ($this->spec->forbiddenReadStatus !== null && $this->spec->forbiddenReadStatus !== 403) {
            $mustReach = array_values(array_filter($mustReach, fn (string $o) => $o !== 'show 403'));
        }
        // a unique field's refusal must be reached too (CRUD-2: decodeBody() copies taken values)
        if (array_filter($this->spec->fields, fn (CrudField $f) => $f->uniqueInPartition) !== [] && ! in_array('unique taken', $this->spec->unreachable, true)) {
            $mustReach[] = 'unique taken';
        }
        // the spec's fixed sequences first (CrudSpec::$fixedSequences)
        foreach ($this->spec->fixedSequences as $j => $commands) {
            foreach ($commands as $c) {
                $this->reached['steps '.$c['op']] = ($this->reached['steps '.$c['op']] ?? 0) + 1;
            }
            $result = $this->runCase($commands, true);
            $steps += count($commands);
            if ($result['failure'] !== null) {
                $this->fail("(the spec's fixed sequence {$j}) ".$this->report($seed, 0, -1 - $j, $commands, $result));
            }
        }
        // at least $count sequences; then on (up to 4x) while a required outcome is still unreached,
        // so a seed that happens to miss a rare outcome (a member reading another's private record)
        // does not pass for the wrong reason or fail for no reason
        for ($i = 0; $i < $count || ($i < 4 * $count && array_diff($mustReach, array_keys($this->reached)) !== []); $i++) {
            $caseSeed = $master->seed();
            $commands = $this->decode($caseSeed);
            foreach ($commands as $c) {
                $this->reached['steps '.$c['op']] = ($this->reached['steps '.$c['op']] ?? 0) + 1;
            }
            $result = $this->runCase($commands, true);
            $steps += count($commands);
            if ($result['failure'] !== null) {
                $this->fail($this->report($seed, $caseSeed, $i, $commands, $result));
            }
        }
        $missing = array_values(array_filter($mustReach, fn (string $o) => ! isset($this->reached[$o])));
        $this->assertSame([], $missing, "{$this->spec->module}: the generated sequences never reached these outcomes, so the property did not test them (seed {$seed}, {$i} sequences): ".implode(', ', $missing)
            ."\nreached: ".json_encode($this->reached));
        $this->addToAssertionCount($steps);
    }

    /** Outcomes every module's run must reach. */
    public const MUST_REACH = [
        'create 201', 'create 422', 'show 200', 'show 403', 'show 404', 'update 200', 'update 422',
        'update 403', 'update 404', 'delete 200', 'delete 404', 'restore', 'list 200', 'search 200',
        'export 200', 'cross-partition 404', 'null cleared', 'list hit', 'search hit', 'search miss',
    ];

    protected static function masterSeed(): int
    {
        $seed = getenv('ERIS_SEED') ?: getenv('PBT_SEED') ?: self::DEFAULT_SEED;
        if ($seed === 'random') {
            $seed = (int) (microtime(true) * 1000000);
        }

        return abs((int) $seed);
    }

    protected static function iterations(int $normal): int
    {
        $deep = (int) (getenv('PBT_ITERATIONS') ?: 0);

        return $deep <= 0 ? $normal : max($normal, (int) ceil($normal * $deep / self::STANDARD_ITERATIONS));
    }

    // ================================================================ generation

    /**
     * One command sequence from one seed. Commands name records by slot (the n-th record of the
     * sequence's model, modulo their number), so removing an earlier step while shrinking keeps
     * every later one meaningful.
     *
     * @return list<array<string, mixed>>
     */
    private function decode(int $caseSeed): array
    {
        $r = new CrudRandom($caseSeed);
        $length = $r->int(1, $this->spec->maxSteps);
        $commands = [];
        // the weights of the operations the module offers (restore needs a delete to undo)
        $weights = [];
        foreach (['create' => 23, 'show' => 11, 'update' => 24, 'delete' => 9, 'restore' => 6, 'list' => 10, 'search' => 11, 'export' => 6] as $op => $w) {
            $weights[$op] = $this->spec->offers($op) && ($op !== 'restore' || $this->spec->offers('delete')) ? $w : 0;
        }
        // a spec's own routes and lists (CrudSpec::$actions, $views; weight 0, last, without them:
        // every other spec decodes the same sequences)
        $weights['action'] = $this->spec->actions !== [] ? 10 : 0;
        $weights['view'] = $this->spec->views !== [] ? 8 : 0;
        // and its own steps (CrudSpec::$requests; weight 0 without them, as above)
        $weights['request'] = $this->spec->requests !== [] ? 16 : 0;
        for ($k = 0; $k < $length; $k++) {
            $first = $k === 0 && $r->chance(0.6); // (drawn for every module: the same seeds decode alike)
            $op = $first && $this->spec->offers('create') ? 'create' : $r->weighted($weights);
            $commands[] = $this->decodeCommand($op, $r);
        }

        return $commands;
    }

    /** @return array<string, mixed> */
    private function decodeCommand(string $op, CrudRandom $r): array
    {
        $actor = $r->weighted(['a_owner' => 30, 'a_member' => 18, 'a_admin' => 14, 'b_member' => 16, 'sys' => 22]);
        $header = $actor === 'sys' ? $r->pick([null, 'A', 'B', 'B']) : ($r->chance(0.25) ? 'own' : null);
        $cmd = ['op' => $op, 'actor' => $actor, 'header' => $header];
        $target = $r->chance(0.88) ? ['slot', $r->int(0, 999)] : ['unknown', self::uuid($r)];
        switch ($op) {
            case 'create':
            case 'update':
                [$cmd['body'], $cmd['outcomes']] = $this->decodeBody($op, $r);
                $cmd['inject'] = $r->chance(0.3) ? $this->decodeInjection($r) : [];
                // a system user passes the middleware's partition_id check: only the plugin keeps
                // its body from naming (create) or moving to (update) another partition
                if ($actor === 'sys' && $r->chance(0.35)) {
                    $cmd['inject'][] = ['partition_id', 'other'];
                }
                if ($op === 'update') {
                    $cmd['target'] = $target;
                }
                if ($this->spec->bodyExtra !== null) { // (drawn only for such a spec: the others decode alike)
                    $cmd['extraSeed'] = $r->seed();
                }
                break;
            case 'action':
                $cmd['action'] = $r->pick(array_keys($this->spec->actions));
                $cmd['target'] = $target;
                break;
            case 'view':
                $cmd['view'] = $r->pick(array_keys($this->spec->views));
                break;
            case 'request':
                $cmd['request'] = $r->weighted(array_map(fn (array $q) => (int) $q[0], $this->spec->requests));
                $cmd['extraSeed'] = $r->seed();
                break;
            case 'show':
            case 'delete':
            case 'restore':
                $cmd['target'] = $target;
                break;
            case 'list':
                $cmd['filter'] = $this->decodeFilter($r);
                break;
            case 'search':
                $cmd['term'] = $r->weighted(['fragment' => 46, 'word' => 30, 'wild' => 12, 'blank' => 6, 'long' => 6]) === 'fragment'
                    ? ['fragment', $r->int(0, 999), $r->int(0, 99), $r->int(0, 999), $r->int(1, 6)]
                    // '0' is a term (empty() took it for none: FINALIZE, 2026-12-01)
                    : $r->pick([['word', $r->pick(CrudField::WORDS)], ['word', $r->pick(CrudField::PLAIN_WORDS)], ['word', '0'],
                        ['wild', $r->pick(['%', '_', '\\', 'y%', 'r_s', '%a', '\\s'])], ['blank', $r->pick(['', '   '])], ['long', self::SEARCH_MAX + $r->int(0, 1)]]);
                break;
            case 'export':
                $cmd['format'] = $r->weighted(['json' => 45, 'csv' => 40, 'xml' => 15]);
                break;
        }

        return $cmd;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, array{0: string, 1?: mixed}>}
     */
    private function decodeBody(string $op, CrudRandom $r): array
    {
        $body = [];
        $outcomes = [];
        foreach ($this->spec->fields as $f) {
            if ($op === 'create' ? ! $f->creatable : ! $f->updatable) {
                continue;
            }
            $p = $op === 'create' ? ($f->requiredOnCreate ? 0.93 : 0.55) : 0.3;
            if (! $r->chance($p)) {
                continue;
            }
            [$value, $outcome] = $f->generate($r, $op);
            if ($f->uniqueInPartition && $r->chance(0.25)) {
                // the value another record has (named by slot, resolved when the step runs): a
                // taken value is the rule's refusal, the same value in the other partition is not
                // (CRUD-2: a generated collision was too rare to test the rule)
                [$value, $outcome] = [['@copy', $f->name, $r->int(0, 999)], ['copy']];
            }
            $body[$f->name] = $value;
            $outcomes[$f->name] = $outcome;
        }

        return [$body, $outcomes];
    }

    /**
     * Keys only the server sets, sent anyway (each must be ignored).
     *
     * @return list<array{0: string, 1: mixed}>
     */
    private function decodeInjection(CrudRandom $r): array
    {
        $out = [];
        for ($n = $r->int(1, 2); $n > 0; $n--) {
            $out[] = $r->pick([
                ['partition_id', 'other'], ['partition_id', 'same'], ['created_by', $r->pick(array_keys($this->actors))],
                ['updated_by', $r->pick(array_keys($this->actors))], ['record_id', ['slot', $r->int(0, 999)]],
                ['record_id', ['fresh', self::uuid($r)]], ['deleted', true], ['deleted_by', 'b_member'],
                ['zz_not_a_field', 'x'], ['_partition_context', 'other'],
                ...$this->spec->extraInjections, ...$this->spec->extraInjections,
            ]);
        }

        return $out;
    }

    /**
     * A list's filter: [name => value], the value a string, or ['@held', field, n, variant] for a
     * column filter (resolveFilter(): a value a record holds when the list runs).
     *
     * @return array<string, mixed>
     */
    private function decodeFilter(CrudRandom $r): array
    {
        $enums = array_values(array_filter($this->spec->fields, fn (CrudField $f) => $f->listFilter && $f->kind === CrudField::ENUM));
        $hidden = array_values(array_filter($this->spec->fields, fn (CrudField $f) => $f->hidden));
        $columns = $this->columnFilters();
        $kind = $r->weighted(['none' => 34, 'privacy' => $this->spec->privacyField === null || ! $this->spec->privacyFilter ? 0 : 24, 'enum' => $enums === [] ? 0 : 16, 'unknown' => 10,
            'meta' => $this->spec->sourceTracking ? 16 : 0, 'hidden' => $hidden === [] ? 0 : 8]);
        // a column filter (C-98) takes the place of some unfiltered lists, drawn from a side stream:
        // this stream draws exactly what it drew before, so every spec decodes the same sequences
        // (the same operations, actors, bodies and outcomes reached) with column filters in them
        if ($kind === 'none' && $columns !== []) {
            $side = $r->fork(0x0C98);
            if ($side->chance(0.6)) {
                $kind = 'column';
                $r = $side;
            }
        }

        return match ($kind) {
            'privacy' => [$this->spec->privacyField => $r->pick(['true', 'false', '1', '0', 'yes', 'no', 'maybe'])],
            'enum' => (function () use ($r, $enums) {
                $f = $r->pick($enums);

                return [$f->name => $r->pick($f->values)];
            })(),
            'unknown' => ['zz_not_a_column' => '1'],
            // a hidden column is no filter (a guess at its value must learn nothing)
            'hidden' => [$r->pick($hidden)->name => $r->pick(['guess', ''])],
            'meta' => ['exclude_meta_app' => $r->pick(['true', 'false', '1', '0', 'maybe'])],
            // a column filter (C-98): mostly a value a record holds, as sent or padded with blanks,
            // else one no record holds (a boolean column: any of the query string's spellings)
            'column' => (function () use ($r, $columns) {
                $f = $r->pick($columns);

                return [$f->name => ['@held', $f->name, $r->int(0, 999), $r->weighted(['held' => 6, 'padded' => 2, 'none' => 2])]];
            })(),
            default => [],
        };
    }

    /** Query keys the lists read as controls, not columns (MiniAppBase::getDataQuery(), the controller trait). */
    private const CONTROL_KEYS = ['search', 'q', 'folder_id', 'per_page', 'page', 'sort', 'sort_by', 'sort_order', 'order',
        'direction', 'include_all_sources', 'exclude_meta_app', '_partition_context', '_export_limit'];

    /**
     * The fields a list filters by besides the enum filters and the privacy field (C-98): those
     * marked ->filter() of any other kind, and - where the spec says its list follows core's rule
     * (CrudSpec::$coreColumnFilters) - every field of a kind compared exactly on both databases.
     * Hidden fields are their own case (no filter at all), and so is a filter the spec's $excluded
     * names as `?<field>=` (with its reason: blocknotes' ?chain_type=, support FAQ's ?category=).
     *
     * @return list<CrudField>
     */
    private function columnFilters(): array
    {
        $exact = [CrudField::STRING, CrudField::EMAIL, CrudField::URL, CrudField::COLOR, CrudField::ENUM, CrudField::BOOL, CrudField::INT];
        preg_match_all('/\?([A-Za-z0-9_]+)=/', $this->spec->excluded, $named);
        $excluded = $named[1];

        return array_values(array_filter($this->spec->fields, fn (CrudField $f) => ! $f->hidden
            && $f->name !== $this->spec->privacyField && ! in_array($f->name, self::CONTROL_KEYS, true)
            && ! in_array($f->name, $excluded, true)
            && ! ($f->listFilter && $f->kind === CrudField::ENUM) // (the 'enum' kind's)
            && ($f->listFilter || ($this->spec->coreColumnFilters && in_array($f->kind, $exact, true)))));
    }

    /**
     * The filter as sent: a column filter's reference resolved against the records as they are now
     * (a value one of them holds, in order of creation; else one none holds).
     *
     * @param  array<string, mixed>  $filter
     * @return array<string, string>
     */
    private function resolveFilter(array $filter, CrudReference $m): array
    {
        $out = [];
        foreach ($filter as $key => $value) {
            if (! is_array($value) || ($value[0] ?? null) !== '@held') {
                $out[(string) $key] = (string) $value;

                continue;
            }
            [, $name, $n, $variant] = $value;
            $f = $this->spec->field((string) $name);
            if ($f->kind === CrudField::BOOL) {
                $out[(string) $key] = ['true', 'false', '1', '0', 'yes', 'no', 'on', 'off', 'TRUE', 'maybe', '2'][(int) $n % 11];

                continue;
            }
            $held = [];
            foreach ($m->order as $id) {
                $v = $m->records[$id]['fields'][$f->name] ?? null;
                if ((is_string($v) && $v !== '' && $v !== CrudReference::ASSIGNED) || is_int($v)) {
                    $held[] = (string) $v;
                }
            }
            if ($variant === 'none' || $held === []) {
                $text = $f->kind === CrudField::INT ? (string) (-1 - (int) $n) : 'zz-none-'.$n;
                while (in_array($text, $held, true)) {
                    $text .= '0';
                }
                $out[(string) $key] = $text;

                continue;
            }
            $text = $held[(int) $n % count($held)];
            $out[(string) $key] = $variant === 'padded' ? " {$text} " : $text;
        }

        return $out;
    }

    private static function uuid(CrudRandom $r): string
    {
        $hex = '';
        for ($i = 0; $i < 32; $i++) {
            $hex .= dechex($r->int(0, 15));
        }

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-4'.substr($hex, 13, 3).'-a'.substr($hex, 17, 3).'-'.substr($hex, 20, 12);
    }

    // ================================================================ running a sequence

    /**
     * Run the commands in a savepoint rolled back afterwards.
     *
     * @param  list<array<string, mixed>>  $commands
     * @return array{failure: ?array{step: int, signature: string, message: string}, lines: list<string>, logged: list<string>}
     */
    private function runCase(array $commands, bool $count): array
    {
        return self::rolledBack(function () use ($commands, $count) {
            $m = clone $this->base;
            if ($this->spec->beforeSequence !== null) {
                ($this->spec->beforeSequence)($m); // (CrudSpec::$beforeSequence: a queue faked anew)
            }
            $lines = [];
            foreach ($commands as $k => $cmd) {
                $this->logged = [];
                try {
                    [$line, $outcomes] = $this->execute($cmd, $m);
                    $lines[] = $line;
                    $this->compareDatabase($m);
                    if ($count) {
                        foreach ($outcomes as $o) {
                            $this->reached[$o] = ($this->reached[$o] ?? 0) + 1;
                        }
                    }
                } catch (CrudMismatch $e) {
                    if (count($lines) === $k) { // the step itself failed (else: the table check after it)
                        $lines[] = $e->transcript !== '' ? $e->transcript : '(step '.($k + 1).')';
                    }

                    return ['failure' => ['step' => $k, 'signature' => $e->signature, 'message' => $e->getMessage()], 'lines' => $lines, 'logged' => $this->logged];
                }
            }

            return ['failure' => null, 'lines' => $lines, 'logged' => []];
        });
    }

    /**
     * Execute one command against the app and the model, and check the answer.
     *
     * @param  array<string, mixed>  $cmd
     * @return array{0: string, 1: list<string>} the transcript line, the outcomes reached
     */
    private function execute(array $cmd, CrudReference $m): array
    {
        $op = $cmd['op'];
        $this->viewer = $this->actors[$cmd['actor']]['id'];
        $this->current = $m;
        $m->outcomes = [];
        if ($op === 'restore') {
            return $this->opRestore($cmd, $m);
        }
        // a copied value (decodeBody(): another record's value of a unique field) as that record holds it now
        foreach (($cmd['body'] ?? []) as $key => $value) {
            if (is_array($value) && ($value[0] ?? null) === '@copy') {
                $source = $m->order === [] ? null : $m->records[$m->order[(int) $value[2] % count($m->order)]]['fields'][$value[1]] ?? null;
                $copied = is_string($source) && $source !== CrudReference::ASSIGNED ? $source : 'alpha';
                $cmd['body'][$key] = $copied;
                $cmd['outcomes'][$key] = ['ok', $copied];
            }
        }
        $actor = $cmd['actor'];
        $header = match ($cmd['header']) {
            'A' => self::PA, 'B' => self::PB, 'own' => $this->actors[$actor]['home'], default => null,
        };
        $partition = $m->workingPartition($actor, $header);
        $who = $actor.($header !== null ? '@'.($header === self::PA ? 'A' : 'B') : '');

        [$line, $outcomes] = match ($op) {
            'create' => $this->opCreate($cmd, $m, $actor, $header, $partition, $who),
            'show' => $this->opShow($cmd, $m, $actor, $header, $partition, $who),
            'update' => $this->opUpdate($cmd, $m, $actor, $header, $partition, $who),
            'delete' => $this->opDelete($cmd, $m, $actor, $header, $partition, $who),
            'list' => $this->opListRecords($cmd, $m, $actor, $header, $partition, $who),
            'search' => $this->opSearch($cmd, $m, $actor, $header, $partition, $who),
            'export' => $this->opExport($cmd, $m, $actor, $header, $partition, $who),
            'action' => $this->opAction($cmd, $m, $actor, $header, $partition, $who),
            'view' => $this->opView($cmd, $m, $actor, $header, $partition, $who),
            'request' => $this->opRequest($cmd, $m, $actor, $header, $partition, $who),
        };

        return [$line, [...$outcomes, ...$m->outcomes]]; // and what the spec's hooks reached
    }

    /**
     * One of the spec's own routes on a record (CrudSpec::$actions): the status its rule gives,
     * then what a 200 does to the model.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function opAction(array $cmd, CrudReference $m, string $actor, ?string $header, string $partition, string $who): array
    {
        [$id, $label] = $this->resolveTarget($cmd['target'], $m);
        [$method, $suffix, $rule, $apply] = $this->spec->actions[$cmd['action']];
        $check = $this->spec->actions[$cmd['action']][4] ?? null;
        $changes = $this->spec->actions[$cmd['action']][5] ?? null;
        $expected = $rule($m, $actor, $partition, $id);
        [$status, $json, $text] = $this->send($actor, $header, $method, $this->spec->basePath.'/'.$id.$suffix);
        $line = "{$who} {$method} /{$this->spec->basePath}/{$label}{$suffix} -> {$status}";
        $this->expectStatus($cmd['action'], $status, [$expected], $line, $text, []);
        // the answer's own check (YT-04), against the model before the action changes it
        if ($check !== null) {
            $why = $check($m, $actor, $id, $status, $json);
            if (is_string($why)) {
                throw new CrudMismatch("{$cmd['action']}:answer", $why, $line);
            }
        }
        if ($changes !== null ? (bool) $changes($status) : $status === 200) {
            $apply($m, $actor, $id);
        }

        return [$line, ["{$cmd['action']} {$status}", ...$this->crossOutcome($m, $id, $partition, $status)]];
    }

    /**
     * One of the spec's own lists (CrudSpec::$views): exactly the ids its rule gives, each record
     * as the caller sees it there.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function opView(array $cmd, CrudReference $m, string $actor, ?string $header, string $partition, string $who): array
    {
        [$path, $rule] = $this->spec->views[$cmd['view']];
        [$status, $json, $text] = $this->send($actor, $header, 'GET', $this->spec->basePath.$path.'?per_page=100');
        $line = "{$who} GET /{$this->spec->basePath}{$path} -> {$status}";
        $this->expectStatus("view {$cmd['view']}", $status, [200], $line, $text, []);
        $expectedIds = $rule($m, $actor, $partition);
        [$items, $total] = $this->spec->listFrom !== null ? ($this->spec->listFrom)($json)
            : [$json['result'][$this->spec->listKey] ?? null, $json['result']['pagination']['total'] ?? null];
        $this->checkItems("view:{$cmd['view']}", $items, $expectedIds, $m, $line, $text);
        if ($total !== count($expectedIds)) {
            throw new CrudMismatch("view:{$cmd['view']}:total", 'the total is '.json_encode($total).', expected '.count($expectedIds), $line);
        }

        return [$line, ["view {$cmd['view']} {$status}", ...($expectedIds !== [] ? ["view {$cmd['view']} hit"] : [])]];
    }

    /**
     * One of the spec's own steps (CrudSpec::$requests, YT-04): the request it plans when the step
     * runs, its status against the plan's, the plan's own check of the answer, then what it does to
     * the model; or, with no method, work of the system with no request (the queued jobs run).
     *
     * @param  array<string, mixed>  $cmd
     * @return array{0: string, 1: list<string>}
     */
    private function opRequest(array $cmd, CrudReference $m, string $actor, ?string $header, string $partition, string $who): array
    {
        $name = (string) $cmd['request'];
        // (a fixed sequence may name the plan's choices: 'args')
        $plan = ($this->spec->requests[$name][1])(new CrudRandom((int) $cmd['extraSeed']), $m, $actor, $partition, $header, (array) ($cmd['args'] ?? []));
        $label = (string) ($plan['label'] ?? $name);
        $more = fn (int $status): array => isset($plan['outcomes']) ? ($plan['outcomes'])($status) : [];
        if (($plan['method'] ?? null) === null) {
            self::forgetUser();
            ($plan['run'])();
            if (isset($plan['apply'])) {
                ($plan['apply'])(0, []);
            }

            return ["{$label} (system)", ["{$name} ran", ...$more(0)]];
        }
        $body = $plan['body'] ?? null;
        [$status, $json, $text] = $this->send($actor, $header, (string) $plan['method'], (string) $plan['path'], $body);
        $line = "{$who} {$plan['method']} /{$plan['path']} ".($body !== null ? self::short($body).' ' : '')."-> {$status}";
        $this->expectStatus($name, $status, $plan['expect'], $line, $text, $plan['why'] ?? []);
        if (isset($plan['check'])) {
            $why = ($plan['check'])($status, $json, $text);
            if (is_string($why)) {
                throw new CrudMismatch("{$name}:answer", $why, $line);
            }
        }
        if (isset($plan['apply'])) {
            ($plan['apply'])($status, $json);
        }

        return [$line, ["{$name} {$status}", ...$more($status)]];
    }

    /**
     * CrudSpec::$bodyExtra for this step: its keys, its refusals added to the evaluation, its plan.
     *
     * @param  array<string, mixed>  $cmd
     * @param  array{ok: bool, values: array<string, mixed>, reasons: list<string>, fieldLevel: bool}  $eval
     * @return array{0: array{ok: bool, values: array<string, mixed>, reasons: list<string>, fieldLevel: bool}, 1: array<string, mixed>, 2: mixed}
     */
    private function withExtra(array $cmd, CrudReference $m, string $actor, string $partition, string $op, array $eval): array
    {
        if (($cmd['extra'] ?? null) instanceof \Closure) {
            // a fixed sequence's own keys: fn (CrudReference $m): array{0: keys, 1: reasons, 2: plan}
            [$keys, $why, $plan] = ($cmd['extra'])($m);
        } elseif ($this->spec->bodyExtra === null || ! isset($cmd['extraSeed'])) {
            return [$eval, [], null];
        } else {
            [$keys, $why, $plan] = ($this->spec->bodyExtra)(new CrudRandom((int) $cmd['extraSeed']), $m, $actor, $partition, $op);
        }
        if ($why !== []) {
            $eval['ok'] = false;
            $eval['reasons'] = [...$eval['reasons'], ...$why];
        }

        return [$eval, $keys, $plan];
    }

    /**
     * CrudSpec::$gate's refusal for $op, or null.
     */
    private function gateRefusal(CrudReference $m, string $actor, string $partition, string $op): ?int
    {
        return $this->spec->gate !== null ? ($this->spec->gate)($m, $actor, $partition, $op) : null;
    }

    /** @return array{0: string, 1: list<string>} */
    private function opCreate(array $cmd, CrudReference $m, string $actor, ?string $header, string $partition, string $who): array
    {
        $eval = $m->evaluate('create', $cmd['outcomes'], null, $partition, null, $this->actors[$actor]['id']);
        [$eval, $extra, $plan] = $this->withExtra($cmd, $m, $actor, $partition, 'create', $eval);
        [$body, $injected] = $this->withInjection($extra + $cmd['body'], $cmd['inject'], $m, $partition);
        [$status, $json, $text] = $this->send($actor, $header, 'POST', $this->spec->basePath, $body);
        $line = "{$who} POST /{$this->spec->basePath} ".self::short($body)." -> {$status}";
        $refusal = $this->partitionInputRefusal($actor, $header, $injected, $partition);
        $gate = $this->gateRefusal($m, $actor, $partition, 'create');
        // a gate refuses before the plugin's rules, after a FormRequest's: an invalid body may be either
        $accepted = $this->spec->createStatus; // (CrudSpec::$createStatus: 201, an import's 202)
        $allowed = $refusal !== null ? [$refusal] : ($gate === null ? [$eval['ok'] ? $accepted : 422] : ($eval['ok'] ? [$gate] : [$gate, 422]));
        $this->expectStatus('create', $status, $allowed, $line, $text, $refusal !== null ? ['partition_id names another partition'] : ($gate !== null ? ['refused before the record: '.$gate, ...$eval['reasons']] : $eval['reasons']));
        $outcomes = ["create {$status}", ...self::takenOutcome($status, $eval['reasons'])];
        if ($status === $accepted) {
            $item = $this->itemOf($json, 'create');
            if (! is_array($item) || ! is_string($item['record_id'] ?? null)) {
                throw new CrudMismatch('create:shape', "201 without result.{$this->spec->itemKey}.record_id: ".substr($text, 0, 600), $line);
            }
            $id = $item['record_id'];
            if (isset($m->records[$id]) || (isset($injected['record_id']) && $injected['record_id'] === $id)) {
                throw new CrudMismatch('create:id', "the new record took the id {$id}, which the body named or another record has (record_id is the server's)", $line);
            }
            $rec = ['partition' => $partition, 'owner' => $this->actors[$actor]['id'],
                'updated_by' => $this->spec->updatedByOnCreate ? $this->actors[$actor]['id'] : null,
                'fields' => $this->fillAssigned($eval['values'], $item, $m, $partition, $line), 'deleted' => false, 'deleted_by' => null];
            if ($this->spec->created !== null) {
                $rec = ($this->spec->created)($m, $actor, $rec, $plan);
            }
            // Eloquent's create() returns the attributes it was given: a field the request did not
            // send and the plugin did not set (a column default) may be absent from this response;
            // the table comparison below checks what was stored
            $this->checkItem('create', $item, $id, $rec, $line, array_diff(array_map(fn (CrudField $f) => $f->name, $this->spec->fields), array_keys($cmd['outcomes'])));
            $m->records[$id] = $rec;
            $m->order[] = $id;
            $line .= ' #'.(count($m->order) - 1);
            if ($partition !== $this->actors[$actor]['home']) {
                $outcomes[] = 'create in the selected partition';
            }
        }

        return [$line, $outcomes];
    }

    /** @return array{0: string, 1: list<string>} */
    private function opShow(array $cmd, CrudReference $m, string $actor, ?string $header, string $partition, string $who): array
    {
        [$id, $label] = $this->resolveTarget($cmd['target'], $m);
        $expected = $m->readStatus($actor, $partition, $id);
        [$status, $json, $text] = $this->send($actor, $header, 'GET', $this->spec->basePath.'/'.$id);
        $line = "{$who} GET /{$this->spec->basePath}/{$label} -> {$status}";
        $this->expectStatus('show', $status, [$expected], $line, $text, []);
        if ($status === 200) {
            $item = $this->itemOf($json, 'show');
            if (! is_array($item)) {
                throw new CrudMismatch('show:shape', 'no result.'.$this->spec->itemKey.': '.substr($text, 0, 600), $line);
            }
            $this->checkItem('show', $item, $id, $m->records[$id], $line);
        }

        return [$line, ["show {$status}", ...$this->crossOutcome($m, $id, $partition, $status)]];
    }

    /** @return array{0: string, 1: list<string>} */
    private function opUpdate(array $cmd, CrudReference $m, string $actor, ?string $header, string $partition, string $who): array
    {
        [$id, $label] = $this->resolveTarget($cmd['target'], $m);
        $rec = $m->records[$id] ?? null;
        $lookup = $this->gateRefusal($m, $actor, $partition, 'update') ?? $m->writeStatus($actor, $partition, $id);
        $eval = $m->evaluate('update', $cmd['outcomes'], $rec['fields'] ?? null, $rec['partition'] ?? $partition, $id, $rec['owner'] ?? null);
        [$eval, $extra] = $this->withExtra($cmd, $m, $actor, $partition, 'update', $eval);
        if ($lookup === 200) {
            $allowed = [$eval['ok'] ? 200 : 422];
        } else {
            $allowed = [$lookup];
            if (! $eval['ok'] && $this->spec->validatesBeforeLookup) {
                $allowed[] = 422;
            }
        }
        [$body, $injected] = $this->withInjection($extra + $cmd['body'], $cmd['inject'], $m, $partition);
        [$status, $json, $text] = $this->send($actor, $header, 'PUT', $this->spec->basePath.'/'.$id, $body);
        $line = "{$who} PUT /{$this->spec->basePath}/{$label} ".self::short($body)." -> {$status}";
        $refusal = $this->partitionInputRefusal($actor, $header, $injected, $partition);
        if ($refusal !== null) {
            $allowed = [$refusal];
        }
        $this->expectStatus('update', $status, $allowed, $line, $text, $refusal !== null ? ['partition_id names another partition'] : $eval['reasons']);
        $outcomes = ["update {$status}", ...$this->crossOutcome($m, $id, $partition, $status), ...self::takenOutcome($status, $eval['reasons'])];
        if ($status === 200 && $rec !== null) {
            $after = $rec;
            $after['fields'] = $eval['values'];
            $after['updated_by'] = $this->actors[$actor]['id'];
            if ($this->spec->updated !== null) {
                $sent = [];
                foreach ($cmd['outcomes'] as $name => $o) {
                    if ($this->spec->field((string) $name)->updatable) {
                        $sent[$name] = $o[0] === 'ok' ? $o[1] : null;
                    }
                }
                $after = ($this->spec->updated)($m, $actor, $rec, $eval['values'], $sent);
            }
            $item = $this->itemOf($json, 'update');
            if (! is_array($item)) {
                throw new CrudMismatch('update:shape', 'no result.'.$this->spec->itemKey.': '.substr($text, 0, 600), $line);
            }
            $this->checkItem('update', $item, $id, $after, $line);
            foreach ($cmd['outcomes'] as $name => $o) {
                if ($o[0] === 'null' && $rec['fields'][$name] !== null && $after['fields'][$name] === null) {
                    $outcomes[] = 'null cleared';
                }
            }
            $m->records[$id] = $after;
        }

        return [$line, $outcomes];
    }

    /** @return array{0: string, 1: list<string>} */
    private function opDelete(array $cmd, CrudReference $m, string $actor, ?string $header, string $partition, string $who): array
    {
        [$id, $label] = $this->resolveTarget($cmd['target'], $m);
        $expected = $this->gateRefusal($m, $actor, $partition, 'delete') ?? $m->writeStatus($actor, $partition, $id);
        if ($expected === $this->spec->forbiddenStatus && $this->spec->forbiddenDeleteStatus !== null && isset($m->records[$id])) {
            $expected = $this->spec->forbiddenDeleteStatus;
        }
        [$method, $path] = $this->spec->deleteRoute !== null ? ($this->spec->deleteRoute)($id) : ['DELETE', $this->spec->basePath.'/'.$id];
        [$status, , $text] = $this->send($actor, $header, $method, $path);
        $line = "{$who} {$method} /".str_replace($id, $label, $path)." -> {$status}";
        $this->expectStatus('delete', $status, [$expected], $line, $text, []);
        if ($status === 200 && $this->spec->deleted !== null) {
            ($this->spec->deleted)($m, $actor, $id);
        } elseif ($status === 200) {
            $m->records[$id]['deleted'] = true;
            $m->records[$id]['deleted_by'] = $this->actors[$actor]['id'];
        }

        return [$line, ["delete {$status}", ...$this->crossOutcome($m, $id, $partition, $status)]];
    }

    /**
     * A deleted record restored through the model's own restore(): no HTTP route restores a
     * mini-app record (an administrator's console or a future trash view would).
     *
     * @return array{0: string, 1: list<string>}
     */
    private function opRestore(array $cmd, CrudReference $m): array
    {
        // a deleted record when there is one (the slot picks among them), else the slot's record
        $deleted = array_values(array_filter($m->order, fn (string $id) => $m->records[$id]['deleted']));
        if ($deleted !== [] && $cmd['target'][0] === 'slot') {
            $id = $deleted[(int) $cmd['target'][1] % count($deleted)];
            $label = '#'.array_search($id, $m->order, true);
        } else {
            [$id, $label] = $this->resolveTarget($cmd['target'], $m);
        }
        $line = "restore {$label} (model)";
        if (! isset($m->records[$id])) {
            return [$line.' - no such record', []];
        }
        self::forgetUser();
        $class = $this->spec->modelClass;
        $entity = $class::withoutGlobalScopes()->find($id);
        if ($entity === null) {
            throw new CrudMismatch('restore:missing', "the record {$id} is gone from the table (a delete must keep the row)", $line);
        }
        $wasDeleted = $m->records[$id]['deleted'];
        $entity->restore();
        $m->records[$id]['deleted'] = false;
        $m->records[$id]['deleted_by'] = null;

        return [$line, [$wasDeleted ? 'restore' : 'restore live']];
    }

    /** @return array{0: string, 1: list<string>} */
    private function opListRecords(array $cmd, CrudReference $m, string $actor, ?string $header, string $partition, string $who): array
    {
        $filter = $this->resolveFilter($cmd['filter'], $m);
        $query = ['per_page' => 100] + $filter;
        [$status, $json, $text] = $this->send($actor, $header, 'GET', $this->spec->basePath.'?'.http_build_query($query));
        $line = "{$who} GET /{$this->spec->basePath}?".http_build_query($filter)." -> {$status}";
        $expectedIds = $this->filtered($m, $actor, $partition, $filter);
        $this->expectStatus('list', $status, [$expectedIds === null ? 422 : 200], $line, $text, []);
        $outcomes = ["list {$status}"];
        if ($status === 200) {
            [$items, $total] = $this->spec->listFrom !== null ? ($this->spec->listFrom)($json)
                : [$json['result'][$this->spec->listKey] ?? null, $json['result']['pagination']['total'] ?? null];
            $this->checkItems('list', $items, (array) $expectedIds, $m, $line, $text);
            if ($total !== count((array) $expectedIds)) {
                throw new CrudMismatch('list:total', 'the total is '.json_encode($total).', expected '.count((array) $expectedIds), $line);
            }
            if ($expectedIds !== []) {
                $outcomes[] = 'list hit';
            }
        }

        return [$line, $outcomes];
    }

    /**
     * The ids a list with this filter shows (null: the filter is refused, 422).
     *
     * @param  array<string, string>  $filter
     * @return list<string>|null
     */
    private function filtered(CrudReference $m, string $actor, string $partition, array $filter): ?array
    {
        $ids = $m->visible($actor, $partition);
        foreach ($filter as $key => $value) {
            if ($key === $this->spec->privacyField) {
                $want = self::booleanText($value);
                $ids = $want === null ? [] : array_values(array_filter($ids, fn ($id) => $m->records[$id]['fields'][$key] === $want));
            } elseif ($key === 'exclude_meta_app') {
                $want = self::booleanText($value);
                if ($want === null) {
                    return null;
                }
                if ($want) {
                    $ids = array_values(array_filter($ids, fn ($id) => ($m->records[$id]['fields']['source_plugin'] ?? null) === null));
                }
            } elseif ($key !== 'zz_not_a_column' && ! $this->spec->field((string) $key)->hidden) {
                // a column filter (core's rule, MiniAppBase::getDataQuery()): the value after
                // TrimStrings; a blank one is no filter; a boolean column compared as a boolean (a
                // value that is not one matches nothing, or is a 422 where the field says so:
                // CrudField::$nonBooleanRefused), an integer one as a number, the rest as the
                // database compares the column's values (columnEquals()); the field as the caller
                // sees it where the spec has a $view (a private message's own flags: FILT-6)
                $f = $this->spec->field((string) $key);
                $text = trim($value, " \t\n\r\0\x0B");
                if ($text === '') {
                    continue;
                }
                $want = match ($f->kind) {
                    CrudField::BOOL => self::booleanText($text),
                    CrudField::INT => is_numeric($text) ? (float) $text : null,
                    default => $text,
                };
                if ($want === null && $f->nonBooleanRefused) {
                    return null;
                }
                $uid = $m->actors[$actor]['id'];
                $ids = $want === null ? [] : array_values(array_filter($ids, function ($id) use ($m, $key, $f, $want, $uid) {
                    $seen = $this->spec->view !== null ? ($this->spec->view)($uid, $m->records[$id], 'list') : $m->records[$id]['fields'];
                    $stored = $seen[$key] ?? null;

                    return match ($f->kind) {
                        CrudField::BOOL => $stored !== null && (bool) $stored === $want,
                        CrudField::INT => is_int($stored) && (float) $stored === $want,
                        default => is_string($stored) && is_string($want) && $stored !== CrudReference::ASSIGNED
                            && $this->columnEquals((string) $key, $stored, $want),
                    };
                }));
            }
        }

        return $ids;
    }

    /** @var array<string, array{0: string, 1: string}> a column's [character set, collation] (MySQL) */
    private array $columnCollations = [];

    /**
     * Whether `<column> = <value>` holds for a stored value: SQLite compares text byte for byte;
     * MySQL by the column's collation (case and accents ignored, trailing blanks too where it pads),
     * which the database itself judges here - the reference keeps which records hold which value,
     * the database only says which two strings its collation takes as equal.
     */
    private function columnEquals(string $column, string $stored, string $want): bool
    {
        if (! $this->mysql) {
            return $stored === $want;
        }
        if (! isset($this->columnCollations[$column])) {
            $row = DB::selectOne('select CHARACTER_SET_NAME as cs, COLLATION_NAME as co from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?',
                [$this->spec->table, $column]);
            $cs = is_object($row) && is_string($row->cs ?? null) ? $row->cs : '';
            $co = is_object($row) && is_string($row->co ?? null) ? $row->co : '';
            $this->columnCollations[$column] = [$cs, $co];
        }
        [$cs, $co] = $this->columnCollations[$column];
        if ($cs === '' || $co === '' || ! preg_match('/^[a-z0-9_]+$/', $cs.$co)) {
            return $stored === $want; // not a text column
        }
        $row = DB::selectOne("select (convert(? using {$cs}) collate {$co}) = (convert(? using {$cs}) collate {$co}) as eq", [$stored, $want]);

        return is_object($row) && (int) ($row->eq ?? 0) === 1;
    }

    /** A query-string boolean ('1' 'true' 'on' 'yes' / '0' 'false' 'off' 'no'), else null. */
    private static function booleanText(string $value): ?bool
    {
        $v = strtolower($value);

        return in_array($v, ['1', 'true', 'on', 'yes'], true) ? true : (in_array($v, ['0', 'false', 'off', 'no'], true) ? false : null);
    }

    /** @return array{0: string, 1: list<string>} */
    private function opSearch(array $cmd, CrudReference $m, string $actor, ?string $header, string $partition, string $who): array
    {
        $term = $this->resolveTerm($cmd['term'], $m);
        [$status, $json, $text] = $this->send($actor, $header, 'GET', $this->spec->basePath.'/search?'.http_build_query(['q' => $term, 'per_page' => 100]));
        $line = "{$who} GET /{$this->spec->basePath}/search?q=".self::short($term)." -> {$status}";
        // core's rule for every search route (BaseController::requiredSearchTermFrom()): a blank term
        // is a 400, a term longer than SEARCH_TERM_MAX_LENGTH characters a 422 ("0" is a term)
        $trimmed = trim($term, " \t\n\r\0\x0B\f");
        if ($trimmed === '' || mb_strlen($trimmed) > self::SEARCH_MAX) {
            $this->expectStatus('search', $status, [$trimmed === '' ? 400 : 422], $line, $text, [$trimmed === '' ? 'blank term' : 'term too long']);

            return [$line, ["search {$status}"]];
        }
        $expectedIds = array_values(array_filter($m->visible($actor, $partition), fn ($id) => $m->matches($id, $trimmed)));
        $this->expectStatus('search', $status, [200], $line, $text, []);
        $searchFrom = $this->spec->searchFrom ?? $this->spec->listFrom;
        [$items, $total] = $searchFrom !== null ? $searchFrom($json)
            : [$json['result'][$this->spec->searchKey ?? $this->spec->listKey] ?? null, $json['result']['pagination']['total'] ?? null];
        $limit = $this->spec->searchLimit;
        if ($limit !== null && count($expectedIds) > $limit) {
            // capped, in no stated order: exactly $limit of the expected records
            $got = is_array($items) ? array_map(fn ($i) => is_array($i) ? (string) ($i['record_id'] ?? '?') : '?', $items) : null;
            if ($got === null || count($got) !== $limit || array_diff($got, $expectedIds) !== [] || count(array_unique($got)) !== $limit) {
                throw new CrudMismatch('search:ids', 'expected '.$limit.' of the '.count($expectedIds).' matching records, got '.json_encode($got), $line);
            }
            foreach ($items as $item) {
                $this->checkItem('search', $item, (string) $item['record_id'], $m->records[(string) $item['record_id']], $line);
            }
        } else {
            $this->checkItems('search', $items, $expectedIds, $m, $line, $text);
        }
        if ($limit === null && $total !== null && $total !== count($expectedIds)) {
            throw new CrudMismatch('search:total', 'the total is '.json_encode($total).', expected '.count($expectedIds), $line);
        }
        $hits = array_values(array_filter($m->order, fn ($id) => ! $m->records[$id]['deleted'] && $m->matches($id, $trimmed)));

        return [$line, ['search 200', $expectedIds !== [] ? 'search hit' : ($hits !== [] ? 'search miss' : 'search none')]];
    }

    /** @param array<int, mixed> $term */
    private function resolveTerm(array $term, CrudReference $m): string
    {
        switch ($term[0]) {
            case 'word':
                $word = (string) $term[1];
                // only ASCII terms (an ASCII term matches alike on every collation); wildcards only
                // where LIKE escapes them
                if (preg_match('/[^\x20-\x7E]/', $word) || (! $this->likeEscapes && preg_match('/[%_\\\\]/', $word))) {
                    return 'alpha';
                }

                return $word;
            case 'wild':
                return $this->likeEscapes ? (string) $term[1] : 'echo';
            case 'blank':
                return (string) $term[1];
            case 'long':
                return str_repeat('a', (int) $term[1]);
        }
        // a piece of a stored search text: an ASCII run of one of a record's haystacks
        if ($m->order === []) {
            return 'alpha';
        }
        $id = $m->order[$term[1] % count($m->order)];
        $hay = $m->haystacks($id);
        if ($hay === []) {
            return 'alpha';
        }
        $text = $hay[$term[2] % count($hay)];
        preg_match_all('/[\x21-\x7E](?:[\x20-\x7E]*[\x21-\x7E])?/', $text, $runs);
        $runs = $runs[0];
        if (! $this->likeEscapes) {
            $runs = array_values(array_filter(array_map(fn ($s) => trim((string) preg_replace('/[%_\\\\]/', '', $s)), $runs), fn ($s) => $s !== ''));
        }
        if ($runs === []) {
            return 'alpha';
        }
        $run = $runs[$term[3] % count($runs)];
        $len = min((int) $term[4], strlen($run));
        $start = $term[3] % (strlen($run) - $len + 1);

        return substr($run, $start, $len);
    }

    /** @return array{0: string, 1: list<string>} */
    private function opExport(array $cmd, CrudReference $m, string $actor, ?string $header, string $partition, string $who): array
    {
        $format = $cmd['format'];
        [$status, $json, $text] = $this->send($actor, $header, 'GET', $this->spec->basePath.'/export?format='.$format);
        $line = "{$who} GET /{$this->spec->basePath}/export?format={$format} -> {$status}";
        if (! in_array($format, $this->spec->exportFormats, true)) {
            $this->expectStatus('export', $status, [400], $line, $text, ['format not offered']);

            return [$line, ["export {$status}"]];
        }
        $this->expectStatus('export', $status, [200], $line, $text, []);
        $expectedIds = $m->visible($actor, $partition);
        $data = $this->spec->exportFrom !== null ? ($this->spec->exportFrom)($json, $text, $format) : ($json['result']['export']['data'] ?? null);
        if ($format === 'json') {
            $this->checkItems('export', $data, $expectedIds, $m, $line, $text);
        } else {
            if (! is_string($data)) {
                throw new CrudMismatch('export:shape', 'no result.export.data CSV text: '.substr($text, 0, 600), $line);
            }
            $handle = fopen('php://memory', 'r+');
            fwrite($handle, $data);
            rewind($handle);
            $rows = [];
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $rows[] = $row;
            }
            fclose($handle);
            array_shift($rows); // the header
            $got = $this->spec->csvIdFirst ? array_map(fn ($row) => (string) ($row[0] ?? ''), $rows) : [];
            if (count($rows) !== count($expectedIds) || ($this->spec->csvIdFirst && self::sorted($got) !== self::sorted($expectedIds))) {
                throw new CrudMismatch('export:csv', 'CSV rows '.json_encode($got).', expected the ids '.json_encode($expectedIds), $line);
            }
        }

        return [$line, ["export {$status}"]];
    }

    // ================================================================ checks

    /** @param list<int> $allowed @param list<string> $why */
    private function expectStatus(string $op, int $status, array $allowed, string $line, string $text, array $why): void
    {
        if (! in_array($status, $allowed, true)) {
            $kind = $status >= 500 ? '5xx' : 'status';
            throw new CrudMismatch("{$op}:{$kind}:".implode('|', $allowed)."->{$status}",
                "expected ".implode(' or ', $allowed).($why !== [] ? ' ('.implode('; ', $why).')' : '').", got {$status}: ".substr($text, 0, 700), $line);
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array{partition: string, owner: string, updated_by: string, fields: array<string, mixed>, deleted: bool, deleted_by: ?string}  $rec
     * @param  list<string>  $mayLack  fields the response may leave out
     */
    private function checkItem(string $op, array $item, string $id, array $rec, string $line, array $mayLack = []): void
    {
        $diff = [];
        if (($item['record_id'] ?? null) !== $id) {
            $diff[] = 'record_id '.json_encode($item['record_id'] ?? null);
        }
        if (array_key_exists('partition_id', $item) && $item['partition_id'] !== $rec['partition']) {
            $diff[] = 'partition_id '.json_encode($item['partition_id']).' (expected '.$rec['partition'].')';
        }
        if (array_key_exists('created_by', $item) && $item['created_by'] !== $rec['owner']) {
            $diff[] = 'created_by '.json_encode($item['created_by']).' (expected '.$rec['owner'].')';
        }
        // the fields as this caller sees them (CrudSpec::$view: a participant's own flags)
        $fields = $this->spec->view !== null ? ($this->spec->view)($this->viewer, $rec, $op) : $rec['fields'];
        if ($this->spec->itemCheck !== null && $this->current !== null) {
            $why = ($this->spec->itemCheck)($this->current, $this->viewer, $rec, $item, $op);
            if (is_string($why)) {
                $diff[] = $why;
            }
        }
        foreach ($this->spec->fields as $f) {
            if ($f->hidden) {
                if (array_key_exists($f->name, $item)) {
                    $diff[] = "{$f->name} is hidden but in the response";
                }

                continue;
            }
            if ($f->tableOnly) {
                continue;
            }
            if (! array_key_exists($f->name, $item)) {
                if (! in_array($f->name, $mayLack, true)) {
                    $diff[] = "{$f->name} missing";
                }
            } elseif (! $f->same($fields[$f->name], $item[$f->name])) {
                $diff[] = "{$f->name} ".self::short($item[$f->name]).' (expected '.self::short($fields[$f->name]).')'.($f->note !== '' ? " [{$f->note}]" : '');
            }
        }
        if ($diff !== []) {
            throw new CrudMismatch("{$op}:item", "record {$id} in the response: ".implode('; ', $diff), $line);
        }
    }

    /**
     * @param  mixed  $items  the response's list
     * @param  list<string>  $expectedIds
     */
    private function checkItems(string $op, mixed $items, array $expectedIds, CrudReference $m, string $line, string $text): void
    {
        if (! is_array($items)) {
            throw new CrudMismatch("{$op}:shape", 'no list in the response: '.substr($text, 0, 600), $line);
        }
        $got = [];
        foreach ($items as $item) {
            $got[] = is_array($item) ? (string) ($item['record_id'] ?? '?') : '?';
        }
        if (self::sorted($got) !== self::sorted($expectedIds)) {
            $extra = array_values(array_diff($got, $expectedIds));
            $missing = array_values(array_diff($expectedIds, $got));
            $describe = fn (array $ids) => implode(', ', array_map(fn ($id) => $this->describe($m, $id), $ids));
            throw new CrudMismatch("{$op}:ids", 'listed '.count($got).', expected '.count($expectedIds)
                .($extra !== [] ? '; not expected: '.$describe($extra) : '').($missing !== [] ? '; missing: '.$describe($missing) : '')
                .(count($got) !== count(array_unique($got)) ? '; duplicates' : ''), $line);
        }
        foreach ($items as $item) {
            $this->checkItem($op, $item, (string) $item['record_id'], $m->records[(string) $item['record_id']], $line);
        }
    }

    private function describe(CrudReference $m, string $id): string
    {
        $rec = $m->records[$id] ?? null;
        if ($rec === null) {
            return "{$id} (not in the model)";
        }
        $slot = array_search($id, $m->order, true);
        $owner = array_search($rec['owner'], array_map(fn ($a) => $a['id'], $this->actors), true);

        return "#{$slot} ({$owner}'s, ".($rec['partition'] === self::PA ? 'A' : 'B')
            .($this->spec->privacyField !== null ? ', '.($rec['fields'][$this->spec->privacyField] ? 'public' : 'private') : '')
            .($rec['deleted'] ? ', deleted' : '').')';
    }

    /**
     * The new record's fields with each server-assigned value (CrudField::$assigned) taken from the
     * create's answer, once its judge accepts it (and, for a unique field, no other record of the
     * partition has it).
     *
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function fillAssigned(array $fields, array $item, CrudReference $m, string $partition, string $line): array
    {
        foreach ($this->spec->fields as $f) {
            if (($fields[$f->name] ?? null) !== CrudReference::ASSIGNED) {
                continue;
            }
            $value = $item[$f->name] ?? null;
            $why = $f->assigned !== null ? ($f->assigned)($value, $m, $partition) : 'no judge';
            if ($why === null && $f->uniqueInPartition && $m->taken($f, $value, $partition, (string) ($item['record_id'] ?? ''))) {
                $why = 'another record of the partition has it';
            }
            if ($why !== null) {
                throw new CrudMismatch('create:assigned', "the server assigned {$f->name} ".self::short($value).": {$why}", $line);
            }
            $fields[$f->name] = $value;
        }

        return $fields;
    }

    /**
     * 'unique taken' when a write was refused only because a unique value is taken in the partition.
     *
     * @param  list<string>  $reasons
     * @return list<string>
     */
    private static function takenOutcome(int $status, array $reasons): array
    {
        return $status === 422 && $reasons !== [] && array_filter($reasons, fn (string $r) => ! str_ends_with($r, 'taken in the partition')) === []
            ? ['unique taken'] : [];
    }

    /** The record in a create / show / update answer (CrudSpec::$itemFrom; default result.<itemKey>). */
    private function itemOf(array $json, string $op): mixed
    {
        return $this->spec->itemFrom !== null ? ($this->spec->itemFrom)($json, $op) : ($json['result'][$this->spec->itemKey] ?? null);
    }

    /** The whole table against the model: no row more or less, every column the model knows. */
    private function compareDatabase(CrudReference $m): void
    {
        $rows = [];
        foreach (DB::table($this->spec->table)->get() as $row) {
            $rows[(string) $row->record_id] = (array) $row;
        }
        $extra = array_diff(array_keys($rows), array_keys($m->records));
        $missing = array_diff(array_keys($m->records), array_keys($rows));
        if ($extra !== [] || $missing !== []) {
            throw new CrudMismatch('db:rows', 'table '.$this->spec->table.': '.($extra !== [] ? 'rows the model does not have: '.json_encode(array_map(fn ($id) => $rows[$id], array_values($extra)), JSON_UNESCAPED_UNICODE).' ' : '')
                .($missing !== [] ? 'rows missing: '.implode(', ', $missing) : ''), '');
        }
        foreach ($m->records as $id => $rec) {
            $row = $rows[$id];
            $diff = [];
            foreach (['partition_id' => $rec['partition'], 'created_by' => $rec['owner'], 'updated_by' => $rec['updated_by']] as $col => $want) {
                if (array_key_exists($col, $row) && $row[$col] !== $want) {
                    $diff[] = "{$col} ".json_encode($row[$col])." (expected {$want})";
                }
            }
            if ((bool) $row['deleted'] !== $rec['deleted']) {
                $diff[] = 'deleted '.json_encode($row['deleted']);
            }
            if ($this->hasDeletedBy && $row['deleted_by'] !== $rec['deleted_by']) {
                $diff[] = 'deleted_by '.json_encode($row['deleted_by']).' (expected '.json_encode($rec['deleted_by']).')';
            }
            foreach ($this->spec->fields as $f) {
                if (! array_key_exists($f->name, $row)) {
                    continue;
                }
                if (! $f->same($rec['fields'][$f->name], $row[$f->name])) {
                    $diff[] = "{$f->name} ".self::short($row[$f->name]).' (expected '.self::short($rec['fields'][$f->name]).')';
                }
            }
            if ($diff !== []) {
                throw new CrudMismatch('db:row', 'table row '.$this->describe($m, $id).' '.$id.': '.implode('; ', $diff), '');
            }
        }
        if ($this->spec->compareMore !== null) {
            $why = ($this->spec->compareMore)($m);
            if (is_string($why)) {
                throw new CrudMismatch('db:more', $why, '');
            }
        }
    }

    /**
     * AuthenticationMiddleware's rule for a non-system user's body: a partition_id other than the
     * request's partition is refused before anything runs, 400 (a JWT request always has one: the
     * header's, else the token's; the 403 branch is for a request with none). A system user's is
     * ignored (the plugin stores the working partition).
     *
     * @param  array<string, mixed>  $injected
     */
    private function partitionInputRefusal(string $actor, ?string $header, array $injected, string $partition): ?int
    {
        $named = $injected['partition_id'] ?? null;
        if ($this->actors[$actor]['system'] || ! is_string($named) || $named === '' || $named === $partition) {
            return null;
        }

        return 400;
    }

    /**
     * When a by-id request names a record of another partition: its 404 is the partition rule.
     *
     * @return list<string>
     */
    private function crossOutcome(CrudReference $m, string $id, string $partition, int $status): array
    {
        $rec = $m->records[$id] ?? null;

        return $rec !== null && ! $rec['deleted'] && $rec['partition'] !== $partition && $status === 404 ? ['cross-partition 404'] : [];
    }

    // ================================================================ plumbing

    /**
     * @param  array<int, mixed>  $target
     * @return array{0: string, 1: string} id, label
     */
    private function resolveTarget(array $target, CrudReference $m): array
    {
        if ($target[0] === 'unknown' || $m->order === []) {
            $id = $target[0] === 'unknown' ? (string) $target[1] : '00000000-0000-4000-a000-000000000000';

            return [$id, 'unknown:'.substr($id, 0, 8)];
        }
        $slot = (int) $target[1] % count($m->order);

        return [$m->order[$slot], '#'.$slot];
    }

    /**
     * The body with the server-owned keys added.
     *
     * @param  array<string, mixed>  $body
     * @param  list<array{0: string, 1: mixed}>  $inject
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function withInjection(array $body, array $inject, CrudReference $m, string $partition): array
    {
        $values = [];
        foreach ($inject as [$key, $spec]) {
            $value = match (true) {
                $spec === 'other' => $partition === self::PA ? self::PB : self::PA,
                $spec === 'same' => $partition,
                is_string($spec) && isset($this->actors[$spec]) => $this->actors[$spec]['id'],
                is_array($spec) && $spec[0] === 'slot' => $this->resolveTarget($spec, $m)[0],
                is_array($spec) && $spec[0] === 'fresh' => $spec[1],
                default => $spec,
            };
            $body[$key] = $value;
            $values[$key] = $value;
        }

        return [$body, $values];
    }

    /**
     * Send one request through the kernel, authenticated as production does.
     *
     * @param  array<string, mixed>|null  $body
     * @return array{0: int, 1: array<string, mixed>, 2: string}
     */
    protected function send(string $actor, ?string $partitionHeader, string $method, string $uri, ?array $body = null): array
    {
        Cache::flush();
        self::forgetUser();
        $this->requests++;
        $server = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token($actor),
            'REMOTE_ADDR' => '10.77.'.intdiv($this->requests % 60000, 250).'.'.($this->requests % 250 + 1),
        ];
        if ($partitionHeader !== null) {
            $server['HTTP_X_PARTITION_ID'] = $partitionHeader;
        }
        $content = null;
        if ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
            $content = (string) json_encode($body, JSON_UNESCAPED_UNICODE);
        }
        $this->listening = true;
        try {
            $response = $this->call($method, '/'.ltrim($uri, '/'), [], [], [], $server, $content);
        } finally {
            $this->listening = false;
        }
        $text = (string) $response->getContent();
        $json = json_decode($text, true);

        return [$response->getStatusCode(), is_array($json) ? $json : [], $text];
    }

    private function token(string $actor): string
    {
        if (! isset($this->tokens[$actor])) {
            $a = $this->actors[$actor];
            $now = time();
            $this->tokens[$actor] = JWT::encode([
                'iss' => 'https://auth.test.local', 'aud' => 'solari', 'iat' => $now - 60, 'nbf' => $now - 60, 'exp' => $now + 86400,
                'jti' => (string) Str::uuid(), 'sid' => md5('crud|'.$actor), 'sub' => $a['id'], 'partition_id' => $a['home'],
                'username' => 'crud_'.$actor, 'is_system_user' => $a['system'], 'is_active' => true,
            ], $this->privateKey, 'RS256', 'crud-test-key');
        }

        return $this->tokens[$actor];
    }

    /** No authenticated user before the next request (as a fresh PHP process starts). */
    private static function forgetUser(): void
    {
        $guard = Auth::guard();
        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        }
    }

    /** @param list<string> $ids @return list<string> */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    private static function short(mixed $value): string
    {
        $text = is_string($value) ? (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $text = (string) preg_replace_callback('/(k{12,}|Ω{12,}|語{12,}|a{12,})/u', fn ($mm) => mb_substr($mm[0], 0, 1).'×'.mb_strlen($mm[0]), $text);

        return mb_strlen($text) > 300 ? mb_substr($text, 0, 300).'…('.mb_strlen($text).')' : $text;
    }

    // ================================================================ shrinking and the report

    /**
     * @param  list<array<string, mixed>>  $commands
     * @param  array{failure: array{step: int, signature: string, message: string}, lines: list<string>, logged: list<string>}  $result
     */
    private function report(int $seed, int $caseSeed, int $index, array $commands, array $result): string
    {
        [$small, $smallResult, $attempts] = $this->shrink($commands, $result);
        $out = "CRUD property failed for {$this->spec->module} on ".($this->mysql ? 'MySQL' : 'SQLite')
            ." (sequence {$index}, case seed {$caseSeed}; reproduce the run with PBT_SEED={$seed})\n"
            .'Shrunk from '.count($commands).' to '.count($small)." steps ({$attempts} replays):\n";
        foreach ($smallResult['lines'] as $n => $line) {
            $out .= sprintf("  %2d. %s\n", $n + 1, self::capped($line));
        }
        $out .= 'Failure ('.$smallResult['failure']['signature'].'): '.self::capped($smallResult['failure']['message'], 2000)."\n";
        if ($smallResult['logged'] !== []) {
            $out .= "Logged:\n  ".implode("\n  ", array_slice($smallResult['logged'], 0, 6))."\n";
        }
        // long values as a prefix and their length (D-37: a 65,535-character body value filled the
        // log); the seed above replays the commands in full
        $out .= "Shrunk commands: ".json_encode(self::shortened($small), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";

        return $out;
    }

    /** Every string in $value longer than 80 characters as its first 24 and its length ("kkkk…(65535 characters)"). */
    private static function shortened(mixed $value): mixed
    {
        if (is_string($value)) {
            $length = mb_strlen($value);

            return $length > 80 ? mb_substr($value, 0, 24).'…('.$length.' characters)' : $value;
        }

        return is_array($value) ? array_map(self::shortened(...), $value) : $value;
    }

    /** A report line of at most $max characters: longer, its first $max and its length. */
    private static function capped(string $line, int $max = 1000): string
    {
        $length = mb_strlen($line);

        return $length > $max ? mb_substr($line, 0, $max).'…('.$length.' characters)' : $line;
    }

    /**
     * Bounded shrinking: the steps up to the failing one, then chunks of steps removed (halves down
     * to single steps), then body keys removed, keeping each change after which the same check
     * still fails. At most PBT_SHRINK_SECONDS (60) seconds and 400 replays.
     *
     * @param  list<array<string, mixed>>  $commands
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>, 2: int}
     */
    private function shrink(array $commands, array $result): array
    {
        $signature = $result['failure']['signature'];
        $best = array_slice($commands, 0, $result['failure']['step'] + 1);
        $bestResult = $this->runCase($best, false);
        if ($bestResult['failure'] === null || $bestResult['failure']['signature'] !== $signature) {
            return [$commands, $result, 1];
        }
        $deadline = microtime(true) + (float) ((int) (getenv('PBT_SHRINK_SECONDS') ?: 60));
        $attempts = 1;
        $budget = fn () => $attempts < 400 && microtime(true) < $deadline;
        $try = function (array $candidate) use (&$attempts, $signature): ?array {
            $attempts++;
            $r = $this->runCase(array_values($candidate), false);

            return $r['failure'] !== null && $r['failure']['signature'] === $signature ? $r : null;
        };

        $chunk = max(1, intdiv(count($best), 2));
        while ($chunk >= 1 && $budget()) {
            $removed = false;
            for ($start = 0; $start < count($best) && $budget(); $start += $chunk) {
                $candidate = array_merge(array_slice($best, 0, $start), array_slice($best, $start + $chunk));
                if ($candidate === []) {
                    continue;
                }
                $r = $try($candidate);
                if ($r !== null) {
                    $best = array_slice(array_values($candidate), 0, $r['failure']['step'] + 1);
                    $bestResult = $r;
                    $removed = true;
                    break;
                }
            }
            if (! $removed) {
                $chunk = $chunk === 1 ? 0 : max(1, intdiv($chunk, 2));
            }
        }
        // body keys and injected keys, one at a time
        foreach (array_keys($best) as $k) {
            foreach (array_keys($best[$k]['body'] ?? []) as $key) {
                if (! $budget()) {
                    break 2;
                }
                $candidate = $best;
                unset($candidate[$k]['body'][$key], $candidate[$k]['outcomes'][$key]);
                if (($r = $try($candidate)) !== null) {
                    $best = $candidate;
                    $bestResult = $r;
                }
            }
            foreach (array_keys($best[$k]['inject'] ?? []) as $j) {
                if (! $budget()) {
                    break 2;
                }
                $candidate = $best;
                unset($candidate[$k]['inject'][$j]);
                $candidate[$k]['inject'] = array_values($candidate[$k]['inject']);
                if (($r = $try($candidate)) !== null) {
                    $best = $candidate;
                    $bestResult = $r;
                }
            }
        }

        return [array_values($best), $bestResult, $attempts];
    }
}
