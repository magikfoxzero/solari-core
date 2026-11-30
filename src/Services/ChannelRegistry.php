<?php

namespace NewSolari\Core\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Support\SharedCache;

/**
 * Database-backed registry for WebSocket channel authorization strategies.
 *
 * Modules register their channels at boot time. Registrations are persisted
 * to the `websocket_channels` table so they're available to any service
 * (including the standalone websocket service where other module providers
 * don't boot).
 *
 * Lookups are cached for 5 minutes to avoid DB queries on every broadcast auth, in the shared
 * cache store (one key for every app): the registering app is never the websocket service that
 * reads the list, so a per-app copy there ignored a new or changed registration for up to 5 min.
 *
 * Usage in a module's ServiceProvider::boot():
 *
 *   app(ChannelRegistry::class)->register('bottles.user', [
 *       'type' => 'private',
 *       'auth' => 'local:user_match',
 *   ], 'bottles');
 */
class ChannelRegistry
{
    private const CACHE_KEY = 'websocket_channels';
    private const CACHE_TTL = 300; // 5 minutes

    /**
     * Register a channel prefix with its authorization strategy.
     * Idempotent — updates if already registered with different config.
     *
     * @param  string  $prefix  Channel prefix (e.g., 'bottles.penpal', 'chat.room')
     * @param  array{type?: string, auth?: string}  $config  Channel config (type defaults to private)
     * @param  string|null  $registeredBy  Module name for audit trail
     */
    public function register(string $prefix, array $config, ?string $registeredBy = null): void
    {
        $type = $config['type'] ?? 'private';
        $auth = $config['auth'] ?? '';

        if (! $this->tableExists()) {
            return;
        }

        // Providers call this on every boot of every app that ships the module. Writing
        // unconditionally cost a query + update per channel per request and flushed the
        // lookup cache each time; skip it when the registry already says this. The lookup
        // goes through the cache, which can be down (or a database store whose table does
        // not exist yet, e.g. during `migrate`): that must not fail the boot, so fall back
        // to writing.
        try {
            $current = $this->all()[$prefix] ?? null;
            if ($current !== null && $current['type'] === $type && $current['auth'] === $auth) {
                return;
            }
        } catch (\Throwable $e) {
            Log::debug('ChannelRegistry: cache lookup failed, writing the registration', ['prefix' => $prefix, 'error' => $e->getMessage()]);
        }

        try {
            DB::table('websocket_channels')->updateOrInsert(
                ['prefix' => $prefix],
                [
                    'type' => $type,
                    'auth_url' => $auth,
                    'registered_by' => $registeredBy,
                    'updated_at' => now(),
                ]
            );

            // Clear cache so the new channel is picked up immediately (in every app)
            $this->clearCache();
        } catch (\Exception $e) {
            // Don't crash the app if the table doesn't exist yet (pre-migration)
            Log::debug('ChannelRegistry: failed to register channel', [
                'prefix' => $prefix,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Get the config for a channel prefix, or null if not registered.
     *
     * @return array{type: string, auth: string}|null
     */
    public function get(string $prefix): ?array
    {
        $channels = $this->all();
        return $channels[$prefix] ?? null;
    }

    /**
     * Get all registered channels (cached).
     *
     * @return array<string, array{type: string, auth: string}>
     */
    public function all(): array
    {
        return SharedCache::remember(self::CACHE_KEY, self::CACHE_TTL, function () {
            if (! $this->tableExists()) {
                return [];
            }

            try {
                $rows = DB::table('websocket_channels')->get();
                $channels = [];
                foreach ($rows as $row) {
                    // string columns (prefix, type, auth_url): a row without them registers nothing
                    $prefix = $row->prefix ?? null;
                    $type = $row->type ?? null;
                    $auth = $row->auth_url ?? null;
                    if (is_string($prefix) && is_string($type) && is_string($auth)) {
                        $channels[$prefix] = ['type' => $type, 'auth' => $auth];
                    }
                }
                return $channels;
            } catch (\Exception $e) {
                return [];
            }
        }, self::storedChannels(...));
    }

    /**
     * The channel map as stored in the shared cache, or null (a miss) when the stored value is not
     * one: any app of any release writes this key, and a value of another shape was returned as
     * the map (a string: a TypeError at all()'s return type, a 500 on every broadcasting auth).
     *
     * @return array<string, array{type: string, auth: string}>|null
     */
    private static function storedChannels(mixed $stored): ?array
    {
        if (! is_array($stored)) {
            return null;
        }
        $channels = [];
        foreach ($stored as $prefix => $channel) {
            if (! is_string($prefix) || ! is_array($channel)
                || ! is_string($channel['type'] ?? null) || ! is_string($channel['auth'] ?? null)) {
                return null;
            }
            $channels[$prefix] = ['type' => $channel['type'], 'auth' => $channel['auth']];
        }

        return $channels;
    }

    /**
     * Check if a channel prefix is registered.
     */
    public function has(string $prefix): bool
    {
        return $this->get($prefix) !== null;
    }

    /**
     * Remove a channel registration.
     */
    public function unregister(string $prefix): void
    {
        if (! $this->tableExists()) {
            return;
        }

        try {
            DB::table('websocket_channels')->where('prefix', $prefix)->delete();
            $this->clearCache();
        } catch (\Exception $e) {
            // Ignore
        }
    }

    /**
     * Drop the cached channel list in every app (the next lookup reads the table).
     */
    public function clearCache(): void
    {
        SharedCache::forget(self::CACHE_KEY);
    }

    /**
     * Check if the websocket_channels table exists (pre-migration safety).
     */
    private function tableExists(): bool
    {
        try {
            return Schema::hasTable('websocket_channels');
        } catch (\Exception) {
            return false;
        }
    }
}
