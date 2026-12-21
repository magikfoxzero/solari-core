<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

require_once __DIR__.'/../../Support/CapturesLogs.php';
require_once __DIR__.'/../../Support/ContractUser.php';
require_once __DIR__.'/../../Support/RefreshDatabaseWithProbeTables.php';

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\RecordGoneException;
use NewSolari\Core\Http\BaseController;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Http\Traits\MiniAppControllerTrait;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Core\Tests\Support\RefreshDatabaseWithProbeTables;
use Tests\TestCase;

/**
 * An update that loses a race with a soft delete answers 404 and stores nothing (DECISIONS-8C, owner
 * 2026-12-13; verification/tla/updatedelete; /opt/projects/NEWSOLARI-work/d8c-d/HELPER.md).
 *
 * - SoftDeletes::freshIfLive() / lockIfLive(): the row as stored now, or null once it is purged or
 *   soft-deleted; read without the global scopes, as fresh(); a new instance; lockIfLive() FOR UPDATE.
 * - MiniAppBase::updateDataItem() (the backstop): a record deleted since the caller read it is refused
 *   under the row lock with RecordGoneException('Item not found'), nothing written; the locking read,
 *   the check and the write are one transaction of its own (a savepoint inside the caller's).
 * - MiniAppControllerTrait::updateWithPlugin(): a delete before the write or after it answers the
 *   action's own 404 body, {value: false, result: 'Item not found', code: 404}; before, fresh() found
 *   the soft-deleted row (it drops the global scopes) and answered 200 with it.
 *
 * A delete "after the write" runs once from the record's 'saved' event and "before the write" once from
 * its 'retrieved' event (the action's own find()), each through the plugin's real delete on an instance
 * of its own, as another request would (MiniAppBase::deleteDataItem(): a soft delete by the owner).
 */
class MiniAppUpdateLosesToADeleteTest extends TestCase
{
    use CapturesLogs;
    use RefreshDatabaseWithProbeTables;

    private const ID = 'race-item-1';

    private const TABLE = 'race_probe_items';

    /**
     * The probe table is made before the test's transaction begins and dropped after it rolls back
     * (RefreshDatabaseWithProbeTables): made inside it, on MySQL (DDL commits implicitly) the test ran
     * without one, and the backstop's refusal failed rolling back its savepoint ("SAVEPOINT trans2 does
     * not exist") - a fixture's artifact; under a request the savepoint is there.
     */
    protected function probeTables(): array
    {
        return [self::TABLE => function (Blueprint $table) {
            $table->string('record_id')->primary();
            $table->string('partition_id')->nullable();
            $table->string('parent_id')->nullable();
            $table->string('name');
            $table->boolean('is_public')->default(false);
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->boolean('deleted')->default(false);
            $table->string('deleted_by')->nullable();
            $table->string('source_plugin')->nullable();
            $table->string('source_record_id')->nullable();
            $table->timestamps();
        }];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $request = Request::create('/api/race-probes', 'PUT');
        $request->attributes->set(PartitionContext::ATTRIBUTE, 'p-a');
        $this->app->instance('request', $request);
    }

    // ---- the helper -----------------------------------------------------------------------------

    public function test_fresh_if_live_is_the_row_as_stored_now_and_null_once_it_is_purged_or_soft_deleted(): void
    {
        $parent = $this->stored('race-parent'); // the request's partition: the relation's query keeps its scopes
        $item = $this->stored(self::ID, 'p-b', parentId: $parent->record_id);
        DB::table('race_probe_items')->where('record_id', self::ID)->update(['name' => 'Changed meanwhile']);

        $fresh = $item->freshIfLive(['parent']);
        $this->assertInstanceOf(RaceProbeItem::class, $fresh);
        $this->assertNotSame($item, $fresh, 'a new instance');
        $this->assertSame('Changed meanwhile', $fresh->name, 'as stored now, though another partition than the request\'s');
        $this->assertSame('Original', $item->name, 'the record it was called on is not changed');
        $this->assertTrue($fresh->relationLoaded('parent'));
        $this->assertSame('race-parent', $fresh->parent?->record_id);

        DB::table('race_probe_items')->where('record_id', self::ID)->update(['deleted' => true]);
        $this->assertNull($item->freshIfLive(), 'soft-deleted');
        $this->assertNull($item->lockIfLive(), 'soft-deleted, under the lock');

        DB::table('race_probe_items')->where('record_id', self::ID)->delete();
        $this->assertNull($item->freshIfLive(), 'purged');
        $this->assertNull($item->lockIfLive(), 'purged, under the lock');

        $this->assertNull((new RaceProbeItem(['name' => 'Never saved']))->freshIfLive(), 'never stored');
        $this->assertNull((new RaceProbeItem(['name' => 'Never saved']))->lockIfLive(), 'never stored, under the lock');
    }

    public function test_lock_if_live_reads_the_same_row_for_update(): void
    {
        $parent = $this->stored('race-parent');
        $item = $this->stored(self::ID, 'p-b', parentId: $parent->record_id);
        DB::table('race_probe_items')->where('record_id', self::ID)->update(['name' => 'Changed meanwhile']);
        $reads = $this->watchReads();

        $locked = DB::transaction(static fn () => $item->lockIfLive(['parent']));

        $this->assertInstanceOf(RaceProbeItem::class, $locked);
        $this->assertNotSame($item, $locked);
        $this->assertSame('Changed meanwhile', $locked->name);
        $this->assertSame('Original', $item->name);
        $this->assertSame('race-parent', $locked->parent?->record_id);
        $this->assertCount(1, $reads(), 'one read of the row (the parent is the relation\'s own query)');
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->assertStringEndsWith('for update', $reads()[0]['sql'], 'the row is locked');
        } else {
            $this->assertStringNotContainsString('for update', $reads()[0]['sql'], 'SQLite compiles no lock clause');
        }
    }

    // ---- the backstop: MiniAppBase::updateDataItem() --------------------------------------------

    public function test_an_update_of_a_record_soft_deleted_since_it_was_read_is_refused_and_writes_nothing(): void
    {
        $item = $this->stored(self::ID);
        DB::table('race_probe_items')->where('record_id', self::ID)->update(['deleted' => true, 'deleted_by' => 'u-other']);

        try {
            $this->plugin()->updateDataItem($item, ['name' => 'Late'], $this->owner());
            $this->fail('the update of a deleted record was not refused');
        } catch (RecordGoneException $e) {
            $this->assertSame('Item not found', $e->getMessage());
            $this->assertSame(404, $e->getStatusCode());
        }

        $row = DB::table('race_probe_items')->where('record_id', self::ID)->first();
        $this->assertNotNull($row);
        $this->assertSame('Original', $row->name, 'nothing written');
        $this->assertNull($row->updated_by);
        $this->assertTrue((bool) $row->deleted);
    }

    public function test_an_update_of_a_record_purged_since_it_was_read_is_refused(): void
    {
        $item = $this->stored(self::ID);
        DB::table('race_probe_items')->where('record_id', self::ID)->delete();

        $this->expectException(RecordGoneException::class);
        $this->plugin()->updateDataItem($item, ['name' => 'Late'], $this->owner());
    }

    /** @return array<string, array{0: bool}> [purged (else soft-deleted)] */
    public static function goneKinds(): array
    {
        return ['soft-deleted' => [false], 'purged' => [true]];
    }

    /**
     * A record gone under the update is a normal outcome of the race (another request's delete came
     * first), answered 404: logged at info, with the plugin, the record and the user, and not as the
     * error 'Failed to update data item' it was (owner's decision of 2026-12-13, item 3: the
     * RecordGoneException rethrown before the catch that logs).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('goneKinds')]
    public function test_an_update_refused_because_the_record_is_gone_is_logged_as_info_not_as_an_error(bool $purged): void
    {
        $item = $this->stored(self::ID);
        $gone = DB::table('race_probe_items')->where('record_id', self::ID);
        $purged ? $gone->delete() : $gone->update(['deleted' => true]);
        $this->captureLogs();

        try {
            $this->plugin()->updateDataItem($item, ['name' => 'Late'], $this->owner());
            $this->fail('the update of a gone record was not refused');
        } catch (RecordGoneException) {
        }

        $this->assertSame([], $this->loggedMessages('error'), 'no error');
        $this->assertSame(['Data item update refused: the item is gone'], $this->loggedMessages('info'));
        $this->assertLoggedOnce('info', 'Data item update refused: the item is gone', [
            'plugin' => 'race-probe-mini-app', 'entity_id' => self::ID, 'user_id' => 'u-owner',
        ]);
    }

    public function test_any_other_failure_of_an_update_is_still_logged_as_an_error_and_rethrown(): void
    {
        $item = $this->stored(self::ID);
        $this->captureLogs();

        try {
            $this->plugin()->updateDataItem($item, ['name' => str_repeat('x', 51)], $this->owner());
            $this->fail('an invalid update was not refused');
        } catch (\Illuminate\Validation\ValidationException) {
        }

        $this->assertLoggedOnce('error', 'Failed to update data item', [
            'plugin' => 'race-probe-mini-app', 'entity_id' => self::ID, 'user_id' => 'u-owner',
        ]);
        $this->assertSame([], $this->loggedMessages('info'));
    }

    /**
     * The locking read, the check and the write are ONE transaction, begun by updateDataItem() itself: a
     * FOR UPDATE under autocommit ends with its statement, and the delete could land before the write.
     * Under RefreshDatabase every test already runs inside a transaction, so a second connection could
     * not tell the difference; what can is the level: the read and the write must run one level above
     * the caller's, in the one transaction the call begins. Without DB::transaction() both run at the
     * caller's level and no transaction begins.
     */
    public function test_the_locking_read_the_check_and_the_write_are_one_transaction_of_the_update(): void
    {
        $item = $this->stored(self::ID);
        $level = DB::transactionLevel();
        $begun = 0;
        Event::listen(TransactionBeginning::class, function () use (&$begun): void {
            $begun++;
        });
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            if (str_contains($query->sql, 'race_probe_items')) {
                $statements[] = ['sql' => $query->sql, 'level' => DB::transactionLevel()];
            }
        });

        $this->assertTrue($this->plugin()->updateDataItem($item, ['name' => 'Renamed'], $this->owner()));

        $this->assertSame(1, $begun, 'one transaction of its own');
        if (DB::connection()->getDriverName() === 'sqlite') {
            // no FOR UPDATE on SQLite: lockIfLive() takes the database's write lock first, in the same
            // transaction (WriteLock::takeFirst(); LockIfLiveTakesTheWriteLockFirstTest)
            $lock = array_shift($statements);
            $this->assertSame(['update "race_probe_items" set "record_id" = "record_id" where 0 = 1', $level + 1], [$lock['sql'] ?? null, $lock['level'] ?? null]);
        }
        $this->assertCount(2, $statements, 'the locking read, then the write');
        $this->assertStringStartsWith('select', $statements[0]['sql']);
        $this->assertStringStartsWith('update', $statements[1]['sql']);
        $this->assertSame([$level + 1, $level + 1], [$statements[0]['level'], $statements[1]['level']], 'both inside it');
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->assertStringEndsWith('for update', $statements[0]['sql']);
        }
        $this->assertSame($level, DB::transactionLevel(), 'and it is over when the update returns');
        $this->assertSame('Renamed', DB::table('race_probe_items')->where('record_id', self::ID)->value('name'));
    }

    // ---- MiniAppControllerTrait::updateWithPlugin() ---------------------------------------------

    public function test_update_answers_404_when_another_request_soft_deletes_the_item_after_the_write(): void
    {
        $this->stored(self::ID);
        $this->deleteOnceOn('saved');

        $response = $this->updateAsOwner(['name' => 'Renamed']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['value' => false, 'result' => 'Item not found', 'code' => 404], $response->getData(true));
        $row = DB::table('race_probe_items')->where('record_id', self::ID)->first();
        $this->assertNotNull($row);
        $this->assertSame('Renamed', $row->name, 'the write came first');
        $this->assertTrue((bool) $row->deleted, 'then the delete');
    }

    public function test_update_answers_404_and_writes_nothing_when_another_request_soft_deletes_the_item_before_the_write(): void
    {
        $this->stored(self::ID);
        $this->deleteOnceOn('retrieved');
        $this->captureLogs();

        $response = $this->updateAsOwner(['name' => 'Renamed']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['value' => false, 'result' => 'Item not found', 'code' => 404], $response->getData(true), 'the action\'s own body, not the handler\'s');
        $row = DB::table('race_probe_items')->where('record_id', self::ID)->first();
        $this->assertNotNull($row);
        $this->assertSame('Original', $row->name, 'nothing written');
        $this->assertTrue((bool) $row->deleted);
        $this->assertSame([], $this->loggedMessages('error'), 'a race lost to a delete is no error (owner, 2026-12-13, item 3)');
    }

    public function test_update_of_a_live_item_answers_200_with_what_it_wrote(): void
    {
        $this->stored(self::ID);

        $response = $this->updateAsOwner(['name' => 'Renamed']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('"name":"Renamed"', (string) $response->getContent());
        $this->assertSame('Renamed', DB::table('race_probe_items')->where('record_id', self::ID)->value('name'));
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /** Another request's delete, once, from the item's $event, through the plugin's real delete. */
    private function deleteOnceOn(string $event): void
    {
        $done = false;
        Event::listen('eloquent.'.$event.': '.RaceProbeItem::class, function (RaceProbeItem $item) use (&$done): void {
            if ($done) {
                return;
            }
            $done = true;
            $this->plugin()->deleteDataItem(RaceProbeItem::withoutGlobalScopes()->findOrFail($item->getKey()), $this->owner());
        });
    }

    /** @return \Closure(): list<array{sql: string}> the reads of race_probe_items' own rows by key */
    private function watchReads(): \Closure
    {
        $reads = [];
        DB::listen(function ($query) use (&$reads): void {
            if (str_starts_with($query->sql, 'select') && (str_contains($query->sql, 'from "race_probe_items"') || str_contains($query->sql, 'from `race_probe_items`'))) {
                if (in_array(self::ID, $query->bindings, true)) {
                    $reads[] = ['sql' => $query->sql];
                }
            }
        });

        return static function () use (&$reads): array {
            return $reads;
        };
    }

    private function updateAsOwner(array $fields): JsonResponse
    {
        $plugin = $this->plugin();
        $controller = new class extends BaseController
        {
            use MiniAppControllerTrait;

            public MiniAppBase $plugin;

            public function update(Request $request, string $id): JsonResponse
            {
                return $this->updateWithPlugin($request, $id, $this->plugin, 'updateDataItem');
            }
        };
        $controller->plugin = $plugin;

        $request = Request::create('/api/race-probes/'.self::ID, 'PUT', $fields);
        $request->attributes->set('authenticated_user', $this->owner());
        $request->attributes->set(PartitionContext::ATTRIBUTE, 'p-a');

        return $controller->update($request, self::ID);
    }

    private function owner(): ContractUser
    {
        return new ContractUser('u-owner', 'p-a');
    }

    private function stored(string $id, string $partition = 'p-a', ?string $parentId = null): RaceProbeItem
    {
        DB::table('race_probe_items')->insert([
            'record_id' => $id, 'partition_id' => $partition, 'parent_id' => $parentId, 'name' => 'Original',
            'created_by' => 'u-owner', 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $item = RaceProbeItem::withoutGlobalScopes()->find($id);
        $this->assertInstanceOf(RaceProbeItem::class, $item);

        return $item;
    }

    private function plugin(): MiniAppBase
    {
        return new class extends MiniAppBase
        {
            protected $pluginId = 'race-probe-mini-app';

            protected $pluginName = 'Race probes';

            public function getDataModel(): string
            {
                return RaceProbeItem::class;
            }

            public function getValidationRules(): array
            {
                return [
                    'partition_id' => 'sometimes|string|max:36',
                    'name' => 'required|string|max:50',
                    'is_public' => 'boolean',
                    'created_by' => 'sometimes|string|max:36',
                    'updated_by' => 'nullable|string|max:36',
                ];
            }
        };
    }
}

class RaceProbeItem extends BaseEntity
{
    protected $table = 'race_probe_items';

    protected $fillable = ['record_id', 'partition_id', 'parent_id', 'name', 'is_public', 'created_by', 'updated_by', 'source_plugin', 'source_record_id'];

    protected $casts = ['is_public' => 'boolean'];

    /** @return BelongsTo<RaceProbeItem, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id', 'record_id');
    }
}
