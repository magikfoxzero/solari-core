<?php

namespace NewSolari\Core\Tests\Unit\Entity;

require_once __DIR__.'/../../Support/CapturesLogs.php';
require_once __DIR__.'/../../Support/RefreshDatabaseWithProbeTables.php';

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Entity\Scopes\PartitionScope;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Security\AllPartitionsForSystemUsers;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Core\Tests\Support\RefreshDatabaseWithProbeTables;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * What PartitionScope lets a query see (MUT8-CORE, 2026-12-08: the scope's mutation survivors).
 * Rows of the working partition and rows of no partition; for an authenticated caller with no
 * partition at all, nothing (and a warning naming the model, table and user); for an anonymous
 * caller with none, everything (a debug line naming the model and table: such a route must not
 * answer partitioned rows it found through the scope). A Context partition comes first and counts
 * only as a non-empty string; the column is the model's table's own, so a join cannot make it
 * ambiguous or another table's. A system user is unfiltered only where the route declares
 * `partition.all`; anyone else is scoped there too.
 */
class PartitionScopeDecisionsTest extends TestCase
{
    use CapturesLogs;
    use RefreshDatabaseWithProbeTables;

    private const WARNING = 'PartitionScope: No partition context for authenticated user, denying all data';

    private const DEBUG = 'PartitionScope: No validated partition for unauthenticated request';

    protected function probeTables(): array
    {
        return [
            'scope_probe_rows' => function (Blueprint $table) {
                $table->string('record_id')->primary();
                $table->string('partition_id')->nullable();
                $table->string('label_id')->nullable();
            },
            'scope_probe_labels' => function (Blueprint $table) {
                $table->string('record_id')->primary();
                $table->string('partition_id')->nullable();
            },
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('scope_probe_rows')->insert([
            ['record_id' => 'a1', 'partition_id' => 'p-a', 'label_id' => 'l-b'],
            ['record_id' => 'a2', 'partition_id' => 'p-a', 'label_id' => null],
            ['record_id' => 'b1', 'partition_id' => 'p-b', 'label_id' => 'l-a'],
            ['record_id' => 'n1', 'partition_id' => null, 'label_id' => null],
        ]);
        // labels in the OTHER partition than the rows naming them: a join whose filter read the
        // label's partition_id would keep the wrong rows
        DB::table('scope_probe_labels')->insert([
            ['record_id' => 'l-a', 'partition_id' => 'p-a'],
            ['record_id' => 'l-b', 'partition_id' => 'p-b'],
        ]);

        Context::forget('partition_id');
        $this->request();
        $this->captureLogs();
    }

    protected function tearDown(): void
    {
        Context::forget('partition_id');
        parent::tearDown();
    }

    public function test_a_validated_partition_shows_its_rows_and_the_rows_of_no_partition(): void
    {
        $this->request(validated: 'p-a');

        $this->assertSame(['a1', 'a2', 'n1'], $this->visible());
        $this->assertNotLogged(self::WARNING);
        $this->assertNotLogged(self::DEBUG);
    }

    public function test_the_filter_reads_the_models_own_table_in_a_join(): void
    {
        $this->request(validated: 'p-a');

        $ids = ScopeProbeRow::query()
            ->join('scope_probe_labels', 'scope_probe_labels.record_id', '=', 'scope_probe_rows.label_id')
            ->orderBy('scope_probe_rows.record_id')
            ->pluck('scope_probe_rows.record_id')
            ->all();

        // a1 is p-a's (its label p-b's): kept; b1 is p-b's (its label p-a's): not
        $this->assertSame(['a1'], $ids);
    }

    public function test_an_authenticated_user_without_any_partition_sees_nothing_and_it_is_logged(): void
    {
        Auth::setUser($this->user('u-nowhere', null));

        $this->assertSame([], $this->visible(), 'not even the rows of no partition');
        $this->assertLoggedOnce('warning', self::WARNING, [
            'model' => ScopeProbeRow::class,
            'table' => 'scope_probe_rows',
            'user_id' => 'u-nowhere',
        ]);
        $this->assertNotLogged(self::DEBUG);
    }

    public function test_an_anonymous_request_without_a_partition_is_not_filtered_and_it_is_logged(): void
    {
        $this->assertSame(['a1', 'a2', 'b1', 'n1'], $this->visible());
        $this->assertLoggedOnce('debug', self::DEBUG, [
            'model' => ScopeProbeRow::class,
            'table' => 'scope_probe_rows',
        ]);
        $this->assertNotLogged(self::WARNING);
    }

    public function test_an_authenticated_user_without_a_validated_partition_works_in_their_home(): void
    {
        Auth::setUser($this->user('u-home-b', 'p-b'));

        $this->assertSame(['b1', 'n1'], $this->visible());
    }

    public function test_a_context_partition_comes_before_the_validated_one(): void
    {
        $this->request(validated: 'p-a');
        Context::add('partition_id', 'p-b');

        $this->assertSame(['b1', 'n1'], $this->visible());
    }

    public function test_an_empty_context_partition_is_no_partition_and_nothing_else_is_asked(): void
    {
        // the validated request partition and the user's home are not consulted once the Context
        // names the key: an authenticated caller with an empty one sees nothing
        $this->request(validated: 'p-a');
        Auth::setUser($this->user('u-home-a', 'p-a'));
        Context::add('partition_id', '');

        $this->assertSame([], $this->visible());
        $this->assertLoggedOnce('warning', self::WARNING, ['user_id' => 'u-home-a']);
    }

    public function test_a_context_partition_that_is_not_a_string_is_no_partition(): void
    {
        Auth::setUser($this->user('u-home-a', 'p-a'));
        Context::add('partition_id', 7);

        $this->assertSame([], $this->visible());
    }

    public function test_an_anonymous_job_with_an_empty_context_partition_is_not_filtered(): void
    {
        Context::add('partition_id', '');

        $this->assertSame(['a1', 'a2', 'b1', 'n1'], $this->visible());
        $this->assertLoggedOnce('debug', self::DEBUG);
    }

    public function test_a_system_user_sees_every_partition_only_where_the_route_declares_it(): void
    {
        Auth::setUser($this->user('u-system', 'p-a', system: true));

        $this->request(validated: 'p-b', allPartitions: true);
        $this->assertSame(['a1', 'a2', 'b1', 'n1'], $this->visible());

        $this->request(validated: 'p-b');
        $this->assertSame(['b1', 'n1'], $this->visible(), 'its working partition on any other route');
    }

    public function test_a_regular_user_stays_in_their_partition_on_a_route_that_declares_all(): void
    {
        $this->request(validated: 'p-a', allPartitions: true);
        Auth::setUser($this->user('u-regular', 'p-a'));

        $this->assertSame(['a1', 'a2', 'n1'], $this->visible());
    }

    /** @return list<string> */
    private function visible(): array
    {
        return ScopeProbeRow::query()->orderBy('record_id')->pluck('record_id')->all();
    }

    private function request(?string $validated = null, bool $allPartitions = false): void
    {
        $request = Request::create('/api/scope-probe', 'GET');
        if ($validated !== null) {
            $request->attributes->set(PartitionContext::ATTRIBUTE, $validated);
        }
        if ($allPartitions) {
            $request->attributes->set(AllPartitionsForSystemUsers::ATTRIBUTE, true);
        }
        $this->app->instance('request', $request);
    }

    private function user(string $id, ?string $home, bool $system = false): IdentityUser
    {
        $user = new IdentityUser;
        $user->forceFill(['record_id' => $id, 'partition_id' => $home, 'is_system_user' => $system, 'is_active' => true]);

        return $user;
    }
}

class ScopeProbeRow extends Model
{
    protected $table = 'scope_probe_rows';

    protected $primaryKey = 'record_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::addGlobalScope(PartitionScope::SCOPE_NAME, new PartitionScope);
    }
}
