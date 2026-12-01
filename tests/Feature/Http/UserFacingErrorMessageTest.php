<?php

namespace NewSolari\Core\Tests\Feature\Http;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mockery;
use NewSolari\Core\Http\BaseController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The owner's rule (2026-12-01): a message our code writes is shown to the user as written, in
 * every mode; exception text never reaches a client in production, it is logged.
 *
 * Before: BaseController::errorResponse() ran every message through sanitizeErrorMessage(), which
 * with APP_DEBUG off replaced each one that did not start with one of 12 prefixes by a generic
 * text ("Admin access required" -> "Access denied", "Partition not found" -> "Resource not found")
 * while letting exception text behind an allowed prefix through ("Failed to test prompt: <what the
 * AI provider said>"). And the exception handler showed a ModelNotFoundException's text ("No query
 * results for model [NewSolari\Notes\Models\Note] n-1") as the 404's message.
 */
class UserFacingErrorMessageTest extends TestCase
{
    private const SECRET = 'SQLSTATE[HY000]: no such table: notes_private_x at /opt/app/vendor/x.php:12';

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('api')->prefix('api/test-errmsg')->group(function () {
            Route::get('/model-404', fn () => throw (new ModelNotFoundException)->setModel('NewSolari\Notes\Models\Note', ['n-1']));
            Route::get('/abort-404', fn () => abort(404, 'Partition not found'));
        });
    }

    private function controller(): object
    {
        return new class extends BaseController
        {
            /** @param array<string, mixed> $additional */
            public function error(string $message, int $code, array $additional = []): JsonResponse
            {
                return $this->errorResponse($message, $code, $additional);
            }

            /**
             * @param  array<string, mixed>  $context
             * @param  array<string, mixed>  $additional
             */
            public function failure(\Throwable $e, string $message, int $code, array $context = [], array $additional = []): JsonResponse
            {
                return $this->exceptionResponse($e, $message, $code, $context, $additional);
            }
        };
    }

    /** @return array<string, array{string, int}> */
    public static function ourMessages(): array
    {
        // literal messages the sanitizer hid in production (no "safe" prefix), one per status class
        return [
            'admin 403' => ['Admin access required', 403],
            'partition 404' => ['Partition not found', 404],
            'search 400' => ['Search term is required', 400],
            'upload 422' => ['This file is not a supported image or PDF.', 422],
            'rate 429' => ['Too many messages. Please slow down.', 429],
            'session 401' => ['Your session has ended. Please sign in again.', 401],
            'logout 503' => ['Failed to log out: the session could not be ended. Please try again.', 503],
            'conflict 409' => ['This receipt is already being processed.', 409],
        ];
    }

    #[Test]
    #[DataProvider('ourMessages')]
    public function test_our_message_is_shown_as_written_with_debug_off(string $message, int $code): void
    {
        config(['app.debug' => false]);

        $json = $this->controller()->error($message, $code)->getData(true);

        $this->assertSame($message, $json['result']);
        $this->assertSame($code, $json['code']);
        $this->assertFalse($json['value']);
    }

    #[Test]
    #[DataProvider('ourMessages')]
    public function test_our_message_is_shown_as_written_with_debug_on(string $message, int $code): void
    {
        config(['app.debug' => true]);

        $this->assertSame($message, $this->controller()->error($message, $code)->getData(true)['result']);
    }

    #[Test]
    public function test_additional_data_is_kept(): void
    {
        config(['app.debug' => false]);

        $json = $this->controller()->error('Password change required', 403, ['password_change_required' => true])->getData(true);

        $this->assertSame('Password change required', $json['result']);
        $this->assertTrue($json['password_change_required']);
    }

    #[Test]
    public function test_exception_text_is_logged_not_shown_with_debug_off(): void
    {
        config(['app.debug' => false]);
        Log::spy();

        $response = $this->controller()->failure(new \RuntimeException(self::SECRET), 'Failed to create item', 500, ['plugin' => 'notes']);
        $json = $response->getData(true);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Failed to create item', $json['result']);
        $this->assertSame(['value' => false, 'result' => 'Failed to create item', 'code' => 500], $json);
        $this->assertStringNotContainsString('SQLSTATE', (string) $response->getContent());
        Log::shouldHaveReceived('log')->once()->with('error', 'Failed to create item', Mockery::on(
            fn (array $context): bool => $context['error'] === self::SECRET
                && $context['exception'] === \RuntimeException::class
                && $context['plugin'] === 'notes'
                && str_contains($context['at'], 'UserFacingErrorMessageTest.php:')
        ));
    }

    #[Test]
    public function test_exception_text_is_appended_only_with_debug_on(): void
    {
        config(['app.debug' => true]);
        Log::spy();

        $json = $this->controller()->failure(new \RuntimeException('upstream said no'), 'Failed to test prompt', 500)->getData(true);

        $this->assertSame('Failed to test prompt: upstream said no', $json['result']);
    }

    #[Test]
    public function test_a_client_error_from_an_exception_logs_a_warning_and_keeps_additional_data(): void
    {
        config(['app.debug' => false]);
        Log::spy();

        $response = $this->controller()->failure(new \InvalidArgumentException(self::SECRET), 'Could not apply this change', 422, [], ['retryable' => false]);
        $json = $response->getData(true);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Could not apply this change', $json['result']);
        $this->assertFalse($json['retryable']);
        $this->assertStringNotContainsString('SQLSTATE', (string) $response->getContent());
        Log::shouldHaveReceived('log')->once()->with('warning', 'Could not apply this change', Mockery::type('array'));
    }

    #[Test]
    public function test_a_missing_model_404_does_not_name_the_model_class_or_the_id(): void
    {
        config(['app.debug' => false]);

        $response = $this->getJson('/api/test-errmsg/model-404')->assertStatus(404);

        $this->assertSame('Not Found', $response->json('result'));
        $this->assertStringNotContainsString('NewSolari', (string) $response->getContent());
        $this->assertStringNotContainsString('No query results', (string) $response->getContent());
    }

    #[Test]
    public function test_an_abort_message_is_shown_as_written(): void
    {
        config(['app.debug' => false]);

        $response = $this->getJson('/api/test-errmsg/abort-404')->assertStatus(404);

        $this->assertSame('Partition not found', $response->json('result'));
    }
}
