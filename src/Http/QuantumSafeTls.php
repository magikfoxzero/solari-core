<?php

declare(strict_types=1);

namespace NewSolari\Core\Http;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Laravel\Reverb\Servers\Reverb\Publishing\RedisClientFactory;
use NewSolari\Core\Mail\QuantumSafeMailManager;
use Pdo\Mysql;

/**
 * Connections out of this platform use TLS 1.3 with a quantum-resistant key exchange or fail (owner, 2026-12-24).
 *
 * The key exchange group and the suites come from OPENSSL_CONF (docker/php/openssl-outbound.cnf), which every PHP
 * client obeys. PHP's own TLS streams choose their TLS versions themselves, past that file: the mail transport and an
 * Http call with the "stream" option are told TLS 1.3 here. Any other stream must be given METHOD in its context
 * (QuantumSafeTlsTest finds one that is not, in code and configuration). Plain connections, as between the containers, are not concerned.
 */
final class QuantumSafeTls
{
    /** The crypto_method of a TLS stream, and of a Guzzle client. */
    public const METHOD = STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    /**
     * What OpenSSL, curl and the mail transport say when the two sides have no TLS version or key exchange in common.
     * "No application protocol" is what Microsoft's push service answers to an offer of the hybrid group alone (2026-12-24).
     */
    private const REFUSALS = '/alert handshake failure|alert protocol version|alert no application protocol|SSL routines::unsupported protocol|TLS required but neither/i';

    public static function register(Application $app): void
    {
        // extend() waits for the deferred mail provider
        $app->extend('mail.manager', static fn (mixed $manager, Application $app): QuantumSafeMailManager => new QuantumSafeMailManager($app));
        $app->bind(RedisClientFactory::class, ReverbRedisClientFactory::class);
    }

    public static function boot(Application $app): void
    {
        self::refuseWeakConfiguration((array) $app->make('config')->get('database'));

        $limit = static function (Factory $http): void {
            $http->globalOptions(['crypto_method' => self::METHOD]);
        };
        $app->afterResolving(Factory::class, $limit);
        if ($app->resolved(Factory::class)) {
            $limit($app->make(Factory::class));
        }

        // the framework's channel to papertrail opens a TLS stream whose versions cannot be set
        $app->make('config')->set('logging.channels.papertrail', null);

        $events = $app->make(Dispatcher::class);
        $events->listen(ConnectionFailed::class, static function (ConnectionFailed $event): void {
            if (self::isRefusal($event->exception)) {
                self::logRefusal(parse_url($event->request->url(), PHP_URL_HOST) ?: 'unknown');
            }
        });
        // Clients with their own HTTP (Stripe, Anthropic): their exception, when it is logged. An Http call's has
        // been explained above.
        $events->listen(MessageLogged::class, static function (MessageLogged $logged): void {
            $exception = $logged->context['exception'] ?? null;
            if ($exception instanceof \Throwable && ! $exception instanceof ConnectionException && self::isRefusal($exception)) {
                self::logRefusal('see the entry before this one');
            }
        });
    }

    /** Did the connection fail because the other side offers nothing this platform accepts? */
    public static function isRefusal(\Throwable $failure): bool
    {
        for ($e = $failure; $e !== null; $e = $e->getPrevious()) {
            if (preg_match(self::REFUSALS, $e->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * PHP's MySQL driver takes no TLS version, so its TLS would accept 1.2, and leaving it out would send the data in the
     * clear against the operator's wish. The same for a Redis address that says TLS without the pinned context.
     *
     * @param  array<mixed>  $database
     */
    private static function refuseWeakConfiguration(array $database): void
    {
        foreach ((array) ($database['connections'] ?? []) as $name => $connection) {
            $options = (array) (((array) $connection)['options'] ?? []);
            if (in_array(((array) $connection)['driver'] ?? null, ['mysql', 'mariadb'], true)
                && array_intersect_key($options, array_flip([Mysql::ATTR_SSL_CA, Mysql::ATTR_SSL_CAPATH, Mysql::ATTR_SSL_CERT, Mysql::ATTR_SSL_KEY, Mysql::ATTR_SSL_CIPHER])) !== []) {
                throw new \RuntimeException("Database connection \"{$name}\": TLS to MySQL (MYSQL_ATTR_SSL_CA) cannot be limited to "
                    .'quantum-resistant encryption, so it is not allowed. Remove the setting and reach the database over a socket or a private or encrypted network (WireGuard).');
            }
        }
        foreach ((array) ($database['redis'] ?? []) as $name => $connection) {
            if (! is_array($connection) || data_get($connection, 'context.stream.crypto_method') === self::METHOD) {
                continue;
            }
            foreach (['scheme', 'url', 'host'] as $key) {
                if (is_string($connection[$key] ?? null) && preg_match('~^(?:tls|ssl|rediss)(?:$|:)~i', $connection[$key]) === 1) {
                    throw new \RuntimeException("Redis connection \"{$name}\": its {$key} asks for TLS without a TLS version. Set REDIS_SCHEME=tls, which allows quantum-resistant encryption only.");
                }
            }
        }
    }

    /** For the log, in words an administrator understands. */
    public static function logRefusal(string $service): void
    {
        Log::error('Connection refused by our security settings: the remote service offers no quantum-resistant encryption '
            .'(TLS 1.3 with X25519MLKEM768), and weaker encryption is not allowed. Nothing was sent. It works again when '
            .'the service supports it.', ['remote_service' => $service]);
    }
}
