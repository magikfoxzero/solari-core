<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

require_once __DIR__.'/../../Support/ContractUser.php';

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Database\WriteLock;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Tests\Support\ContractUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * lockIfLive() on a FILE SQLite database with the config's own settings (WAL, DEFERRED): it takes the
 * database's write lock first (WriteLock::takeFirst()), so between the backstop's read and its UPDATE
 * (MiniAppBase::updateDataItem(), from the model's 'saving' event) another connection cannot commit, and
 * the update is stored. Without it the read only opened a snapshot: the other connection committed, and
 * the UPDATE failed at once ("database is locked", SQLITE_BUSY_SNAPSHOT), a 500 in every core-trait
 * module, outermost or nested in a module's transaction (REVIEW8C-D F1, its probe
 * review8c-d/probe_sqlite_live adapted: in one process the other connection cannot wait for the lock, so
 * it gives up after its own busy_timeout of 100 ms where a real request would wait).
 */
class LockIfLiveTakesTheWriteLockFirstTest extends TestCase
{
    private string $file;

    /** What the other connection's write in the window met. */
    private ?string $other = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = storage_path('framework/d8cd_writelock_'.getmypid().'.sqlite');
        @unlink($this->file);
        touch($this->file);
        $base = config('database.connections.sqlite');
        $base = array_merge(is_array($base) ? $base : [], ['database' => $this->file, 'url' => null]);
        config(['database.connections.wl_a' => $base, 'database.connections.wl_b' => array_merge($base, ['busy_timeout' => 100])]);
        DB::setDefaultConnection('wl_a');
        Schema::connection('wl_a')->create('wl_items', function (Blueprint $t) {
            $t->string('record_id')->primary();
            $t->string('partition_id')->nullable();
            $t->string('name');
            $t->boolean('is_public')->default(false);
            $t->string('created_by')->nullable();
            $t->string('updated_by')->nullable();
            $t->boolean('deleted')->default(false);
            $t->string('deleted_by')->nullable();
            $t->string('source_plugin')->nullable();
            $t->string('source_record_id')->nullable();
            $t->timestamps();
        });
        Schema::connection('wl_a')->create('wl_other', function (Blueprint $t) {
            $t->string('id')->primary();
        });
        DB::connection('wl_a')->table('wl_items')->insert([
            'record_id' => 'i1', 'partition_id' => 'p-a', 'name' => 'Original', 'created_by' => 'u-owner',
            'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $request = Request::create('/api/wl', 'PUT');
        $request->attributes->set(PartitionContext::ATTRIBUTE, 'p-a');
        $this->app->instance('request', $request);
    }

    protected function tearDown(): void
    {
        DB::purge('wl_a');
        DB::purge('wl_b');
        @unlink($this->file);
        @unlink($this->file.'-wal');
        @unlink($this->file.'-shm');
        parent::tearDown();
    }

    /** @return array<string, array{0: bool}> */
    public static function callers(): array
    {
        return [
            'the backstop as the outermost transaction' => [false],
            'nested in a module\'s transaction around updateDataItem()' => [true],
        ];
    }

    #[Test]
    #[DataProvider('callers')]
    public function test_no_other_connection_commits_between_the_backstops_read_and_its_write_and_the_update_is_stored(bool $nested): void
    {
        $done = false;
        WlItem::saving(function () use (&$done): void {
            if ($done) {
                return;
            }
            $done = true;
            try {
                DB::connection('wl_b')->table('wl_other')->insert(['id' => 'x']); // another request's write
                $this->other = 'committed';
            } catch (QueryException $e) {
                $this->other = str_contains($e->getMessage(), 'database is locked') ? 'waits for the lock' : $e->getMessage();
            }
        });
        $item = WlItem::withoutGlobalScopes()->find('i1');
        $this->assertInstanceOf(WlItem::class, $item);
        $update = fn (): bool => $this->plugin()->updateDataItem($item, ['name' => 'Renamed'], new ContractUser('u-owner', 'p-a'));

        $stored = $nested ? DB::connection('wl_a')->transaction($update) : $update();

        $other = DB::connection('wl_b');
        $other->table('wl_other')->insert(['id' => 'after']); // the lock ends with the transaction
        $journal = $other->selectOne('pragma journal_mode');
        $this->assertSame(
            [true, 'Renamed', 'waits for the lock', ['after'], 'wal'],
            [$stored, $other->table('wl_items')->value('name'), $this->other, $other->table('wl_other')->pluck('id')->all(), is_object($journal) ? ($journal->journal_mode ?? null) : null],
        );
    }

    #[Test]
    public function test_on_sqlite_the_lock_is_a_write_that_matches_no_row_before_the_read_and_on_mysql_there_is_none(): void
    {
        $item = WlItem::withoutGlobalScopes()->find('i1');
        $this->assertInstanceOf(WlItem::class, $item);

        $sqlite = array_column(DB::connection('wl_a')->pretend(static fn () => $item->lockIfLive()), 'query');
        $item->setConnection('mysql');
        $mysql = array_column(DB::connection('mysql')->pretend(static fn () => WriteLock::takeFirst($item)), 'query');

        $this->assertSame(['update "wl_items" set "record_id" = "record_id" where 0 = 1', 'select * from "wl_items" where "wl_items"."record_id" = \'i1\' limit 1'], $sqlite);
        $this->assertSame([], $mysql);
    }

    private function plugin(): MiniAppBase
    {
        return new class extends MiniAppBase
        {
            protected $pluginId = 'wl-mini-app';

            protected $pluginName = 'Wl';

            public function getDataModel(): string
            {
                return WlItem::class;
            }

            public function getValidationRules(): array
            {
                return ['name' => 'required|string|max:50', 'updated_by' => 'nullable|string|max:36'];
            }
        };
    }
}

class WlItem extends BaseEntity
{
    protected $table = 'wl_items';

    protected $fillable = ['record_id', 'partition_id', 'name', 'is_public', 'created_by', 'updated_by', 'source_plugin', 'source_record_id'];
}
