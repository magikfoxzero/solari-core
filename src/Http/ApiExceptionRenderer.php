<?php

namespace NewSolari\Core\Http;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Routing\Exceptions\BackedEnumCaseNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Security\MaintenanceMode;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * HTTP exceptions of API requests, in the app's response shape.
 *
 * Controllers rethrow HTTP exceptions instead of turning them into 500s, so they reach the
 * exception handler, whose default JSON is the framework's {message} (validation: {message,
 * errors}). Every endpoint answers {value: false, result: <message>, code: <status>}
 * (BaseController::errorResponse); this renders the exceptions the same way, registered in every
 * app by CoreServiceProvider (no app's bootstrap/app.php registers a renderer of its own):
 *
 *  - HttpExceptionInterface (abort(), AccessDenied/NotFound/TooManyRequests..., and what the
 *    handler maps to them: AuthorizationException, ModelNotFoundException) keeps its status and
 *    headers (Retry-After on 429 / 503);
 *  - AuthenticationException: 401; AuthorizationException (if it reaches here unmapped): its
 *    status or 403;
 *  - ValidationException: its status (422) with `errors`; `result` is the first error, as
 *    BaseController::handleValidationException() answers.
 *
 * `message` is kept beside `result` (the same text): the framework's key, which clients and
 * tests that read Laravel's shape (and the SPA's getErrorMessage(), after `result`) still use.
 * A 503 while the app is down for maintenance carries MaintenanceMode's `maintenance: true` and
 * `retry_after`, which the SPA relies on. Requests outside the API (not api/*, not expecting
 * JSON) and HttpResponseException (it carries its own response) keep the framework's rendering.
 */
final class ApiExceptionRenderer
{
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*') && ! $request->expectsJson()) {
            return null;
        }

        if ($e instanceof HttpResponseException) {
            return null;
        }

        if ($e instanceof ValidationException) {
            if ($e->response !== null) {
                return null; // a response of its own, which the handler returns as it is
            }
            $errors = $e->errors();
            $first = $e->getMessage();
            foreach ($errors as $messages) {
                if (is_array($messages) && isset($messages[0]) && is_string($messages[0]) && $messages[0] !== '') {
                    $first = $messages[0];
                    break;
                }
            }

            return self::body($e->status, $first, ['message' => $e->getMessage(), 'errors' => $errors]);
        }

        if ($e instanceof AuthenticationException) {
            return self::body(401, $e->getMessage() !== '' ? $e->getMessage() : 'Unauthenticated.');
        }

        if ($e instanceof AuthorizationException) {
            $status = $e->status() ?? 403;

            return self::body($status, $e->getMessage() !== '' ? $e->getMessage() : self::statusText($status));
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            // header name => value(s), as the exception was given them (getHeaders() is untyped)
            $headers = [];
            foreach ($e->getHeaders() as $name => $value) {
                if (is_string($name)) {
                    $headers[$name] = $value;
                }
            }
            $extra = [];
            if ($status === 503 && app()->isDownForMaintenance()) {
                $retryAfter = $headers['Retry-After'] ?? null;
                $extra = [
                    'maintenance' => true,
                    'retry_after' => is_numeric($retryAfter) ? (int) $retryAfter : MaintenanceMode::DEFAULT_RETRY_AFTER,
                ];
            }

            return self::body($status, self::httpMessage($e, $status), $extra, $headers);
        }

        return null;
    }

    /**
     * An HTTP exception's message is shown in every mode: it is the text an abort() or a refusal
     * was given, a message our code wrote. Not when the handler made the HTTP exception out of
     * another one and kept that one's text (Handler::prepareException()): a ModelNotFoundException
     * says "No query results for model [NewSolari\Notes\Models\Note] <id>" and a
     * BackedEnumCaseNotFoundException names the enum class - exception text, which answers with
     * the status text instead.
     */
    private static function httpMessage(HttpExceptionInterface $e, int $status): string
    {
        $previous = $e->getPrevious();
        if ($previous instanceof ModelNotFoundException || $previous instanceof BackedEnumCaseNotFoundException) {
            return self::statusText($status);
        }

        return $e->getMessage() !== '' ? $e->getMessage() : self::statusText($status);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, mixed>  $headers
     */
    private static function body(int $status, string $message, array $extra = [], array $headers = []): JsonResponse
    {
        // $extra wins: a 422 keeps the framework's summary as its `message`
        return new JsonResponse(
            array_replace(['value' => false, 'result' => $message, 'code' => $status, 'message' => $message], $extra),
            $status,
            $headers
        );
    }

    private static function statusText(int $status): string
    {
        return Response::$statusTexts[$status] ?? 'Error';
    }
}
