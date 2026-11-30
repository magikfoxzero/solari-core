<?php

namespace NewSolari\Core\Tests\Unit\Services;

use Illuminate\Support\Facades\Cache;
use NewSolari\Core\Module\Contracts\ModuleInterface;
use NewSolari\Core\Module\ModuleRegistry;
use NewSolari\Core\Services\PluginRegistry;
use Tests\TestCase;

/**
 * A module declares its dependencies as module id => version constraint
 * (ModuleInterface::getDependencies(); every module ['core' => '>=1.0.0']). PluginRegistry stored
 * that map as the app's dependency list, so getDependencies('notes-mini-app') was
 * ['core' => '>=1.0.0'], the dependency chain of every module app was the constraint
 * ['>=1.0.0'] (PartitionAppService::enable() would enable an "app" named '>=1.0.0' if its row
 * were missing, isEnabled() defaulting to true hid it) and validateDependencies() was false for
 * every module app. A dependency is now the plugin id of the registered module it names; 'core'
 * is no app.
 */
class PluginRegistryModuleDependenciesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget('plugin_registry_manifests');
    }

    public function test_a_module_app_that_needs_only_core_has_no_app_dependencies(): void
    {
        $registry = new PluginRegistry;

        $this->assertNotNull($registry->getManifest('notes-mini-app'), 'notes is a registered module');
        $this->assertSame([], $registry->getDependencies('notes-mini-app'));
        $this->assertSame([], $registry->resolveDependencyChain('notes-mini-app'));
        $this->assertTrue($registry->validateDependencies('notes-mini-app', ['notes-mini-app']));
    }

    public function test_a_module_dependency_on_another_module_is_that_modules_plugin_id(): void
    {
        app(ModuleRegistry::class)->register(new class implements ModuleInterface
        {
            public function getId(): string { return 'probe-dependent'; }
            public function getName(): string { return 'Probe Dependent'; }
            public function getVersion(): string { return '1.0.0'; }
            public function getType(): string { return 'mini-app'; }
            public function install(): void {}
            public function uninstall(): void {}
            public function enable(): void {}
            public function disable(): void {}
            public function getDependencies(): array { return ['core' => '>=1.0.0', 'notes' => '>=1.0.0']; }
            public function getOptionalDependencies(): array { return []; }
            public function getServiceContract(): ?string { return null; }
            public function getFrontendManifest(): ?array { return null; }
        });
        $registry = new PluginRegistry;

        $this->assertSame(['notes-mini-app'], $registry->getDependencies('probe-dependent-mini-app'));
        $this->assertSame(['notes-mini-app'], $registry->resolveDependencyChain('probe-dependent-mini-app'));
        $this->assertSame(['probe-dependent-mini-app'], $registry->getDependents('notes-mini-app'));
        $this->assertFalse($registry->validateDependencies('probe-dependent-mini-app', ['probe-dependent-mini-app']));
        $this->assertTrue($registry->validateDependencies('probe-dependent-mini-app', ['probe-dependent-mini-app', 'notes-mini-app']));
    }
}
