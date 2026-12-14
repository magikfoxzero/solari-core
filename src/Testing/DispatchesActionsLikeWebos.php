<?php

namespace NewSolari\Core\Testing;

use Illuminate\Container\Container;
use Illuminate\Routing\Contracts\ControllerDispatcher as ControllerDispatcherContract;

/**
 * For a module service's tests/TestCase.php: every HTTP test then dispatches routed actions as webos does
 * (WebosControllerDispatcher, which says why), so a protected or private routed action fails the tests that
 * reach it, as it answers 500 under webos. Laravel's TestCase calls setUp<TraitName>() for each trait of the
 * test class after the application is created (InteractsWithTestCaseLifecycle::setUpTraits()); a test that
 * binds a dispatcher of its own afterwards replaces this one for that test.
 *
 * The companion check RoutedActionsArePublic names every non-public routed action by reflection; this trait
 * is what makes a mutation run's covering tests kill a routed action's visibility mutant (see
 * WebosControllerDispatcher, "Why two mechanisms").
 */
trait DispatchesActionsLikeWebos
{
    protected function setUpDispatchesActionsLikeWebos(): void
    {
        $this->app->bind(ControllerDispatcherContract::class, static fn (Container $app) => new WebosControllerDispatcher($app));
    }
}
