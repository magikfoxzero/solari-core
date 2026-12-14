<?php

namespace NewSolari\Core\Tests\Feature\Testing;

use Illuminate\Routing\Router;
use NewSolari\Core\Testing\RoutedActionsArePublic;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * NewSolari\Core\Testing\RoutedActionsArePublic: every action webos routes is public (webos has no
 * callAction(), so a non-public routed action answers 500 there), and the guard itself fails on each
 * kind of unreachable action, names the route, and is not vacuous.
 */
class RoutedActionsArePublicTest extends TestCase
{
    private const FIXTURES = 'NewSolari\\Core\\Tests\\Feature\\Testing\\';

    /** Every namespace whose controllers webos routes (core, identity and the 34 other modules). */
    private const WEBOS_NAMESPACES = [
        'NewSolari\\Core\\', 'NewSolari\\Identity\\', 'NewSolari\\AIService\\', 'NewSolari\\BlockNotes\\',
        'NewSolari\\Bottles\\', 'NewSolari\\BroadcastMessages\\', 'NewSolari\\Budgets\\', 'NewSolari\\Chat\\',
        'NewSolari\\Entities\\', 'NewSolari\\EventPlanning\\', 'NewSolari\\Events\\', 'NewSolari\\Files\\',
        'NewSolari\\Folders\\', 'NewSolari\\Friends\\', 'NewSolari\\Hypotheses\\', 'NewSolari\\IAP\\',
        'NewSolari\\InventoryObjects\\', 'NewSolari\\Investigations\\', 'NewSolari\\Invoices\\',
        'NewSolari\\LoginBanners\\', 'NewSolari\\Motives\\', 'NewSolari\\News\\', 'NewSolari\\Notes\\',
        'NewSolari\\NotificationCenter\\', 'NewSolari\\People\\', 'NewSolari\\Places\\',
        'NewSolari\\PrivateMessages\\', 'NewSolari\\Prompts\\', 'NewSolari\\PushNotifications\\',
        'NewSolari\\Receipts\\', 'NewSolari\\ReferenceMaterials\\', 'NewSolari\\Support\\', 'NewSolari\\Tags\\',
        'NewSolari\\Tasks\\', 'NewSolari\\WebSocket\\', 'NewSolari\\YouTubeTranscripts\\',
    ];

    private function router(): Router
    {
        return new Router($this->app['events'], $this->app);
    }

    /** @param non-empty-list<string> $namespaces */
    private function failureOf(Router $router, array $namespaces = [self::FIXTURES]): string
    {
        try {
            RoutedActionsArePublic::assert($router, $namespaces);
        } catch (AssertionFailedError $e) {
            return $e->getMessage();
        }
        $this->fail('the guard passed');
    }

    #[Test]
    public function testEveryActionWebosRoutesIsPublic(): void
    {
        RoutedActionsArePublic::assert($this->app['router'], self::WEBOS_NAMESPACES);
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function testPublicActionsInvokablesAndClosuresPass(): void
    {
        $router = $this->router();
        $router->get('a', [RoutedActionsFixtureController::class, 'shown']);
        $router->get('b', RoutedActionsInvokableFixture::class);
        $router->get('c', fn () => 'a closure names no action');
        $router->get('d', [RoutedActionsFixtureController::class, 'inheritedPublic']);

        RoutedActionsArePublic::assert($router, [self::FIXTURES]);
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function testAProtectedActionFailsWithTheRouteAndTheDeclaringClass(): void
    {
        $router = $this->router();
        $router->get('fine', [RoutedActionsFixtureController::class, 'shown']);
        $router->post('hidden/{id}', [RoutedActionsFixtureController::class, 'hidden']);

        $message = $this->failureOf($router);

        $this->assertStringContainsString('POST hidden/{id} -> '.RoutedActionsFixtureController::class.'@hidden: protected (declared in '
            .RoutedActionsFixtureController::class.')', $message);
        $this->assertStringNotContainsString('@shown', $message);
        $this->assertStringContainsString('answers 500', $message);
    }

    #[Test]
    public function testAProtectedActionInheritedFromAParentNamesTheParent(): void
    {
        $router = $this->router();
        $router->get('inherited', [RoutedActionsFixtureController::class, 'inheritedProtected']);

        $this->assertStringContainsString('GET|HEAD inherited -> '.RoutedActionsFixtureController::class
            .'@inheritedProtected: protected (declared in '.RoutedActionsFixtureBase::class.')', $this->failureOf($router));
    }

    #[Test]
    public function testAPrivateActionFails(): void
    {
        $router = $this->router();
        $router->get('secret', [RoutedActionsFixtureController::class, 'secret']);

        $this->assertStringContainsString('@secret: private (declared in '.RoutedActionsFixtureController::class.')', $this->failureOf($router));
    }

    #[Test]
    public function testAMissingMethodAndAMissingClassFailTogether(): void
    {
        $router = $this->router();
        $router->get('nope', [RoutedActionsFixtureController::class, 'nope']);
        $router->get('gone', [self::FIXTURES.'NoSuchController', 'index']);

        $message = $this->failureOf($router);

        $this->assertStringContainsString('GET|HEAD nope -> '.RoutedActionsFixtureController::class.'@nope: the controller has no method nope', $message);
        $this->assertStringContainsString('GET|HEAD gone -> '.self::FIXTURES.'NoSuchController@index: no such controller class', $message);
    }

    #[Test]
    public function testAUsesStringWithoutAnAtNamesInvoke(): void
    {
        // Laravel's RouteAction::parse() always appends @__invoke; an action set afterwards is not parsed.
        $router = $this->router();
        $router->get('raw', [RoutedActionsFixtureController::class, 'shown'])
            ->setAction(['uses' => RoutedActionsFixtureController::class]);

        $this->assertStringContainsString('GET|HEAD raw -> '.RoutedActionsFixtureController::class.'@__invoke: the controller has no method __invoke',
            $this->failureOf($router));
    }

    #[Test]
    public function testALeadingBackslashCountsForItsNamespace(): void
    {
        $router = $this->router();
        $router->get('slash', '\\'.RoutedActionsFixtureController::class.'@shown');

        RoutedActionsArePublic::assert($router, [self::FIXTURES]);
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function testANamespaceNoRouteNamesFails(): void
    {
        $router = $this->router();
        $router->get('a', [RoutedActionsFixtureController::class, 'shown']);

        $this->assertStringContainsString('No route names a controller in Nowhere\\Else\\: its routes were not loaded',
            $this->failureOf($router, [self::FIXTURES, 'Nowhere\\Else\\']));
        // a prefix, not a substring: the fixtures' namespace contains "Feature\Testing\" but does not start with it
        $this->assertStringContainsString('No route names a controller in Feature\\Testing\\:',
            $this->failureOf($router, ['Feature\\Testing\\']));
    }

    #[Test]
    public function testAnEmptyRouterFailsAsVacuous(): void
    {
        $this->assertStringContainsString('No route names a controller in '.self::FIXTURES, $this->failureOf($this->router()));
    }
}

abstract class RoutedActionsFixtureBase
{
    public function inheritedPublic(): string
    {
        return 'inherited public';
    }

    protected function inheritedProtected(): string
    {
        return 'inherited protected';
    }
}

class RoutedActionsFixtureController extends RoutedActionsFixtureBase
{
    public function shown(): string
    {
        return 'public';
    }

    protected function hidden(): string
    {
        return 'protected';
    }

    private function secret(): string
    {
        return 'private';
    }
}

class RoutedActionsInvokableFixture
{
    public function __invoke(): string
    {
        return 'invoked';
    }
}
