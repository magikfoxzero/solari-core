<?php

namespace NewSolari\Core\Tests\Feature\Testing;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Contracts\ControllerDispatcher as ControllerDispatcherContract;
use Illuminate\Routing\Controller as IlluminateController;
use NewSolari\Core\Testing\DispatchesActionsLikeWebos;
use NewSolari\Core\Testing\WebosControllerDispatcher;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * WebosControllerDispatcher, bound by DispatchesActionsLikeWebos: in webos (whose App\Http\Controllers\Controller
 * has no base class) every controller is dispatched exactly as Laravel does. The branch that skips the
 * callAction() a module service's App\Http\Controllers\Controller inherits cannot be built here (that class
 * has no parent in webos): each module service's tests/Feature/RoutedActionsArePublicTest.php tests it.
 */
class WebosControllerDispatcherTest extends TestCase
{
    use DispatchesActionsLikeWebos;

    #[Test]
    public function testTheTraitBindsTheDispatcher(): void
    {
        $this->assertInstanceOf(WebosControllerDispatcher::class, $this->app->make(ControllerDispatcherContract::class));
    }

    #[Test]
    public function testAWebosControllerIsCalledFromOutsideAsLaravelDoes(): void
    {
        $this->assertFalse(WebosControllerDispatcher::callsActionLikeWebos(new WebosDispatchBareFixture));
        $this->app['router']->get('/webos-dispatch/bare/shown', [WebosDispatchBareFixture::class, 'shown']);
        $this->app['router']->get('/webos-dispatch/bare/hidden', [WebosDispatchBareFixture::class, 'hidden']);

        $this->getJson('/webos-dispatch/bare/shown')->assertOk()->assertExactJson(['ok' => 'shown']);
        $this->getJson('/webos-dispatch/bare/hidden')->assertStatus(500);
    }

    #[Test]
    public function testAControllerWithItsOwnCallActionKeepsIt(): void
    {
        $this->assertFalse(WebosControllerDispatcher::callsActionLikeWebos(new WebosDispatchOwnCallActionFixture));
        $this->app['router']->get('/webos-dispatch/own/hidden', [WebosDispatchOwnCallActionFixture::class, 'hidden']);

        $this->getJson('/webos-dispatch/own/hidden')->assertOk()->assertExactJson(['ok' => 'hidden via own callAction']);
    }

    #[Test]
    public function testAnIlluminateControllerOutsideTheAppControllerKeepsCallAction(): void
    {
        $this->assertFalse(WebosControllerDispatcher::callsActionLikeWebos(new WebosDispatchIlluminateFixture));
        $this->app['router']->get('/webos-dispatch/illuminate/hidden', [WebosDispatchIlluminateFixture::class, 'hidden']);

        $this->getJson('/webos-dispatch/illuminate/hidden')->assertOk()->assertExactJson(['ok' => 'hidden via Illuminate callAction']);
    }
}

class WebosDispatchBareFixture extends \App\Http\Controllers\Controller
{
    public function shown(): JsonResponse
    {
        return new JsonResponse(['ok' => 'shown']);
    }

    protected function hidden(): JsonResponse
    {
        return new JsonResponse(['ok' => 'hidden']);
    }
}

class WebosDispatchOwnCallActionFixture extends \App\Http\Controllers\Controller
{
    /** @param array<array-key, mixed> $parameters */
    public function callAction(string $method, array $parameters): mixed
    {
        return $this->{$method}(...array_values($parameters));
    }

    protected function hidden(): JsonResponse
    {
        return new JsonResponse(['ok' => 'hidden via own callAction']);
    }
}

class WebosDispatchIlluminateFixture extends IlluminateController
{
    protected function hidden(): JsonResponse
    {
        return new JsonResponse(['ok' => 'hidden via Illuminate callAction']);
    }
}
