<?php

namespace NewSolari\Core\Tests\Property\Support;

use Fiber;
use Illuminate\Contracts\Cache\Store;

/**
 * A cache store decorator on which concurrent requests interleave in a GENERATED order: each
 * cache command is atomic (as on Redis), and before every command the running request yields;
 * run() then lets the request the schedule names go next. So a property can search the orders,
 * not just one fixed alternation (the pattern of bottles' tests/Support/InterleavingCacheStore,
 * which alternates A B C / C B A; here any order the schedule spells is possible).
 *
 * Wraps any store (ArrayStore, DatabaseStore, ...). Outside run() it is the inner store.
 */
final class ScheduledStore implements Store
{
    public function __construct(private readonly Store $inner) {}

    /**
     * Run each callable as a concurrent request. Each step resumes the running request at
     * index schedule[step % count] modulo the number still running.
     *
     * @param  list<callable>  $requests
     * @param  list<int>  $schedule
     * @return array the callables' return values, in the callables' order
     */
    public static function run(array $requests, array $schedule): array
    {
        $fibers = array_map(static fn (callable $r) => new Fiber($r), $requests);
        foreach ($fibers as $fiber) {
            $fiber->start(); // runs up to its first cache command, which waits for its turn
        }
        for ($step = 0; ; $step++) {
            $running = array_values(array_filter($fibers, static fn (Fiber $f) => ! $f->isTerminated()));
            if ($running === []) {
                break;
            }
            $pick = $schedule === [] ? 0 : $schedule[$step % count($schedule)];
            $running[$pick % count($running)]->resume();
        }

        return array_map(static fn (Fiber $f) => $f->getReturn(), $fibers);
    }

    private function command(callable $command): mixed
    {
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend();
        }

        return $command();
    }

    public function get($key)
    {
        return $this->command(fn () => $this->inner->get($key));
    }

    public function many(array $keys)
    {
        return $this->command(fn () => $this->inner->many($keys));
    }

    public function put($key, $value, $seconds)
    {
        return $this->command(fn () => $this->inner->put($key, $value, $seconds));
    }

    public function putMany(array $values, $seconds)
    {
        return $this->command(fn () => $this->inner->putMany($values, $seconds));
    }

    /** Atomic, like Redis SET NX EX. */
    public function add($key, $value, $seconds)
    {
        return $this->command(fn () => method_exists($this->inner, 'add')
            ? $this->inner->add($key, $value, $seconds)
            : ($this->inner->get($key) === null && $this->inner->put($key, $value, $seconds)));
    }

    public function increment($key, $value = 1)
    {
        return $this->command(fn () => $this->inner->increment($key, $value));
    }

    public function decrement($key, $value = 1)
    {
        return $this->command(fn () => $this->inner->decrement($key, $value));
    }

    public function forever($key, $value)
    {
        return $this->command(fn () => $this->inner->forever($key, $value));
    }

    public function touch($key, $seconds)
    {
        return $this->command(fn () => $this->inner->touch($key, $seconds));
    }

    public function forget($key)
    {
        return $this->command(fn () => $this->inner->forget($key));
    }

    public function flush()
    {
        return $this->inner->flush();
    }

    public function getPrefix()
    {
        return $this->inner->getPrefix();
    }
}
