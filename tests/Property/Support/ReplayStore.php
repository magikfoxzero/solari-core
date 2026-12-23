<?php

namespace NewSolari\Core\Tests\Property\Support;

use Closure;
use Fiber;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Store;

/**
 * An array store on which concurrent requests run their cache commands in a GIVEN order: a
 * counterexample schedule of the m6 counter model (verification/smt/m6_counters.py), replayed on
 * the real code. Each command is atomic, as on Redis.
 *
 * A step is the index of the request whose next command runs (a request that has finished
 * skips its steps), or a Closure run between two commands: time passing (Carbon moved on, so a
 * TTL runs out). A request starts — runs up to its first command — at its first step. After the
 * steps, every request still running finishes, in index order. Only commands on keys $turns
 * accepts take a turn (by default every key but RateLimiter's ':timer' keys, as in the model);
 * the others run at once.
 */
final class ReplayStore implements Store
{
    public readonly ArrayStore $inner;

    /** @var Closure(string): bool */
    private Closure $turns;

    /** @param  (Closure(string): bool)|null  $turns  which keys' commands take a turn */
    public function __construct(?Closure $turns = null)
    {
        $this->inner = new ArrayStore;
        $this->turns = $turns ?? static fn (string $key): bool => ! str_ends_with($key, ':timer');
    }

    /**
     * @param  list<callable>  $requests
     * @param  list<int|Closure>  $steps
     * @return array<int, mixed> the callables' return values, in the callables' order
     */
    public static function replay(array $requests, array $steps): array
    {
        $fibers = array_map(static fn (callable $r) => new Fiber($r), $requests);
        $step = static function (Fiber $fiber): void {
            if (! $fiber->isStarted()) {
                $fiber->start();
            }
            if (! $fiber->isTerminated()) {
                $fiber->resume();
            }
        };
        foreach ($steps as $s) {
            if ($s instanceof Closure) {
                $s();
            } elseif (! $fibers[$s]->isTerminated()) {
                $step($fibers[$s]);
            }
        }
        foreach ($fibers as $fiber) {
            while (! $fiber->isTerminated()) {
                $step($fiber);
            }
        }

        return array_map(static fn (Fiber $f) => $f->getReturn(), $fibers);
    }

    /** Keys stored without an expiry (a counter that would never expire). */
    public function keysWithoutTtl(): array
    {
        $storage = (fn () => $this->storage)->call($this->inner);

        return array_keys(array_filter($storage, static fn (array $item) => ($item['expiresAt'] ?? 0) === 0));
    }

    private function command(string $key, Closure $command): mixed
    {
        if (Fiber::getCurrent() !== null && ($this->turns)($key)) {
            Fiber::suspend();
        }

        return $command();
    }

    public function get($key)
    {
        return $this->command($key, fn () => $this->inner->get($key));
    }

    public function many(array $keys)
    {
        return $this->inner->many($keys);
    }

    public function put($key, $value, $seconds)
    {
        return $this->command($key, fn () => $this->inner->put($key, $value, $seconds));
    }

    public function putMany(array $values, $seconds)
    {
        return $this->inner->putMany($values, $seconds);
    }

    /** Atomic, like Redis SET NX EX. */
    public function add($key, $value, $seconds)
    {
        return $this->command($key, fn () => $this->inner->get($key) === null && $this->inner->put($key, $value, $seconds));
    }

    /** Like Redis INCRBY: an absent (or expired) key is created, without a TTL. */
    public function increment($key, $value = 1)
    {
        return $this->command($key, fn () => $this->inner->increment($key, $value));
    }

    public function decrement($key, $value = 1)
    {
        return $this->command($key, fn () => $this->inner->decrement($key, $value));
    }

    public function forever($key, $value)
    {
        return $this->command($key, fn () => $this->inner->forever($key, $value));
    }

    public function touch($key, $seconds)
    {
        return $this->command($key, fn () => $this->inner->touch($key, $seconds));
    }

    public function forget($key)
    {
        return $this->command($key, fn () => $this->inner->forget($key));
    }

    public function flush()
    {
        return $this->inner->flush();
    }

    public function getPrefix()
    {
        return '';
    }
}
