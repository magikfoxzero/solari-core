<?php

namespace NewSolari\Core\Tests\Feature\Http;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use NewSolari\Core\Security\CorsMiddleware;
use NewSolari\Core\Security\NaughtyWordsFilter;
use NewSolari\Core\Security\RateLimitingMiddleware;
use NewSolari\Core\Security\RefuseNonFiniteNumbers;
use NewSolari\Core\Security\RequestIdMiddleware;
use NewSolari\Core\Security\SecurityHeadersMiddleware;
use NewSolari\Core\Security\SecurityMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A JSON body with a number that is not finite once PHP reads it (1e999, -1e999, a 400-digit
 * integer: json_decode makes them INF or -INF) answers 422 with the number's dotted path in
 * `errors`, in the platform's shape, and no route code runs (Security\RefuseNonFiniteNumbers, the
 * last global middleware of every app; REVIEW-OQA MEDIUM 1, 2026-12-22). A path longer than 100
 * bytes is named by its first 100, so the answer stays under 3 KB. Finite numbers, the same numbers
 * sent as text and bodies that are not JSON are what they were.
 *
 * Failing-first: on the code before, a bounded field (`numeric` with between, min/max, gt/lte)
 * answered 500 (the size rules hand "INF" to Brick's BigNumber::of(), whose NumberFormatException
 * the validator does not catch), a field with no rule reached the route as INF (200), and no app's
 * kernel had the middleware. With the middleware naming the whole path (its first version), a long
 * key's 422 was many times the body (REVIEW-FINITE LOW 2). The finite, text and non-JSON cases pin
 * what is kept.
 */
class NonFiniteJsonNumbersAreRefusedTest extends TestCase
{
    use RefreshDatabase;

    private const BOUNDED = '/api/test-finite/bounded';

    /** @var list<array<array-key, mixed>> what the routes ran with */
    private static array $handled = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$handled = [];
        config(['ratelimits.global.max_attempts' => 10000, 'ratelimits.global.max_attempts_limit' => 10000]);
        Route::prefix('api/test-finite')->group(function () {
            Route::match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], '/bounded', function (Request $request) {
                self::$handled[] = $request->validate([
                    'x' => 'nullable|numeric|between:-100000,100000',
                    'w' => 'nullable|numeric|min:50|max:800',
                    'items' => 'nullable|array',
                    'items.*.v' => 'nullable|numeric|gt:0|lte:10',
                ]);

                return response()->json(['value' => true, 'code' => 200]);
            });
            Route::post('/unbounded', function (Request $request) {
                self::$handled[] = $request->all();

                return response()->json(['value' => true, 'code' => 200]);
            });
            Route::post('/signed-in', function (Request $request) {
                self::$handled[] = $request->all();

                return response()->json(['value' => true, 'code' => 200]);
            })->middleware('auth.api');
        });
    }

    /** @return array<string, array{0: string, 1: string}> a JSON body, the path the 422 names */
    public static function nonFiniteBodies(): array
    {
        return [
            '1e999' => ['{"x": 1e999}', 'x'],
            '-1e999' => ['{"x": -1e999}', 'x'],
            'a 400-digit integer' => ['{"w": '.str_repeat('9', 400).'}', 'w'],
            'in a list of objects' => ['{"items": [{"v": 1}, {"v": 1e999}]}', 'items.1.v'],
            'deep, under no rule' => ['{"x": 1, "deep": {"a": [[0, -1e400]]}}', 'deep.a.0.1'],
            'the first of several' => ['{"x": 5, "y": -1e999, "z": 1e999}', 'y'],
            'a top-level list' => ['[1, 1e999]', '1'],
        ];
    }

    #[Test]
    #[DataProvider('nonFiniteBodies')]
    public function a_non_finite_json_number_is_a_422_that_names_it_and_runs_nothing(string $body, string $path): void
    {
        $response = $this->send('POST', self::BOUNDED, $body);

        $this->assertRefused($response, $path);
    }

    /** @return array<string, array{0: string, 1: string}> a JSON body, the path the 422 names */
    public static function longPaths(): array
    {
        return [
            // REVIEW-FINITE LOW 2's body, shorter: named in full, its path made the answer 12 times the body
            'a long key of two-byte characters, cut before the one it would split' => [
                '{"a'.str_repeat("\u{e9}", 100000).'": 1e999}', 'a'.str_repeat("\u{e9}", 49).'...'],
            // the most JSON bytes per byte of the path: a control character is 6 (\u0001)
            'a long key of control characters' => ['{"'.str_repeat('\u0001', 50000).'": 1e999}', str_repeat("\x01", 100).'...'],
            'a deep path' => [str_repeat('[', 300).'1e999'.str_repeat(']', 300), str_repeat('0.', 50).'...'],
        ];
    }

    #[Test]
    #[DataProvider('longPaths')]
    public function a_long_path_is_named_by_its_first_100_bytes_so_the_answer_stays_small(string $body, string $path): void
    {
        $response = $this->send('POST', self::BOUNDED, $body);

        $this->assertLessThan(3072, strlen((string) $response->getContent()), 'the answer\'s size');
        $this->assertRefused($response, $path);
    }

    #[Test]
    public function a_field_under_no_rule_is_refused_too(): void
    {
        $response = $this->send('POST', '/api/test-finite/unbounded', '{"note": {"weight": 1e999}}');

        $this->assertRefused($response, 'note.weight');
    }

    /** @return array<string, array{0: string}> */
    public static function methods(): array
    {
        return ['PUT' => ['PUT'], 'PATCH' => ['PATCH'], 'DELETE' => ['DELETE'], 'GET' => ['GET']];
    }

    #[Test]
    #[DataProvider('methods')]
    public function every_method_with_a_json_body_is_read(string $method): void
    {
        $this->assertRefused($this->send($method, self::BOUNDED, '{"x": 1e999}'), 'x');
    }

    /** @return array<string, array{0: string}> */
    public static function jsonTypes(): array
    {
        return [
            'with a charset' => ['application/json; charset=utf-8'],
            'a +json type' => ['application/vnd.api+json'],
            'text/json' => ['text/json'],
        ];
    }

    #[Test]
    #[DataProvider('jsonTypes')]
    public function every_json_content_type_is_read(string $type): void
    {
        $this->assertRefused($this->send('POST', self::BOUNDED, '{"x": 1e999}', $type), 'x');
    }

    #[Test]
    public function finite_numbers_reach_the_route_as_they_were(): void
    {
        $response = $this->send('POST', '/api/test-finite/unbounded',
            '{"x": 1.5, "w": 100, "items": [{"v": 0.5}], "big": 1e308, "tiny": 1e-999, "zero": -0.0, "s": "1e999", "n": null, "b": true}');

        $response->assertStatus(200);
        $this->assertSame([['x' => 1.5, 'w' => 100, 'items' => [['v' => 0.5]], 'big' => 1e308, 'tiny' => 0.0, 'zero' => -0.0,
            's' => '1e999', 'n' => null, 'b' => true]], self::$handled);
    }

    #[Test]
    public function a_finite_body_passes_the_bounded_rules_as_before(): void
    {
        $this->send('POST', self::BOUNDED, '{"x": -99999.5, "w": 800, "items": [{"v": 10}]}')->assertStatus(200);

        $this->assertSame([['x' => -99999.5, 'w' => 800, 'items' => [['v' => 10]]]], self::$handled);
    }

    #[Test]
    public function the_number_as_text_is_left_to_the_validator(): void
    {
        $response = $this->send('POST', self::BOUNDED, '{"x": "1e999"}');

        $response->assertStatus(422);
        $this->assertSame(['x' => ['The x field must be between -100000 and 100000.']], $response->json('errors'));
        $this->assertSame([], self::$handled);
    }

    #[Test]
    public function a_form_body_is_text_left_to_the_validator(): void
    {
        $server = $this->transformHeadersToServerVars(['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json']);
        $response = $this->call('POST', self::BOUNDED, ['x' => '1e999'], [], [], $server);

        $response->assertStatus(422);
        $this->assertSame(['x' => ['The x field must be between -100000 and 100000.']], $response->json('errors'));
        $this->assertSame([], self::$handled);
    }

    #[Test]
    public function a_body_that_is_not_json_is_not_read_as_json(): void
    {
        // a DELETE's content type is not checked (SecurityMiddleware checks POST, PUT and PATCH):
        // a JSON text sent as text/plain is no input of the request, so no number of it is
        $this->send('DELETE', self::BOUNDED, '{"x": 1e999}', 'text/plain')->assertStatus(200);

        $this->assertSame([[]], self::$handled);
    }

    #[Test]
    public function it_is_the_last_global_middleware_so_the_422_carries_the_global_headers(): void
    {
        $global = $this->app->make(HttpKernel::class)->getGlobalMiddleware();

        $this->assertSame(RefuseNonFiniteNumbers::class, end($global));
        $this->assertSame([RefuseNonFiniteNumbers::class], array_values(array_filter($global, fn ($m) => $m === RefuseNonFiniteNumbers::class)));
        foreach ([CorsMiddleware::class, SecurityMiddleware::class, RequestIdMiddleware::class, RateLimitingMiddleware::class,
            SecurityHeadersMiddleware::class, NaughtyWordsFilter::class] as $before) {
            $this->assertContains($before, $global);
        }

        $response = $this->send('POST', self::BOUNDED, '{"x": 1e999}');
        $this->assertRefused($response, 'x');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertNotSame('', (string) $response->headers->get('X-Request-ID'));
    }

    #[Test]
    public function it_runs_before_the_routes_own_middleware(): void
    {
        // the body is refused whoever sends it: it is the request's own malformed text, and its
        // answer says nothing of the route or of who may use it
        $this->send('POST', '/api/test-finite/signed-in', '{"x": 1}')->assertStatus(401);
        $this->assertRefused($this->send('POST', '/api/test-finite/signed-in', '{"x": 1e999}'), 'x');
    }

    private function send(string $method, string $uri, string $body, string $type = 'application/json'): TestResponse
    {
        $server = $this->transformHeadersToServerVars(['Content-Type' => $type, 'Accept' => 'application/json']);

        return $this->call($method, $uri, [], [], [], $server, $body);
    }

    private function assertRefused(TestResponse $response, string $path): void
    {
        $message = "The {$path} field must be a finite number.";
        $this->assertSame(422, $response->getStatusCode(), substr((string) $response->getContent(), 0, 300));
        $this->assertSame(['value' => false, 'result' => $message, 'code' => 422, 'message' => $message, 'errors' => [$path => [$message]]],
            $response->json());
        $this->assertSame([], self::$handled, 'no route code ran');
    }
}
