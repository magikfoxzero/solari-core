<?php

namespace NewSolari\Core\Testing;

use Illuminate\Routing\Router;
use PHPUnit\Framework\Assert;
use ReflectionClass;

/**
 * Test guard: every controller action an app's routes name exists and is public.
 *
 * Why public: webos serves every module's routes, and its App\Http\Controllers\Controller is
 * `abstract class Controller { }` with no base class, so core's BaseController (which extends it) and
 * every module controller have no callAction(). Laravel's ControllerDispatcher::dispatch() then calls
 * `$controller->{$method}(...)` from outside the class, and a protected or private action fails with
 * "Call to protected method ...::x() from scope Illuminate\Routing\ControllerDispatcher": a 500. A
 * module's standalone service extends Illuminate\Routing\Controller, whose public callAction() calls the
 * action from inside the class, so there the same action works and the module's own HTTP tests pass:
 * they cannot see the webos failure. (mut8-routes, wave 8, 2026-12-12: the visibility mutants of routed
 * actions had been classed as equivalent "because the router uses callAction"; under webos they are not.)
 *
 * Use: one test per app, e.g. a module service's tests/Feature/RoutedActionsArePublicTest.php:
 *     RoutedActionsArePublic::assert($this->app['router'], ['NewSolari\\Folders\\']);
 * Every route of the app is checked, whatever its namespace. $namespaces keeps the check from being
 * vacuous: each must be the namespace of at least one routed controller, or the app's routes were not
 * loaded and nothing of that module was checked. A closure route names no controller action: skipped.
 *
 * Why two mechanisms: this check is fast, names the route, and covers actions no HTTP test reaches. But a
 * mutation run (Infection, --only-covering-test-cases) runs for a visibility mutant only the tests that
 * execute a line of the mutated method, and this check executes none, so it never kills one. The module
 * services' TestCases therefore also use DispatchesActionsLikeWebos (WebosControllerDispatcher): their HTTP
 * tests then call actions as webos does, and the tests that cover an action fail when it is not public.
 */
final class RoutedActionsArePublic
{
    /**
     * @param  non-empty-list<string>  $namespaces  class-name prefixes (ending in a backslash) that must
     *                                             each be routed at least once
     */
    public static function assert(Router $router, array $namespaces): void
    {
        $problems = [];
        $routed = array_fill_keys($namespaces, 0);
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $uses = $route->getAction('uses');
            if (! is_string($uses)) {
                continue;
            }
            $at = strpos($uses, '@');
            $class = ltrim($at === false ? $uses : substr($uses, 0, $at), '\\');
            $method = $at === false ? '__invoke' : substr($uses, $at + 1);
            foreach ($namespaces as $namespace) {
                if (str_starts_with($class, $namespace)) {
                    $routed[$namespace]++;
                }
            }
            $problem = self::problem($class, $method);
            if ($problem !== null) {
                $problems[] = implode('|', $route->methods()).' '.$route->uri().' -> '.$class.'@'.$method.': '.$problem;
            }
        }
        Assert::assertSame([], $problems, 'Routed controller actions that are missing or not public. Under webos '
            .'(no callAction()) Laravel calls a routed action from outside its class, so each of these answers 500 there:'
            ."\n  ".implode("\n  ", $problems));
        foreach ($routed as $namespace => $count) {
            Assert::assertGreaterThan(0, $count, "No route names a controller in {$namespace}: its routes were "
                .'not loaded, so this guard checked nothing of it');
        }
    }

    /** Why the router cannot call $class::$method() from outside the class, or null when it can. */
    private static function problem(string $class, string $method): ?string
    {
        if (! class_exists($class)) {
            return 'no such controller class';
        }
        $reflection = new ReflectionClass($class);
        if (! $reflection->hasMethod($method)) {
            return 'the controller has no method '.$method;
        }
        $action = $reflection->getMethod($method);
        if ($action->isPublic()) {
            return null;
        }

        return ($action->isProtected() ? 'protected' : 'private').' (declared in '.$action->getDeclaringClass()->getName().')';
    }
}
