<?php

namespace NewSolari\Core\Tests\Unit\Support;

use NewSolari\Core\Module\ModuleRegistry;
use NewSolari\Core\Services\UsernameValidator;
use Tests\TestCase;

/**
 * ModuleRegistry::isEnabled() and UsernameValidator read env() themselves (Larastan
 * noEnvCallsOutsideOfConfig, 2026-11-29). Once config is cached (`config:cache`) env() returns
 * null outside config/, so MODULE_<SLUG>_ENABLED=false stopped disabling a module and the
 * deployment's RESERVED_USERNAMES (which adds e.g. 'magik' and 'partition' to the defaults) fell
 * back to the built-in list. Both values are now read in config/ and taken from config():
 * the tests set config only, as a cached config does, with nothing in the environment.
 */
class EnvOutsideConfigTest extends TestCase
{
    public function test_a_module_env_toggle_is_read_from_config(): void
    {
        $this->assertNull(env('MODULE_FXMOD_ENABLED'), 'nothing in the environment');

        config(['modules.env_toggles' => ['FXMOD' => false]]);
        $this->assertFalse((new ModuleRegistry)->isEnabled('fxmod'));

        config(['modules.env_toggles' => ['FXMOD' => 'off']]); // still FILTER_VALIDATE_BOOLEAN
        $this->assertFalse((new ModuleRegistry)->isEnabled('fxmod'));

        config(['modules.env_toggles' => ['FXMOD' => true]]);
        $this->assertTrue((new ModuleRegistry)->isEnabled('fxmod'));
    }

    public function test_the_modules_config_collects_every_module_toggle_from_the_environment(): void
    {
        putenv('MODULE_FX_MOD_ENABLED=false');
        try {
            $config = require base_path('packages/core/config/modules.php');
        } finally {
            putenv('MODULE_FX_MOD_ENABLED');
        }

        $this->assertArrayHasKey('FX_MOD', $config['env_toggles']);
        $this->assertFalse($config['env_toggles']['FX_MOD']);
    }

    public function test_reserved_usernames_are_read_from_config(): void
    {
        config(['security.reserved_usernames' => 'magik, partition']);
        $validator = new UsernameValidator;

        $this->assertFalse($validator->validate('magik')['valid']);
        $this->assertFalse($validator->validate('partition2')['valid'], 'a reserved prefix');
        $this->assertTrue($validator->validate('admin')['valid'], 'a configured list replaces the defaults');

        config(['security.reserved_usernames' => '']);
        $this->assertFalse((new UsernameValidator)->validate('admin')['valid'], 'empty: the built-in defaults');
    }
}
