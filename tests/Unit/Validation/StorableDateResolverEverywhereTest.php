<?php

namespace NewSolari\Core\Tests\Unit\Validation;

use Tests\TestCase;

/**
 * StorableDateValidator (the `date` rule refusing years past 9999) is installed with the
 * validator factory's resolver(), which holds ONE resolver: a package or app that registered its
 * own later would silently replace it in that app, and its dates would pass validation and fail
 * at the INSERT again. There is no per-rule way to override a built-in rule (an extension named
 * 'date' is never consulted: Validator calls validateDate() first), so this pins the two things
 * that keep it in effect everywhere: every app loads CoreServiceProvider (it requires
 * newsolari/core, which auto-discovers it, or is the core app), and no source but
 * CoreServiceProvider sets a resolver. StorableDateValidatorTest checks the resolver itself.
 */
class StorableDateResolverEverywhereTest extends TestCase
{
    private function repo(): string
    {
        $root = realpath(base_path('..'));
        $this->assertIsString($root);
        $this->assertDirectoryExists($root.'/modules', 'the monorepo checkout');

        return $root;
    }

    public function test_only_core_service_provider_sets_a_validator_resolver(): void
    {
        $root = $this->repo();
        $dirs = array_merge(
            [$root.'/webos/app', $root.'/webos/packages/core/src', $root.'/webos/bootstrap'],
            glob($root.'/modules/*/backend/src') ?: [],
            glob($root.'/modules/*/service/app') ?: [],
            glob($root.'/modules/*/service/bootstrap') ?: [],
        );

        $setters = [];
        foreach ($dirs as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                if (preg_match('/(Validator::resolver|->resolver)\s*\(/', $source) === 1) {
                    $setters[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        $this->assertSame(['webos/packages/core/src/CoreServiceProvider.php'], $setters);
    }

    public function test_every_app_loads_core_service_provider(): void
    {
        $root = $this->repo();
        $apps = glob($root.'/modules/*/service/composer.json') ?: [];
        $this->assertGreaterThan(30, count($apps), 'the module services');

        $missing = [];
        foreach ($apps as $composerFile) {
            $composer = json_decode((string) file_get_contents($composerFile), true);
            $requires = is_array($composer) && is_array($composer['require'] ?? null) ? $composer['require'] : [];
            $dontDiscover = is_array($composer) ? ($composer['extra']['laravel']['dont-discover'] ?? []) : [];
            if (! array_key_exists('newsolari/core', $requires)
                || (is_array($dontDiscover) && (in_array('newsolari/core', $dontDiscover, true) || in_array('*', $dontDiscover, true)))) {
                $missing[] = substr($composerFile, strlen($root) + 1);
            }
        }

        $this->assertSame([], $missing, 'apps that would not boot CoreServiceProvider (and so the storable date rule)');
    }
}
