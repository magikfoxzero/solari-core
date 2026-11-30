<?php

namespace NewSolari\Core\Tests\Property\Support;

use Closure;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\Connection;

/**
 * An in-memory Redis for Laravel's real RedisStore: like Valkey it keeps byte strings, so what
 * GET returns is the string SETEX was given ((string) of a number), never the PHP type. Only
 * the commands RedisStore's get/put/forget use. (A predis-style connection: no client-side
 * serializer, as in this platform's redis config.)
 */
final class ByteStringRedis extends Connection implements Factory
{
    /** @var array<string, string> */
    public array $data = [];

    public function connection($name = null)
    {
        return $this;
    }

    public function get($key)
    {
        return $this->data[$key] ?? null;
    }

    public function setex($key, $seconds, $value)
    {
        $this->data[$key] = (string) $value;

        return true;
    }

    public function del(...$keys)
    {
        $deleted = 0;
        foreach ($keys as $key) {
            if (array_key_exists($key, $this->data)) {
                unset($this->data[$key]);
                $deleted++;
            }
        }

        return $deleted;
    }

    public function createSubscription($channels, Closure $callback, $method = 'subscribe')
    {
        throw new \LogicException('not supported');
    }
}
