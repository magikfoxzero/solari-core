<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use NewSolari\Core\Security\RefuseNonFiniteNumbers;
use NewSolari\Core\Security\SecurityMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * RefuseNonFiniteNumbers' path of the first non-finite number of a decoded body, how the 422 names
 * it (cut to 100 bytes), and how it is put on an app's kernel (CoreServiceProvider::boot() calls
 * appendTo() through callAfterResolving(): at once when the kernel is made already, as in
 * production, else when it is made, as in a test; the requests themselves:
 * Feature\Http\NonFiniteJsonNumbersAreRefusedTest).
 */
class RefuseNonFiniteNumbersTest extends TestCase
{
    /** @return array<string, array{0: array<array-key, mixed>, 1: ?string}> */
    public static function bodies(): array
    {
        return [
            'nothing' => [[], null],
            'finite values of every type' => [['i' => 1, 'f' => -2.5, 'max' => PHP_FLOAT_MAX, 's' => '1e999', 'inf' => 'INF', 'n' => null,
                'b' => false, 'list' => [0, 1.0, ['deep' => 3.25]]], null],
            'INF' => [['a' => INF], 'a'],
            '-INF' => [['a' => 1, 'b' => -INF], 'b'],
            'NAN' => [['a' => NAN], 'a'],
            'nested under text keys' => [['a' => ['b' => ['c' => INF]]], 'a.b.c'],
            'nested under list keys' => [[['x' => 1], [0, [2, -INF]]], '1.1.1'],
            'the first in body order, depth first' => [['a' => ['b' => 1, 'c' => [INF]], 'd' => NAN], 'a.c.0'],
            'after a finite subtree' => [['a' => ['b' => 1.5], 'c' => INF], 'c'],
            'a key with a dot is joined as it is' => [['a.b' => ['c' => INF]], 'a.b.c'],
        ];
    }

    /** @param array<array-key, mixed> $body */
    #[Test]
    #[DataProvider('bodies')]
    public function the_path_of_the_first_non_finite_number(array $body, ?string $path): void
    {
        $this->assertSame($path, RefuseNonFiniteNumbers::firstNonFinitePath($body));
    }

    #[Test]
    public function the_walk_builds_no_path_on_the_way_down(): void
    {
        // 49 levels under one 16 KB key (REVIEW-FINITE NIT 3): a prefix built at every level held
        // 16 KB x (1 + 2 + ... + 48), 19 MB, at the deepest one; the keys and the one path built on
        // the hit are under 1 MB
        $key = str_repeat('k', 16384);
        $body = [$key => INF];
        for ($level = 1; $level < 49; $level++) {
            $body = [$key => $body];
        }

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $path = RefuseNonFiniteNumbers::firstNonFinitePath($body);
        $grown = memory_get_peak_usage() - $before;

        $this->assertSame(implode('.', array_fill(0, 49, $key)), $path);
        $this->assertLessThan(4 * 1024 * 1024, $grown);
    }

    /** @return array<string, array{0: string, 1: string}> a path, as the 422 names it */
    public static function paths(): array
    {
        return [
            'nothing' => ['', ''],
            'a short path' => ['items.1.v', 'items.1.v'],
            '100 bytes: whole' => [str_repeat('a', 100), str_repeat('a', 100)],
            '101 bytes: the first 100, marked' => [str_repeat('a', 101), str_repeat('a', 100).'...'],
            'a long one' => [str_repeat('0.', 5000).'0', str_repeat('0.', 50).'...'],
            'a two-byte character the cut would split: left out' => ['a'.str_repeat("\u{e9}", 50), 'a'.str_repeat("\u{e9}", 49).'...'],
            'a four-byte character the cut would split: left out' => [str_repeat('a', 98)."\u{1F600}b", str_repeat('a', 98).'...'],
            'a two-byte character that ends at byte 100: kept' => [str_repeat("\u{e9}", 51), str_repeat("\u{e9}", 50).'...'],
        ];
    }

    #[Test]
    #[DataProvider('paths')]
    public function the_path_is_named_by_at_most_100_bytes_cut_on_a_character_boundary(string $path, string $named): void
    {
        $this->assertSame($named, RefuseNonFiniteNumbers::named($path));
        $this->assertTrue(mb_check_encoding($named, 'UTF-8'));
    }

    #[Test]
    public function it_is_pushed_last_onto_a_framework_kernel_once(): void
    {
        $kernel = new Kernel($this->app, $this->app->make(Router::class));
        $kernel->setGlobalMiddleware([SecurityMiddleware::class]);

        RefuseNonFiniteNumbers::appendTo($kernel);
        RefuseNonFiniteNumbers::appendTo($kernel);

        $this->assertSame([SecurityMiddleware::class, RefuseNonFiniteNumbers::class], $kernel->getGlobalMiddleware());
    }

    #[Test]
    public function the_provider_appends_it_to_this_apps_kernel(): void
    {
        $global = $this->app->make(HttpKernelContract::class)->getGlobalMiddleware();

        $this->assertSame(RefuseNonFiniteNumbers::class, end($global));
    }

    #[Test]
    public function the_provider_appends_it_when_the_kernel_is_made_before_the_providers_boot(): void
    {
        // the production order (public/index.php: Application::handleRequest() makes the HTTP kernel,
        // whose handle() then bootstraps the app, so the providers boot with the kernel made already;
        // REVIEW-FINITE LOW 1). A test's app boots first and makes the kernel at its first request.
        $app = require $this->app->basePath('bootstrap/app.php');
        try {
            $kernel = $app->make(HttpKernelContract::class);
            $this->assertInstanceOf(Kernel::class, $kernel);
            $this->assertFalse($app->isBooted());
            $before = $kernel->getGlobalMiddleware();
            $kernel->bootstrap();
            $this->assertTrue($app->isBooted());
            $after = $kernel->getGlobalMiddleware();
        } finally {
            // bootstrap/app.php made the new app the container's and the facades' own: give them back
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
            Facade::clearResolvedInstances();
        }

        $this->assertContains(SecurityMiddleware::class, $before);
        $this->assertNotContains(RefuseNonFiniteNumbers::class, $before);
        $this->assertSame(RefuseNonFiniteNumbers::class, end($after));
        $this->assertSame([RefuseNonFiniteNumbers::class], array_values(array_filter($after, fn ($m) => $m === RefuseNonFiniteNumbers::class)));
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function otherKernels(): array
    {
        return [
            'an object' => [new \stdClass, 'stdClass'],
            'nothing' => [null, 'null'],
        ];
    }

    #[Test]
    #[DataProvider('otherKernels')]
    public function a_kernel_without_a_global_list_is_refused_not_skipped(mixed $kernel, string $type): void
    {
        try {
            RefuseNonFiniteNumbers::appendTo($kernel);
            $this->fail('no exception');
        } catch (\LogicException $e) {
            $this->assertSame(RefuseNonFiniteNumbers::class." needs the framework's HTTP kernel, not {$type}", $e->getMessage());
        }
    }
}
