<?php

namespace NewSolari\Core\Tests\Property\Support;

use Eris\TestTrait;
use Tests\TestCase;

/**
 * Base class for property-based tests (giorgiosironi/eris).
 *
 * A property states something that must hold for every input; Eris generates inputs (growing
 * in size), and on a failure shrinks the input to a small counterexample and rethrows the
 * assertion for it. Assertion messages print the input with self::show().
 *
 * Runs are deterministic: the seed is DEFAULT_SEED unless ERIS_SEED (what Eris prints in its
 * "Reproduce with:" line) or PBT_SEED names another; PBT_SEED=random draws a fresh one.
 *
 * Normal mode runs each property with the count its test passes to iterations() (sized so the
 * whole suite stays quick). Deep mode: PBT_ITERATIONS=N scales every property so that one with
 * the standard count (100) runs N times, e.g. PBT_ITERATIONS=10000 runs everything 100x.
 * See verification/README.md, "Property-based tests".
 */
abstract class PropertyTestCase extends TestCase
{
    use TestTrait;

    public const DEFAULT_SEED = 20261129;

    /** The iteration count a "standard" property runs in normal mode. */
    public const STANDARD_ITERATIONS = 100;

    /**
     * Replaces Eris's seeding (microtime unless ERIS_SEED): a method of the using class takes
     * precedence over the trait's, and erisSetup() (#[Before]) calls this one.
     */
    private function seedingRandomNumberGeneration()
    {
        $seed = getenv('ERIS_SEED') ?: getenv('PBT_SEED') ?: self::DEFAULT_SEED;
        if ($seed === 'random') {
            $seed = (int) (microtime(true) * 1000000);
        }
        $this->seed = abs((int) $seed);
    }

    /**
     * RefreshDatabase (and the other database traits) set up with no `$seed`: a property test
     * does not run the DatabaseSeeder unless it opts in by overriding shouldSeed() to return true.
     * Laravel decides "seed" from a `$seed` property (CanConfigureMigrationCommands::shouldSeed()),
     * and Eris's TestTrait keeps its random seed in one - a non-zero int - so every RefreshDatabase
     * property test that did not override shouldSeed() migrated with --seed (DatabaseSeeder fails on
     * this schema; the services have none). shouldSeed() itself cannot be overridden here: a test's
     * own `use RefreshDatabase` puts the trait's method above this class's. Eris's seed is put back
     * afterwards (PropertyTestCaseSeedingTest).
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits()
    {
        $seed = $this->seed;
        $this->seed = false;
        try {
            return parent::setUpTraits();
        } finally {
            $this->seed = $seed;
        }
    }

    /** Seconds Eris may spend shrinking a failure, unless PBT_SHRINK_SECONDS names another. */
    public const DEFAULT_SHRINK_SECONDS = 60;

    /**
     * Configure the next forAll(): $normal iterations (scaled in deep mode), shrinking a failure
     * for at most shrinkSeconds(). Usage: $this->property(100)->forAll($gen)->then(fn ($x) => ...).
     */
    protected function property(int $normal): static
    {
        $this->limitTo(self::iterations($normal));
        $this->shrinkingTimeLimit(self::shrinkSeconds());

        return $this;
    }

    /**
     * How long a failure is shrunk: PBT_SHRINK_SECONDS when it is a positive whole number
     * (docker/bin/solari passes it into the test container), else DEFAULT_SHRINK_SECONDS. Deep
     * runs set it lower, so a failing property reports a less shrunk counterexample rather than
     * shrinking a large generated value until it runs out of memory (PropertyTestCaseShrinkTimeTest).
     */
    protected static function shrinkSeconds(): int
    {
        $raw = getenv('PBT_SHRINK_SECONDS');
        if (is_string($raw) && preg_match('/^[1-9][0-9]{0,5}$/', $raw) === 1) {
            return (int) $raw;
        }

        return self::DEFAULT_SHRINK_SECONDS;
    }

    /**
     * The iteration count for a property whose normal-mode count is $normal (scaled by
     * PBT_ITERATIONS / STANDARD_ITERATIONS in deep mode, never below $normal).
     */
    protected static function iterations(int $normal): int
    {
        $deep = (int) (getenv('PBT_ITERATIONS') ?: 0);
        if ($deep <= 0) {
            return $normal;
        }

        return max($normal, (int) ceil($normal * $deep / self::STANDARD_ITERATIONS));
    }

    /** True in deep mode (PBT_ITERATIONS set). */
    protected static function deep(): bool
    {
        return (int) (getenv('PBT_ITERATIONS') ?: 0) > 0;
    }

    /** A value as exact, readable text for assertion messages (bytes escaped when not UTF-8). */
    public static function show(mixed $value): string
    {
        if (is_string($value)) {
            if (mb_check_encoding($value, 'UTF-8')) {
                return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            return 'bytes"'.addcslashes($value, "\0..\37\"\\\177..\377").'"';
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $k => $v) {
                $parts[] = self::show($k).' => '.self::show($v);
            }

            return '['.implode(', ', $parts).']';
        }

        return var_export($value, true);
    }
}
