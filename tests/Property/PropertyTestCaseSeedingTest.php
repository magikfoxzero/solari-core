<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * A property test that uses RefreshDatabase does not run the DatabaseSeeder unless it opts in
 * (overrides shouldSeed()). Laravel decides "seed" from a `$seed` property
 * (CanConfigureMigrationCommands::shouldSeed()), and Eris's TestTrait keeps its random seed in
 * one: a non-zero int, so every RefreshDatabase property test that did not override shouldSeed()
 * migrated with --seed, and DatabaseSeeder fails on this schema. Each test overrode it by hand;
 * PropertyTestCase does it once now (2026-11-30). This test overrides nothing.
 */
class PropertyTestCaseSeedingTest extends PropertyTestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed>|null what RefreshDatabase migrates with, as it refreshes */
    private ?array $migrateFresh = null;

    /** RefreshDatabase's hook at the start of each refresh (whether or not this process migrated yet). */
    protected function beforeRefreshingDatabase()
    {
        $this->migrateFresh = $this->migrateFreshUsing();
    }

    #[Test]
    public function a_property_test_does_not_seed_unless_it_opts_in(): void
    {
        $this->assertNotNull($this->migrateFresh, 'RefreshDatabase refreshed the database');
        $this->assertArrayNotHasKey('--seeder', $this->migrateFresh);
        $this->assertFalse((bool) ($this->migrateFresh['--seed'] ?? false), 'migrate:fresh would run the DatabaseSeeder: '.json_encode($this->migrateFresh));
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('identity_users')->count(), 'nothing seeded');
    }

    #[Test]
    public function eris_keeps_its_seed(): void
    {
        $this->assertSame(self::DEFAULT_SEED, $this->seed, 'the property runs stay reproducible');
    }
}
