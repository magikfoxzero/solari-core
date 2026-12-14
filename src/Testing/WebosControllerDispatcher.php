<?php

namespace NewSolari\Core\Testing;

use App\Http\Controllers\Controller as AppController;
use Illuminate\Routing\Controller as IlluminateController;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Route;
use ReflectionMethod;

/**
 * Test dispatcher: calls a routed controller action the way webos does. A module service's tests bind it
 * through DispatchesActionsLikeWebos (`use DispatchesActionsLikeWebos;` in the service's tests/TestCase.php).
 *
 * A module service's App\Http\Controllers\Controller extends Illuminate\Routing\Controller, whose public
 * callAction() calls the action from inside the class, so a protected action works there. webos serves the
 * same routes, but its App\Http\Controllers\Controller is `abstract class Controller { }`: no controller has
 * callAction(), Laravel's ControllerDispatcher calls `$controller->{$method}(...)` from outside the class, and
 * a protected or private action answers 500 ("Call to protected method ..."). With this dispatcher a module's
 * HTTP tests see what webos does. Only the callAction() a controller inherits from Illuminate's Controller
 * through the service's App\Http\Controllers\Controller is skipped (the one difference between the two
 * apps); a controller with a callAction() of its own, or one extending Illuminate's Controller directly, is
 * dispatched as Laravel always does (webos keeps those too).
 *
 * A difference that stays: an action the controller does not have. webos answers Error ("Call to undefined
 * method ..."); a service's controller still has Illuminate's Controller::__call(), so the services answer
 * BadMethodCallException ("Method ... does not exist."), with this dispatcher as without it.
 *
 * Why two mechanisms (mut8-routes, wave 8, 2026-12-12): RoutedActionsArePublic is a fast reflection check
 * that names the route and also covers actions no HTTP test reaches; but a mutation run (Infection,
 * --only-covering-test-cases) runs for a visibility mutant only the tests that execute a line of the method,
 * and the reflection check executes none. This dispatcher makes exactly those covering HTTP tests fail on a
 * non-public action, so Infection counts the mutant as killed.
 */
final class WebosControllerDispatcher extends ControllerDispatcher
{
    /**
     * @param  object  $controller
     * @param  string  $method
     * @return mixed
     */
    public function dispatch(Route $route, $controller, $method)
    {
        if (! self::callsActionLikeWebos($controller)) {
            return parent::dispatch($route, $controller, $method);
        }
        $parameters = $this->resolveParameters($route, $controller, $method);

        return $controller->{$method}(...array_values($parameters));
    }

    /** True when webos would call this controller's actions from outside the class (it has no callAction() there). */
    public static function callsActionLikeWebos(object $controller): bool
    {
        return $controller instanceof AppController
            && method_exists($controller, 'callAction')
            && (new ReflectionMethod($controller, 'callAction'))->getDeclaringClass()->getName() === IlluminateController::class;
    }
}
