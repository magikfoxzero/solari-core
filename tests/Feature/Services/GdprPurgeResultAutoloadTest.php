<?php

namespace NewSolari\Core\Tests\Feature\Services;

use NewSolari\Core\Services\ArchiveResult;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Services\GdprPurgeResult;
use NewSolari\Core\Services\PurgeResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * GdprPurgeResult loads on its own (MUT8-ID, 2026-12-12). Core's Services/ArchiveService.php declared four classes -
 * ArchiveService, ArchiveResult, GdprPurgeResult and PurgeResult. PSR-4 finds a class only in a file of its own name, so
 * the three result classes existed only once something had loaded ArchiveService.php, and a process that met one of them
 * first failed with Class "NewSolari\Core\Services\GdprPurgeResult" not found: Infection's single-test run of identity's
 * GdprPurgeConfirmAndAccountRulesTest (restricted 20261212-073850, mutant 3bc276b55b) "killed" a mutant that way. Each
 * result class now has its own file (ArchiveResult.php, GdprPurgeResult.php, PurgeResult.php). In a process of its own,
 * so nothing has loaded ArchiveService.php before the check.
 *
 * ArchiveResult and PurgeResult had the same defect and the same move (REVIEW8-SRC-A finding #3, MUT8-DATES,
 * 2026-12-12): each fails here when it is declared in ArchiveService.php again (run_with_orig on a copy).
 */
class GdprPurgeResultAutoloadTest extends TestCase
{
    #[Test]
    #[RunInSeparateProcess]
    public function test_the_purge_result_class_loads_on_its_own(): void
    {
        $this->assertTrue(class_exists(GdprPurgeResult::class), 'GdprPurgeResult is not autoloadable before ArchiveService.php is loaded');
    }

    /** @return array<string, array{class-string}> */
    public static function archiveResults(): array
    {
        return ['ArchiveResult' => [ArchiveResult::class], 'PurgeResult' => [PurgeResult::class]];
    }

    /** @param class-string $class */
    #[Test]
    #[DataProvider('archiveResults')]
    #[RunInSeparateProcess]
    public function test_the_archive_result_classes_load_on_their_own(string $class): void
    {
        $this->assertFalse(class_exists(ArchiveService::class, false), 'the check needs a process that has not loaded ArchiveService.php');
        $this->assertTrue(class_exists($class), "{$class} is not autoloadable before ArchiveService.php is loaded");
    }
}
