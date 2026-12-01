<?php

namespace NewSolari\Core\Tests\Property\Support\Crud;

/**
 * A deterministic random source with its own state (Xoshiro256**), so a command sequence is a
 * function of one integer seed whatever else the process draws (mt_rand(), random_bytes()).
 */
final class CrudRandom
{
    private \Random\Randomizer $r;

    public function __construct(int $seed)
    {
        $this->r = new \Random\Randomizer(new \Random\Engine\Xoshiro256StarStar($seed));
    }

    public function int(int $min, int $max): int
    {
        return $this->r->getInt($min, $max);
    }

    public function chance(float $p): bool
    {
        return $this->r->getInt(0, 999_999) < (int) round($p * 1_000_000);
    }

    /**
     * @template T
     *
     * @param  non-empty-list<T>  $items
     * @return T
     */
    public function pick(array $items): mixed
    {
        return $items[$this->r->getInt(0, count($items) - 1)];
    }

    /**
     * A key drawn with the given weights.
     *
     * @param  array<string, int>  $weights
     */
    public function weighted(array $weights): string
    {
        $total = array_sum($weights);
        $roll = $this->r->getInt(1, max(1, $total));
        foreach ($weights as $key => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return (string) $key;
            }
        }

        return (string) array_key_last($weights);
    }

    /** A fresh seed for a sub-stream. */
    public function seed(): int
    {
        return $this->r->getInt(0, PHP_INT_MAX);
    }
}
