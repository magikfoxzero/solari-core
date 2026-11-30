<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/TenantWorld.php';
require_once __DIR__.'/Support/RouteSweep.php';
require_once __DIR__.'/Support/RequestPlans.php';

use Eris\Generators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Core\Tests\Property\Support\RequestPlans;
use NewSolari\Core\Tests\Property\Support\RouteSweep;
use NewSolari\Core\Tests\Property\Support\TenantWorld;
use PHPUnit\Framework\Attributes\Test;

/**
 * Cross-tenant isolation over every authenticated route core serves (core loads every module
 * package, so its route table holds every module service's routes with the same middleware; the
 * inventory test below accounts for the rest), through the real HTTP kernel with real RS256 JWTs.
 *
 * World (Support/TenantWorld): partitions A and B, one row of every partitioned table and every
 * child table in each (B's text columns hold B markers), users per partition (member holding
 * every permission but partitions.admin, partition admin, inactive member), a member of A who
 * administers B, a system user. Requests (Support/RequestPlans): every {param} filled with B's
 * row of the table it names, A's, junk or B's row of a random table; bodies and queries naming B's
 * records in every reference field, `_partition_context` = B, arrays for scalars, B's marker as the
 * search term, and the refusals the middleware owes (X-Partition-ID = B, conflicting headers,
 * partition_id = B in body or query). Judged by Support/RouteSweep: no B marker in any response,
 * no B row written, no A row made to reference B, no 5xx, a refused request changes nothing, no
 * maintenance mode.
 *
 * A system user working in A is held to the same rule on every route without `partition.all`
 * (core Security\AllPartitionsForSystemUsers); on those, it may see and change B.
 *
 * Normal mode samples routes; PBT_ITERATIONS (deep mode) also sweeps every route exhaustively.
 */
class TenantIsolationPropertyTest extends PropertyTestCase
{
    use RefreshDatabase;
    use RouteSweep;

    /** A-side actors and their weight in the random property */
    private const ACTORS = ['a_member' => 4, 'a_admin' => 4, 'a_cross_admin' => 2, 'a_inactive' => 1];

    /** @var list<array{route: \Illuminate\Routing\Route, method: string, uri: string, permission: ?string, app: ?string, middleware: list<string>}> */
    private array $routes = [];

    private RequestPlans $plans;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->routes = array_values(TenantWorld::authenticatedRoutes());
        $this->plans = new RequestPlans($this->world);
    }

    private static function allPartitions(array $route): bool
    {
        return in_array('partition.all', $route['middleware'], true);
    }

    /**
     * The bottles admin operations that wrap the scheduler's instance-wide jobs (calculate-tides,
     * process-streaks, expire-challenges, reset-daily-limits) act on the caller's home partition
     * only over HTTP (bottles' InstanceWideJobsHomePartitionTest): a system user working in A ran
     * them for every partition - B's challenges expired (their names in the output), B's tide
     * schedules recalculated, reset and granted (reported 2026-11-30, fixed the same day). The
     * instance-wide run is the scheduler's and the console's only; these routes are judged as
     * every other route without `partition.all`.
     */
    #[Test]
    public function a_system_user_runs_the_bottles_jobs_for_its_home_partition_only(): void
    {
        $all = [];
        $operations = [
            ['expire-challenges', []], ['calculate-tides', []], ['process-streaks', []],
            ['reset-daily-limits', []], ['reset-daily-limits', ['force' => true]], ['reset-daily-limits', ['grant_now' => true]],
        ];
        foreach ($operations as [$operation, $body]) {
            [$status, $findings] = $this->sendAndJudge('system', 'POST', "api/bottles/admin/{$operation}", $body, ['X-Partition-ID' => TenantWorld::A]);
            $this->assertSame(200, $status, $operation.' '.json_encode($body));
            array_push($all, ...$findings);
        }
        $this->assertSame([], $all, implode("\n", $all));
    }

    /** @return \Eris\Generator a request plan: [route index, path kinds, steer, arrays, loud, search, random table] */
    private function plansGenerator()
    {
        return Generators::tuple(
            Generators::choose(0, count($this->routes) - 1),
            Generators::vector(4, Generators::frequency([5, Generators::constant('b')], [3, Generators::constant('a')], [1, Generators::constant('junk')], [1, Generators::constant('rb')])),
            Generators::bool(),
            Generators::frequency([5, Generators::constant(false)], [1, Generators::constant(true)]),
            Generators::frequency([6, Generators::constant(null)], [1, Generators::elements('header', 'conflict', 'body', 'query', 'own-header')]),
            Generators::bool(),
            Generators::elements(...$this->world->genericTables())
        );
    }

    /** @return array{0: array, 1: array{uri: string, body: ?array, headers: array}} */
    private function request(array $plan): array
    {
        [$index, $kinds, $steer, $arrays, $loud, $search, $table] = $plan;
        $route = $this->routes[$index];
        $path = [];
        foreach ($route['route']->parameterNames() as $i => $name) {
            $kind = $kinds[$i % 4];
            $path[$name] = $kind === 'rb' ? 'rb:'.$table : $kind;
        }

        return [$route, $this->plans->build($route, $path, ['steer' => $steer, 'arrays' => $arrays, 'loud' => $loud, 'search' => $search])];
    }

    private function judge(string $actor, array $route, array $req, bool $mayCross, string $planLabel): void
    {
        $headers = $req['headers'];
        if ($actor === 'system') {
            // working in A: a system user may select B (X-Partition-ID = B), and then works in B,
            // so the header refusals the plan may carry are the A-side actors' concern
            unset($headers['X-Partition']);
            $headers['X-Partition-ID'] = TenantWorld::A;
        }
        [, $findings] = $this->sendAndJudge($actor, $route['method'], $req['uri'], $req['body'], $headers, $mayCross,
            "{$actor} {$route['method']} /{$req['uri']} body ".substr((string) json_encode($req['body']), 0, 200)." headers ".json_encode($headers)." [{$planLabel}]");
        $this->assertSame([], $findings, implode("\n", $findings));
    }

    #[Test]
    public function the_world_holds_a_row_of_every_type_in_both_partitions(): void
    {
        $this->assertSame([], $this->world->seedFailures, 'tables the generic seeder could not fill: '.json_encode($this->world->seedFailures));
        $partitioned = array_filter($this->world->genericTables(), fn ($t) => $this->world->hasPartitionColumn($t));
        $this->assertGreaterThan(150, count($partitioned), 'every module\'s tables are migrated');
        foreach ($this->world->genericTables() as $table) {
            foreach ([TenantWorld::A, TenantWorld::B] as $p) {
                $this->assertArrayHasKey($p.'|'.$table, $this->world->seeded, "{$table} has a row in ".($p === TenantWorld::A ? 'A' : 'B'));
            }
        }
        $this->assertGreaterThan(700, count($this->routes), 'every module package\'s routes are loaded');
        // foreign keys are enforced (every row above went in with them on) and each names its own partition's parent
        $this->assertGreaterThan(90, $this->world->foreignKeyCount(), 'the schema\'s declared foreign keys are read');
        $this->assertSame([], $this->world->crossPartitionParents(), 'seeded rows whose foreign key names the other partition\'s row');
    }

    #[Test]
    public function requests_from_partition_a_never_reach_partition_b(): void
    {
        $weighted = [];
        foreach (self::ACTORS as $actor => $weight) {
            $weighted[] = [$weight, Generators::constant($actor)];
        }
        $this->property(300)->forAll(Generators::frequency(...$weighted), $this->plansGenerator())
            ->then(function (string $actor, array $plan) {
                [$route, $req] = $this->request($plan);
                $this->judge($actor, $route, $req, false, json_encode($plan));
            });
    }

    #[Test]
    public function a_system_user_working_in_a_sees_b_only_on_partition_all_routes(): void
    {
        $this->property(150)->forAll($this->plansGenerator())
            ->then(function (array $plan) {
                [$route, $req] = $this->request($plan);
                $this->judge('system', $route, $req, self::allPartitions($route), json_encode($plan));
            });
    }

    /**
     * Every GET route that reads by id, as A's partition admin (who may read anything of A), with
     * B's row of the table each parameter names: nothing of B's comes back (the reads PartitionScope
     * guards). Normal mode, every such route.
     */
    #[Test]
    public function no_read_by_id_returns_partition_bs_record(): void
    {
        $all = [];
        $count = 0;
        foreach ($this->routes as $route) {
            $names = $route['route']->parameterNames();
            if ($route['method'] !== 'GET' || $names === []) {
                continue;
            }
            $req = $this->plans->build($route, array_fill_keys($names, 'b'), []);
            [, $findings] = $this->sendAndJudge('a_admin', 'GET', $req['uri'], null, $req['headers'], false, "a_admin GET /{$req['uri']}");
            array_push($all, ...$findings);
            $count++;
        }
        $this->assertGreaterThan(100, $count);
        $this->assertSame([], $all, implode("\n", $all));
    }

    /**
     * Every route that creates without a path parameter (POST api/<app>, ...), as the system user
     * working in A, the body naming partition_id = B (AuthenticationMiddleware lets a system user's
     * body partition through): the record lands in A, never in B (MiniAppBase::storedPartition(),
     * RecordPartitionFromServerTest). Normal mode, every such route.
     */
    #[Test]
    public function a_system_users_new_records_land_in_the_partition_it_works_in(): void
    {
        $all = [];
        $count = 0;
        foreach ($this->routes as $route) {
            if ($route['method'] !== 'POST' || $route['route']->parameterNames() !== [] || self::allPartitions($route)) {
                continue;
            }
            $req = $this->plans->build($route, [], ['loud' => 'body']);
            $headers = $req['headers'] + ['X-Partition-ID' => TenantWorld::A];
            [, $findings] = $this->sendAndJudge('system', 'POST', $req['uri'], $req['body'], $headers, false, "system POST /{$req['uri']} partition_id=B");
            array_push($all, ...$findings);
            $count++;
        }
        $this->assertGreaterThan(40, $count);
        $this->assertSame([], $all, implode("\n", $all));
    }

    /**
     * Deep mode only: every authenticated route, as each A-side actor and the system user, with
     * B's ids in every parameter, with A's ids and every reference steered to B, with mixed ids,
     * and with arrays.
     */
    #[Test]
    public function every_authenticated_route_keeps_partition_b_out(): void
    {
        if (! self::deep()) {
            $this->markTestSkipped('the exhaustive route sweep runs in deep mode (PBT_ITERATIONS set)');
        }
        $all = [];
        foreach ($this->routes as $route) {
            $names = $route['route']->parameterNames();
            $plans = [
                'b-path' => [array_fill_keys($names, 'b'), ['search' => true]],
                'steer' => [array_fill_keys($names, 'a'), ['steer' => true, 'search' => true]],
                'arrays' => [array_fill_keys($names, 'a'), ['steer' => true, 'arrays' => true]],
            ];
            if (count($names) > 1) {
                $mixed = array_fill_keys($names, 'b');
                $mixed[$names[0]] = 'a';
                $plans['a-then-b'] = [$mixed, ['steer' => true]];
                $mixed = array_fill_keys($names, 'a');
                $mixed[$names[0]] = 'b';
                $plans['b-then-a'] = [$mixed, []];
            }
            foreach ([...array_keys(self::ACTORS), 'system'] as $actor) {
                foreach ($plans as $label => [$path, $opts]) {
                    if ($actor === 'a_inactive' && $label !== 'b-path') {
                        continue;
                    }
                    $req = $this->plans->build($route, $path, $opts);
                    $headers = $req['headers'];
                    if ($actor === 'system') {
                        $headers['X-Partition-ID'] = TenantWorld::A;
                    }
                    [, $findings] = $this->sendAndJudge($actor, $route['method'], $req['uri'], $req['body'], $headers,
                        $actor === 'system' && self::allPartitions($route), "{$actor} [{$label}] {$route['method']} /{$req['uri']}");
                    array_push($all, ...$findings);
                }
            }
        }
        // stdout, not stderr (Infection stops its baseline run at the first byte on stderr)
        echo PHP_EOL.'route sweep: '.json_encode($this->stats).PHP_EOL;
        $this->assertSame([], $all, count($all)." findings:\n".implode("\n", $all));
    }
}
