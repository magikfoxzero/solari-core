<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * PBT_SHRINK_SECONDS caps how long Eris shrinks a failing property's input (docker/bin/solari
 * passes it into the test container; verification/README.md, "Property-based tests"). Deep runs
 * set it lower so a failure is reported, less shrunk, before shrinking a large generated value
 * runs out of time or memory. Anything but a positive whole number leaves the default minute.
 */
class PropertyTestCaseShrinkTimeTest extends PropertyTestCase
{
    private string|false $saved = false;

    protected function setUp(): void
    {
        $this->saved = getenv('PBT_SHRINK_SECONDS');
        parent::setUp();
    }

    protected function tearDown(): void
    {
        putenv($this->saved === false ? 'PBT_SHRINK_SECONDS' : 'PBT_SHRINK_SECONDS='.$this->saved);
        parent::tearDown();
    }

    /** @return iterable<string, array{0: string|null, 1: int}> */
    public static function values(): iterable
    {
        yield 'unset' => [null, 60];
        yield 'seven' => ['7', 7];
        yield 'one' => ['1', 1];
        yield 'an hour' => ['3600', 3600];
        yield 'zero' => ['0', 60];
        yield 'negative' => ['-5', 60];
        yield 'fraction' => ['2.5', 60];
        yield 'word' => ['ten', 60];
        yield 'empty' => ['', 60];
        yield 'padded' => [' 7', 60];
    }

    #[Test]
    #[DataProvider('values')]
    public function test_the_shrink_time_limit_follows_pbt_shrink_seconds(?string $value, int $seconds): void
    {
        putenv($value === null ? 'PBT_SHRINK_SECONDS' : 'PBT_SHRINK_SECONDS='.$value);

        $this->property(5);

        $this->assertSame($seconds, $this->shrinkingTimeLimit, 'the time limit property() hands to Eris');
    }
}
