<?php

namespace NewSolari\Core\Tests\Unit\Http;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Foundation\MaintenanceMode as MaintenanceModeContract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Http\ApiExceptionRenderer;
use NewSolari\Core\Security\MaintenanceMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * ApiExceptionRenderer::render() on its own (tests/Feature/ApiExceptionShapeTest goes through
 * routes):
 *  - an api/* request renders in the app's shape whatever it accepts, and so does any request
 *    that expects JSON; only a request that is neither keeps the framework's rendering;
 *  - a validation error's `result` is the first non-empty message at the head of a field's list
 *    (a field whose messages are empty or not a list is skipped), `message` the framework's
 *    summary; one with a response of its own is left to the handler, which returns that response;
 *  - an authorization error says its status (else 403) and its message (else the status text);
 *  - only a 503 while the app is down for maintenance carries `maintenance` and `retry_after`
 *    (the exception's Retry-After, else MaintenanceMode's default).
 */
class ApiExceptionRendererTest extends TestCase
{
    private static function request(string $uri = '/api/notes/n-1', string $accept = 'application/json'): Request
    {
        return Request::create($uri, 'GET', [], [], [], ['HTTP_ACCEPT' => $accept]);
    }

    /** @return array<string, mixed> */
    private static function rendered(\Throwable $e, ?Request $request = null): array
    {
        $response = ApiExceptionRenderer::render($e, $request ?? self::request());
        self::assertNotNull($response, 'rendered by the framework instead');
        $data = $response->getData(true);
        self::assertIsArray($data);

        return $data;
    }

    private function downForMaintenance(bool $down): void
    {
        $this->app->instance(MaintenanceModeContract::class, new class($down) implements MaintenanceModeContract
        {
            public function __construct(private bool $down) {}

            public function activate(array $payload): void {}

            public function deactivate(): void {}

            public function active(): bool
            {
                return $this->down;
            }

            public function data(): array
            {
                return [];
            }
        });
    }

    #[Test]
    public function test_an_api_request_renders_in_the_app_shape_whatever_it_accepts(): void
    {
        $this->assertSame(
            ['value' => false, 'result' => 'No such note', 'code' => 404, 'message' => 'No such note'],
            self::rendered(new HttpException(404, 'No such note'), self::request('/api/notes/n-1', 'text/html')),
        );
    }

    #[Test]
    public function test_an_exception_without_a_message_says_its_status(): void
    {
        $this->assertSame(
            ['value' => false, 'result' => 'Not Found', 'code' => 404, 'message' => 'Not Found'],
            self::rendered(new HttpException(404)),
        );
        $this->assertSame('Too Many Requests', self::rendered(new HttpException(429))['result']);
        $this->assertSame('Error', self::rendered(new HttpException(599))['result'], 'a status with no standard text');
    }

    #[Test]
    public function test_a_request_expecting_json_renders_in_the_app_shape_outside_the_api_too(): void
    {
        $this->assertSame(
            ['value' => false, 'result' => 'No such page', 'code' => 404, 'message' => 'No such page'],
            self::rendered(new HttpException(404, 'No such page'), self::request('/web/page', 'application/json')),
        );
        $this->assertNull(ApiExceptionRenderer::render(new HttpException(404, 'No such page'), self::request('/web/page', 'text/html')));
    }

    #[Test]
    public function test_a_validation_error_names_its_first_non_empty_message_and_keeps_the_summary(): void
    {
        $e = ValidationException::withMessages(['title' => '', 'size' => ['The size must be an integer.', 'The size is too big.']]);

        $json = self::rendered($e);

        $this->assertSame('The size must be an integer.', $json['result'], 'an empty message is skipped');
        $this->assertSame($e->getMessage(), $json['message'], 'message: the framework summary');
        $this->assertNotSame($json['result'], $json['message']);
        $this->assertSame(422, $json['code']);
        $this->assertSame(['title' => [''], 'size' => ['The size must be an integer.', 'The size is too big.']], $json['errors']);
        $this->assertSame(['value', 'result', 'code', 'message', 'errors'], array_keys($json));
    }

    #[Test]
    public function test_a_field_whose_messages_are_not_a_list_is_skipped(): void
    {
        // ValidationException's constructor summarizes the bag (MessageBag::all() takes lists only),
        // so the messages are merged into the exception's own bag afterwards, as a handler or
        // listener could; render() reads them then
        $validator = Validator::make([], []);
        $e = new ValidationException($validator);
        $validator->errors()->merge(['title' => ['first' => 'The title is odd.'], 'size' => ['The size must be an integer.']]);

        $json = self::rendered($e);

        $this->assertSame('The size must be an integer.', $json['result']);
        $this->assertSame(['title' => ['first' => 'The title is odd.'], 'size' => ['The size must be an integer.']], $json['errors']);
    }

    #[Test]
    public function test_a_validation_error_with_a_response_of_its_own_keeps_it(): void
    {
        $e = new ValidationException(Validator::make([], []), new JsonResponse(['own' => true], 422));

        $this->assertNull(ApiExceptionRenderer::render($e, self::request()), 'the handler returns its response as it is');
    }

    /** @return array<string, array{0: AuthorizationException, 1: int, 2: string}> */
    public static function authorizationErrors(): array
    {
        return [
            'neither status nor message' => [new AuthorizationException(''), 403, 'Forbidden'],
            'a message' => [new AuthorizationException('Not your note'), 403, 'Not your note'],
            'a status of its own' => [(new AuthorizationException('Not your note'))->withStatus(404), 404, 'Not your note'],
        ];
    }

    /** The handler maps an AuthorizationException to an HTTP exception first; a direct call gets here. */
    #[Test]
    #[DataProvider('authorizationErrors')]
    public function test_an_authorization_error_says_its_status_or_403_and_its_message_or_the_status_text(AuthorizationException $e, int $status, string $result): void
    {
        $this->assertSame(
            ['value' => false, 'result' => $result, 'code' => $status, 'message' => $result],
            self::rendered($e),
        );
        $this->assertSame($status, ApiExceptionRenderer::render($e, self::request())?->getStatusCode());
    }

    #[Test]
    public function test_a_503_while_down_for_maintenance_carries_the_maintenance_flag(): void
    {
        $this->downForMaintenance(true);

        $this->assertSame(
            ['value' => false, 'result' => 'Back soon', 'code' => 503, 'message' => 'Back soon', 'maintenance' => true, 'retry_after' => 90],
            self::rendered(new HttpException(503, 'Back soon', null, ['Retry-After' => '90'])),
        );
        $this->assertSame(MaintenanceMode::DEFAULT_RETRY_AFTER, self::rendered(new HttpException(503, 'Back soon'))['retry_after']);
        $this->assertSame(MaintenanceMode::DEFAULT_RETRY_AFTER, self::rendered(new HttpException(503, 'Back soon', null, ['Retry-After' => 'soon']))['retry_after']);

        foreach ([404, 429, 500, 502, 504] as $status) {
            $this->assertArrayNotHasKey('maintenance', self::rendered(new HttpException($status, 'Other')), "a {$status} while down");
        }
    }

    #[Test]
    public function test_outside_maintenance_no_status_carries_the_flag(): void
    {
        $this->downForMaintenance(false);

        foreach ([404, 429, 500, 502, 503, 504] as $status) {
            $json = self::rendered(new HttpException($status, 'Other'));
            $this->assertArrayNotHasKey('maintenance', $json, "a {$status}");
            $this->assertArrayNotHasKey('retry_after', $json, "a {$status}");
        }
    }
}
