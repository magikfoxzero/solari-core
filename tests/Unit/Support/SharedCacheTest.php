<?php

namespace NewSolari\Core\Tests\Unit\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\CoreServiceProvider;
use NewSolari\Core\Module\ModuleRegistry;
use NewSolari\Core\Security\TokenRevocation;
use NewSolari\Core\Services\ChannelRegistry;
use NewSolari\Core\Support\SharedCache;
use Tests\TestCase;

/**
 * Admin changes are invalidated with Cache::forget() in the app that made them, but every app has
 * its own cache key prefix, so the other apps kept their copies until the TTL ran out (module
 * status and websocket_channels: 300 s). SharedCache and the registries that use it keep these
 * values under one prefix for every app.
 *
 * "Apps" are simulated as in TokenRevocationTest: one database cache table, a different per-app
 * prefix (the production shape: one Valkey, one REDIS_PREFIX, per-app CACHE_PREFIX). Each app gets
 * new registry instances, as each app process has its own.
 *
 * The table is this test's own: on a connection of its own, an in-memory SQLite database each
 * test's application starts empty, so a test reads only entries it wrote. It was in the suite's
 * database, shared with every other test: on MySQL (--db=mysql) entries committed there by other
 * tests (tests without RefreshDatabase; the CREATE TABLE itself ends RefreshDatabase's transaction)
 * were read as this test's - a channel map already naming fx.room made register() skip its row.
 */
class SharedCacheTest extends TestCase
{
    use RefreshDatabase;

    private const CONNECTION = 'shared_cache_test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.'.self::CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        Schema::connection(self::CONNECTION)->create('solari_test_cache', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration');
        });
    }

    private function bootAs(string $appPrefix): void
    {
        config([
            'cache.default' => 'db',
            'cache.prefix' => $appPrefix,
            'cache.stores.db' => ['driver' => 'database', 'table' => 'solari_test_cache', 'connection' => self::CONNECTION, 'lock_connection' => self::CONNECTION],
            'cache.stores.'.TokenRevocation::STORE => null,
        ]);
        CoreServiceProvider::defineSharedCacheStore();
        app('cache')->forgetDriver(['db', TokenRevocation::STORE]);
    }

    // ------------------------------------------------------------------ the registries

    public function test_a_module_status_change_made_in_core_reaches_a_service_at_once(): void
    {
        DB::table('core_modules')->insert([
            'id' => 'fxmod', 'name' => 'FX', 'version' => '1.0.0', 'type' => 'mini-app', 'status' => 'enabled',
            'table_prefix' => 'fxmod_', 'installed_at' => now(), 'updated_at' => now(),
        ]);

        $this->bootAs('notes_cache_');
        $this->assertTrue((new ModuleRegistry)->isEnabled('fxmod'));

        DB::table('core_modules')->where('id', 'fxmod')->update(['status' => 'disabled']);
        $this->bootAs('solari-webos-cache-');
        (new ModuleRegistry)->clearCache('fxmod');

        $this->bootAs('notes_cache_');
        $this->assertFalse((new ModuleRegistry)->isEnabled('fxmod'), 'the service kept its own copy of the old status');
    }

    public function test_a_channel_registered_in_one_app_is_seen_by_every_app(): void
    {
        $this->bootAs('websocket_cache_');
        $this->assertFalse((new ChannelRegistry)->has('fx.room'));

        $this->bootAs('chat_service_cache_');
        (new ChannelRegistry)->register('fx.room', ['type' => 'presence', 'auth' => 'http://chat/x'], 'chat');

        $this->bootAs('websocket_cache_');
        $this->assertSame('http://chat/x', (new ChannelRegistry)->get('fx.room')['auth'] ?? null,
            'the websocket service kept its own copy of the channel list');
    }

    public function test_a_channel_unregistered_in_one_app_is_gone_in_every_app(): void
    {
        $this->bootAs('chat_service_cache_');
        (new ChannelRegistry)->register('fx.room', ['type' => 'presence', 'auth' => 'http://chat/x'], 'chat');

        $this->bootAs('websocket_cache_');
        $this->assertTrue((new ChannelRegistry)->has('fx.room'));

        $this->bootAs('chat_service_cache_');
        (new ChannelRegistry)->unregister('fx.room');

        $this->bootAs('websocket_cache_');
        $this->assertFalse((new ChannelRegistry)->has('fx.room'));
    }

    public function test_module_clear_cache_in_one_app_clears_statuses_for_every_app(): void
    {
        DB::table('core_modules')->insert([
            'id' => 'fxmod', 'name' => 'FX', 'version' => '1.0.0', 'type' => 'mini-app', 'status' => 'enabled',
            'table_prefix' => 'fxmod_', 'installed_at' => now(), 'updated_at' => now(),
        ]);
        $this->bootAs('notes_cache_');
        $this->assertTrue((new ModuleRegistry)->isEnabled('fxmod'));

        // an operator edits the row by hand, then clears the caches from any one app
        DB::table('core_modules')->where('id', 'fxmod')->update(['status' => 'disabled']);
        $this->bootAs('solari-webos-cache-');
        $this->artisan('module:clear-cache')->assertSuccessful();

        $this->bootAs('notes_cache_');
        $this->assertFalse((new ModuleRegistry)->isEnabled('fxmod'));
    }

    public function test_the_registries_store_plain_data(): void
    {
        DB::table('core_modules')->insert([
            'id' => 'fxmod', 'name' => 'FX', 'version' => '1.0.0', 'type' => 'mini-app', 'status' => 'enabled',
            'table_prefix' => 'fxmod_', 'installed_at' => now(), 'updated_at' => now(),
        ]);
        $this->bootAs('notes_cache_');
        (new ModuleRegistry)->isEnabled('fxmod');
        (new ChannelRegistry)->register('fx.room', ['type' => 'presence', 'auth' => 'http://chat/x'], 'chat');
        (new ChannelRegistry)->all();

        $this->assertSame('enabled', SharedCache::store()->get('module_status:fxmod'));
        // this test's channel, and every entry plain data. Not the whole table: on a MySQL suite
        // database (--db=mysql) websocket_channels also holds what each app boot registered
        // (chat.room, bottles.penpal, ...); SQLite's in-memory database starts empty.
        $channels = SharedCache::store()->get('websocket_channels');
        $this->assertIsArray($channels);
        $this->assertSame(['type' => 'presence', 'auth' => 'http://chat/x'], $channels['fx.room'] ?? null);
        foreach ($channels as $name => $channel) {
            $this->assertIsString($name);
            $this->assertIsArray($channel);
            foreach ($channel as $key => $value) {
                $this->assertTrue($value === null || is_scalar($value), "{$name}.{$key}: plain data");
            }
        }
    }

    /**
     * What another app or release stored under a registry's key is checked before it is used: a
     * value of another shape is a miss, recomputed and replaced. remember() returned it as the
     * callback's type: a string under websocket_channels was a TypeError at ChannelRegistry::all()'s
     * array return (every broadcasting auth a 500), a list under module_status the "unknown" status.
     */
    public function test_a_registry_value_of_another_shape_is_a_miss(): void
    {
        DB::table('core_modules')->insert([
            'id' => 'fxmod', 'name' => 'FX', 'version' => '1.0.0', 'type' => 'mini-app', 'status' => 'disabled',
            'table_prefix' => 'fxmod_', 'installed_at' => now(), 'updated_at' => now(),
        ]);
        $this->bootAs('notes_cache_');
        // the table's channels: this test's, and on a MySQL suite database also those every app
        // boot registered (see test_the_registries_store_plain_data)
        (new ChannelRegistry)->register('fx.room', ['type' => 'presence', 'auth' => 'http://chat/x'], 'chat');
        $room = ['type' => 'presence', 'auth' => 'http://chat/x'];
        SharedCache::store()->put('websocket_channels', 'not a channel map', 60);
        SharedCache::store()->put('module_status:fxmod', ['enabled'], 60);

        $this->assertSame($room, (new ChannelRegistry)->all()['fx.room'] ?? null, 'the miss is read again from websocket_channels');
        $this->assertFalse((new ModuleRegistry)->isEnabled('fxmod'), 'the stored list was taken for no status (enabled by default)');
        $this->assertSame('disabled', SharedCache::store()->get('module_status:fxmod'), 'the miss is replaced by the real value');

        // a map with a malformed entry is not the map either
        SharedCache::store()->put('websocket_channels', ['fx.room' => ['type' => 'presence']], 60);
        $this->assertSame($room, (new ChannelRegistry)->all()['fx.room'] ?? null);
    }

    // ------------------------------------------------------------------ the helper

    public function test_a_value_forgotten_in_one_app_is_recomputed_in_every_app(): void
    {
        $this->bootAs('notes_cache_');
        $this->assertSame('v1', SharedCache::remember('fx:key', 60, fn () => 'v1', self::string(...)));

        $this->bootAs('identityservice_cache_');
        $this->assertSame('v1', SharedCache::remember('fx:key', 60, fn () => 'not called', self::string(...)));
        SharedCache::forget('fx:key');

        $this->bootAs('notes_cache_');
        $this->assertSame('v2', SharedCache::remember('fx:key', 60, fn () => 'v2', self::string(...)));
    }

    /**
     * A hit is a hit only when $accept takes the stored value: what it refuses is a miss, the
     * callback's value is returned and replaces it. The stored value came back unchecked, as the
     * callback's type.
     */
    public function test_a_stored_value_accept_refuses_is_a_miss(): void
    {
        $this->bootAs('notes_cache_');
        SharedCache::store()->put('fx:flag', 'no', 60);
        $calls = 0;
        $flag = function () use (&$calls): bool {
            $calls++;

            return false;
        };
        $bool = fn (mixed $stored): ?bool => is_bool($stored) ? $stored : null;

        $this->assertFalse(SharedCache::remember('fx:flag', 60, $flag, $bool), 'the stored "no" was the answer');
        $this->assertSame(1, $calls);
        $this->assertFalse(SharedCache::store()->get('fx:flag'), 'the refused value is replaced');

        $this->assertFalse(SharedCache::remember('fx:flag', 60, $flag, $bool));
        $this->assertSame(1, $calls, 'an accepted value is a hit');
    }

    /**
     * A fill that read its data before a change, whose forget() ran between that read and the
     * store, does not keep the old value (verification/tla/iam MCOpenAppCacheFill). It was stored
     * over the invalidation for the whole TTL: an app disabled in core stayed enabled for 300 s.
     * The change is made inside the callback, after its "read": the interleaving, deterministic.
     */
    public function test_a_fill_that_raced_an_invalidation_does_not_keep_the_old_value(): void
    {
        $this->bootAs('notes_cache_');

        $value = SharedCache::remember('fx:race', 60, function (): string {
            $readBeforeTheChange = 'enabled';
            // another app commits a change and invalidates the key, in every app
            $this->bootAs('solari-webos-cache-');
            SharedCache::forget('fx:race');
            $this->bootAs('notes_cache_');

            return $readBeforeTheChange;
        }, self::string(...));

        $this->assertSame('enabled', $value, 'the request that read before the change gets what it read');
        $this->assertNull(SharedCache::store()->get('fx:race'), 'the value read before the change outlived its invalidation');
        $this->assertSame('disabled', SharedCache::remember('fx:race', 60, fn () => 'disabled', self::string(...)));
    }

    /**
     * The same race one step later: the forget() lands between remember()'s version check and its
     * store (a store whose put() lets the change in first). The value is deleted again.
     */
    public function test_a_forget_between_the_check_and_the_store_still_wins(): void
    {
        // an array store whose put() of the value lets the change in first, once
        $store = new class extends \Illuminate\Cache\ArrayStore
        {
            public bool $fired = false;

            public function put($key, $value, $seconds)
            {
                if ($key === 'fx:race2' && ! $this->fired) {
                    $this->fired = true;
                    SharedCache::forget('fx:race2'); // the change commits right before the store
                }

                return parent::put($key, $value, $seconds);
            }
        };
        Cache::extend('fx-race-store', fn () => Cache::repository($store));
        config(['cache.stores.'.TokenRevocation::STORE => ['driver' => 'fx-race-store']]);
        Cache::forgetDriver(TokenRevocation::STORE);

        SharedCache::remember('fx:race2', 60, fn () => 'enabled', self::string(...));

        $this->assertTrue($store->fired, 'the change ran inside the store');
        $this->assertNull(SharedCache::store()->get('fx:race2'), 'the value stored after the change survived it');
    }

    private static function string(mixed $stored): ?string
    {
        return is_string($stored) ? $stored : null;
    }

    public function test_only_plain_data_is_stored(): void
    {
        $this->bootAs('notes_cache_');
        $this->assertTrue(SharedCache::put('fx:plain', ['a' => [1, 2.5, 'x', true, null]], 60));

        foreach ([new \stdClass, ['nested' => [new \ArrayObject]], collect([1])] as $value) {
            try {
                SharedCache::put('fx:object', $value, 60);
                $this->fail('stored a '.get_debug_type($value));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("'fx:object'", $e->getMessage());
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        SharedCache::remember('fx:model', 60, fn () => new \stdClass, fn (mixed $stored): ?\stdClass => null);
    }

    public function test_an_object_written_by_another_writer_reads_as_a_miss(): void
    {
        $this->bootAs('notes_cache_');
        SharedCache::store()->put('fx:key', new \stdClass, 60);

        $this->assertNull(SharedCache::get('fx:key'));
        $this->assertSame('fresh', SharedCache::remember('fx:key', 60, fn () => 'fresh', self::string(...)));
        $this->assertSame('fresh', SharedCache::get('fx:key'));
    }

    public function test_null_is_returned_but_not_stored(): void
    {
        $this->bootAs('notes_cache_');
        $calls = 0;
        SharedCache::remember('fx:null', 60, function () use (&$calls) { $calls++; return null; }, self::string(...));
        SharedCache::remember('fx:null', 60, function () use (&$calls) { $calls++; return null; }, self::string(...));

        $this->assertSame(2, $calls);
        $this->assertSame('dflt', SharedCache::get('fx:null', 'dflt'));
    }
}
