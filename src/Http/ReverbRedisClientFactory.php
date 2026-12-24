<?php

declare(strict_types=1);

namespace NewSolari\Core\Http;

use Clue\React\Redis\Factory;
use Laravel\Reverb\Servers\Reverb\Publishing\RedisClientFactory;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use React\Socket\Connector;

/**
 * Reverb's own factory ignores the "context" of its Redis server and accepts TLS 1.2 (QuantumSafeTls).
 */
class ReverbRedisClientFactory extends RedisClientFactory
{
    /** @return PromiseInterface<\Clue\React\Redis\Client> */
    public function make(LoopInterface $loop, string $redisUrl): PromiseInterface
    {
        $context = (array) config('reverb.servers.reverb.scaling.server.context.stream', []);

        /** @var PromiseInterface<\Clue\React\Redis\Client> $client */
        $client = (new Factory($loop, new Connector(['tls' => ['crypto_method' => QuantumSafeTls::METHOD] + $context], $loop)))->createClient($redisUrl);

        return $client;
    }
}
