<?php

namespace NewSolari\Core\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use UnexpectedValueException;

/**
 * A value did not have the shape the code needs (Json, ArrayShape): a domain error that answers
 * with the status its origin calls for, instead of the TypeError or "Undefined array key" an
 * unchecked read would end in (a 500 whatever the cause).
 *
 *  - Input (422): the response names the offending path, like a validation error, and the
 *    exception is not logged (the client's mistake, not ours);
 *  - Upstream (502): a generic message (the upstream's data is not echoed to our client) and the
 *    details are logged;
 *  - Internal (500): logged; the usual server-error response (in debug, the handler's details).
 *
 * The JSON body has the platform's response shape (BaseController::apiResponse): value, result,
 * code, plus `errors` for input.
 *
 * An HTTP exception (HttpExceptionInterface, getStatusCode() the origin's status): a controller's
 * standard rethrow clause (`catch (HttpExceptionInterface|HttpResponseException|... $e) { throw
 * $e; }`, see BaseController) passes it to the handler before its broad catch (\Exception), which
 * turned it into its own 500 — every app had to list it there by hand. It is not a Symfony
 * HttpException, so the handler still reports it (report() decides). Code that catches
 * HttpExceptionInterface to answer it itself (MiniAppControllerTrait) rethrows this first, so the
 * 502/500 cases stay logged.
 */
final class MalformedDataException extends UnexpectedValueException implements HttpExceptionInterface
{
    /**
     * @param  string  $path  where in the data, as dot notation (`items.0.id`); '' for the whole value
     * @param  string  $expected  what was needed, as a phrase (`a string`, `a JSON object`)
     */
    public function __construct(
        public readonly DataOrigin $origin,
        public readonly string $path,
        public readonly string $expected,
        string $actual,
        ?Throwable $previous = null,
    ) {
        parent::__construct(sprintf('%s must be %s, %s given.', $path === '' ? 'The value' : $path, $expected, $actual), 0, $previous);
    }

    public function status(): int
    {
        return $this->origin->status();
    }

    public function getStatusCode(): int
    {
        return $this->origin->status();
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return [];
    }

    /** Laravel's exception handler: true = handled (not logged), false = report as usual. */
    public function report(): bool
    {
        return $this->origin === DataOrigin::Input;
    }

    /** Laravel's exception handler: a response, or null to leave the exception to the handler. */
    public function render(Request $request): ?JsonResponse
    {
        return match ($this->origin) {
            DataOrigin::Input => new JsonResponse([
                'value' => false,
                'result' => 'The given data was invalid.',
                'code' => 422,
                'errors' => [$this->path === '' ? 'data' : $this->path => [$this->getMessage()]],
            ], 422),
            DataOrigin::Upstream => new JsonResponse([
                'value' => false,
                'result' => 'An upstream service returned an unexpected response.',
                'code' => 502,
            ], 502),
            // as an HTTP exception the handler (and ApiExceptionRenderer) would echo the message,
            // which names our own data's paths: a generic 500 unless debugging
            DataOrigin::Internal => config('app.debug') === true ? null : new JsonResponse([
                'value' => false,
                'result' => 'An internal error occurred',
                'code' => 500,
            ], 500),
        };
    }
}
