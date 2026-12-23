<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Identity's SystemController runs these commands of core's through Artisan::call() in a web request (mod_php).
 * There runningInConsole() is false, so a command registered only behind it does not exist and the route answers
 * 500 (CommandNotFoundException); the tests run in a console, where every command is registered, and did not see it.
 */
class CommandsRunByARouteExistInAWebRequestTest extends TestCase
{
    #[Test]
    public function test_the_commands_a_route_runs_exist_in_a_web_request(): void
    {
        $before = $_ENV['APP_RUNNING_IN_CONSOLE'] ?? null;
        $_ENV['APP_RUNNING_IN_CONSOLE'] = $_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';
        try {
            ConsoleApplication::forgetBootstrappers(); // static: this test's own application registered its commands there
            $web = $this->createApplication();
            $this->assertFalse($web->runningInConsole());
            $commands = array_keys($web->make(Kernel::class)->all());
        } finally {
            // the test's own application again
            Container::setInstance($this->app);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->app);
            Model::setConnectionResolver($this->app->make('db'));
            unset($_ENV['APP_RUNNING_IN_CONSOLE'], $_SERVER['APP_RUNNING_IN_CONSOLE']);
            if ($before !== null) {
                $_ENV['APP_RUNNING_IN_CONSOLE'] = $before;
            }
        }

        $this->assertSame([], array_values(array_diff(['idempotency:cleanup', 'archive:records', 'archive:purge'], $commands)));
    }
}
