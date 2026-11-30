<?php

namespace NewSolari\Core\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Ending a user's open realtime (Reverb) connections, from any app.
 *
 * Channel authorization only runs at subscribe time, so losing access must close what is already
 * open. Reverb implements the Pusher HTTP API's POST /apps/{app}/users/{userId}/terminate_connections,
 * closing every connection whose channel subscription data carries that user_id (presence
 * subscriptions carry it; the websocket service signs it into private ones). The client reconnects,
 * re-subscribes, and each channel is authorised again — the one the user lost is refused.
 *
 * Lives in core because every app has core and its Reverb credentials (broadcasting.connections),
 * while most module services install neither the websocket package (newsolari/websocket) nor the
 * Pusher PHP library — e.g. investigations, whose broadcasts reach Reverb through core's queue
 * worker. So the Pusher HTTP API requests are signed here (auth_key/auth_timestamp/auth_version/
 * body_md5 + HMAC-SHA256 auth_signature, as Reverb's Controller::verifySignature checks them) and
 * sent with Laravel's Http client. The websocket package's RealtimeAccess delegates here; the
 * Shareable trait calls channelAccessRevoked() where that package is missing.
 */
final class RealtimeConnections
{
    /** The advisory event the SPA hooks handle (same name/payload as the websocket package's ChannelAccessRevoked). */
    public const REVOKED_EVENT = 'channel.access.revoked';

    /**
     * Close every Reverb connection of the user (all tabs and devices). True when Reverb accepted it.
     */
    public function terminateUser(string $userId, string $reason = 'access_revoked'): bool
    {
        if ($userId === '') {
            return false;
        }

        $response = $this->call('POST', '/users/'.rawurlencode($userId).'/terminate_connections', '{}');
        if ($response === null) {
            return false;
        }

        if (! $response->successful()) {
            Log::warning('Realtime: terminate_connections refused', [
                'user_id' => $userId,
                'reason' => $reason,
                'status' => $response->status(),
            ]);

            return false;
        }

        Log::info('Realtime: terminated user connections', ['user_id' => $userId, 'reason' => $reason]);

        return true;
    }

    /**
     * terminateUser() once the surrounding database transaction commits (at once when there is
     * none): the client reconnects within milliseconds and its re-authorisation must see the
     * committed state.
     */
    public function terminateUserAfterCommit(string $userId, string $reason = 'access_revoked'): void
    {
        $terminate = function () use ($userId, $reason) {
            $this->terminateUser($userId, $reason);
        };

        try {
            DB::afterCommit($terminate);
        } catch (\Throwable $e) {
            $terminate();
        }
    }

    /**
     * User ids subscribed to a presence channel right now (full name, e.g.
     * "presence-chat.room.{id}"), or null when Reverb can't be asked.
     *
     * @return list<string>|null
     */
    public function presenceUserIds(string $channelName): ?array
    {
        $response = $this->call('GET', '/channels/'.rawurlencode($channelName).'/users');
        if ($response === null || ! $response->successful()) {
            return null;
        }

        // Pusher's {"users": [{"id": ...}, ...]}; anything else in the body names no user
        $users = $response->json('users', []);
        $ids = [];
        foreach (is_array($users) ? $users : [] as $member) {
            $id = is_array($member) ? ($member['id'] ?? null) : null;
            if ((is_string($id) && $id !== '') || is_int($id)) {
                $ids[] = (string) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * A user lost access to one channel, in an app without the websocket package: the advisory
     * notice on their private channel, then their connections are terminated after commit.
     * Never throws — revoking access must not fail the delete/unshare that caused it.
     */
    public function channelAccessRevoked(string $userId, string $channelType, string $resourceId, string $reason = 'access_revoked'): void
    {
        try {
            $this->call('POST', '/events', json_encode([
                'name' => self::REVOKED_EVENT,
                'channels' => ['private-chat.private.'.$userId],
                'data' => json_encode([
                    'channel_name' => "{$channelType}.{$resourceId}",
                    'channel_type' => $channelType,
                    'resource_id' => $resourceId,
                    'reason' => $reason,
                    'revoked_at' => now()->toISOString(),
                ], JSON_THROW_ON_ERROR),
            ], JSON_THROW_ON_ERROR));
        } catch (\Throwable $e) {
            Log::warning('Realtime: access-revoked notice not sent', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }

        $this->terminateUserAfterCommit($userId, $reason);
    }

    /**
     * One signed Pusher HTTP API request to the app's Reverb/Pusher broadcasting connection, or
     * null when there is none (tests, the log/null drivers) or it can't be reached. Short
     * timeouts: these calls sit in requests.
     */
    private function call(string $method, string $path, ?string $body = null): ?Response
    {
        $name = config('broadcasting.default');
        $config = is_string($name) ? config("broadcasting.connections.{$name}") : null;
        if (! is_array($config) || ! in_array($config['driver'] ?? null, ['reverb', 'pusher'], true)) {
            return null;
        }

        // config/broadcasting.php's env() values: strings (null when unset); the app id or port
        // may be an int. Any other type counts as not configured.
        $key = $config['key'] ?? null;
        $secret = $config['secret'] ?? null;
        $appId = $config['app_id'] ?? null;
        $appId = is_int($appId) ? (string) $appId : $appId;
        if (! is_string($key) || $key === '' || ! is_string($secret) || $secret === '' || ! is_string($appId) || $appId === '') {
            return null;
        }

        $options = $config['options'] ?? [];
        $options = is_array($options) ? $options : [];
        $scheme = $options['scheme'] ?? null;
        $scheme = is_string($scheme) ? $scheme : 'https';
        $host = $options['host'] ?? null;
        $host = is_string($host) ? $host : '127.0.0.1';
        $port = $options['port'] ?? null;
        $port = match (true) {
            is_int($port) => $port,
            is_string($port) && ctype_digit($port) => (int) $port,
            default => $scheme === 'https' ? 443 : 80,
        };
        $prefix = $options['path'] ?? null;
        $prefix = rtrim(is_string($prefix) ? $prefix : '', '/');

        $fullPath = $prefix.'/apps/'.$appId.$path;
        $params = ['auth_key' => $key, 'auth_timestamp' => (string) time(), 'auth_version' => '1.0'];
        if ($body !== null && $body !== '') {
            $params['body_md5'] = md5($body);
        }
        ksort($params);
        $query = implode('&', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($params), $params));
        $signature = hash_hmac('sha256', "{$method}\n{$fullPath}\n{$query}", $secret);
        $url = "{$scheme}://{$host}:{$port}{$fullPath}?{$query}&auth_signature={$signature}";

        try {
            $request = Http::acceptJson()->connectTimeout(2)->timeout(3);

            return $method === 'GET'
                ? $request->get($url)
                : $request->withBody($body ?? '', 'application/json')->send($method, $url);
        } catch (\Throwable $e) {
            Log::warning('Realtime: Reverb HTTP API unreachable', ['path' => $path, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
