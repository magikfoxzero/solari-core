<?php

namespace NewSolari\Core\Security;

use Closure;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A JSON body holding a number that is not finite once PHP reads it is refused: 422, the number's
 * dotted path in `errors`, before routing, so no route's code runs and nothing is written.
 *
 * json_decode reads a JSON number past the float range (1e999, -1e999, a 400-digit integer) as INF
 * or -INF. Laravel's `numeric` rule takes it (is_numeric(INF) is true), and every size rule
 * (between, min, max, size, gt, gte, lt, lte, multiple_of) then hands "INF" to Brick's
 * BigNumber::of(), whose NumberFormatException the validator does not catch (its catch names
 * Illuminate's MathException): the request was a 500, in every app with such a rule (REVIEW-OQA
 * MEDIUM 1, 2026-12-22: 31 of the 37 bounded fields investigations was probed on). A field with no
 * bounded rule took the infinity as it was. No client means one: JSON has no infinity, and the
 * SPA's JSON.stringify() writes Infinity as null. The same number sent as text ("1e999") is a
 * string, left to the validator, whose bounded rules refuse it (422, as before).
 *
 * Only a JSON body is read (Request::isJson(): the body that input(), all() and validate() read
 * then). Form and multipart fields and query parameters are text, which no decoding made a float.
 * NAN never comes out of json_decode; it is refused the same way. The first non-finite number is
 * named (depth first, in body order), and by at most PATH_BYTES bytes of its path (named()): the
 * answer is built before the request is authenticated and holds the path four times, each byte of
 * it up to 6 bytes in JSON (a control character is \u0001; é is 6 for its 2), so a path named
 * in full let a long key make an answer many times its body (REVIEW-FINITE LOW 2, 2026-12-22:
 * a 2,000,011-byte body {"éé...": 1e999} answered 24,000,175 bytes); cut, every answer is
 * under 3 KB, whatever the body. The walk keeps only the keys down to where it is and builds
 * the path once, on a hit, so its cost follows the body's size whatever its depth and its keys'
 * length, without leaning on a size cap of another middleware.
 *
 * Every app runs it as the last of its global middleware (CoreServiceProvider::boot() has
 * appendTo() push it onto the HTTP kernel): after CORS, the security checks (IP lists, content type, size),
 * maintenance mode, the request id, the global rate limit (which counts the request) and the
 * security headers, so the 422 carries their headers; before routing, so before every route's own
 * middleware (authentication, throttle, permission, idempotency) and its controller. The 422 is
 * the platform's: a ValidationException, which Http\ApiExceptionRenderer renders as {value: false,
 * result, code: 422, message, errors}, like every other. Outside api/* to a client that does not
 * ask for JSON (Request::expectsJson() false: its first Accept type is not JSON, and it is not an
 * XMLHttpRequest that accepts any type) the renderer leaves it to the framework, whose answer is
 * its validation redirect back (302), as for every other validation failure there.
 */
final class RefuseNonFiniteNumbers
{
    /** The most bytes of its path the 422 names (named()). */
    private const PATH_BYTES = 100;

    /**
     * Push this middleware onto the end of an app's global middleware. Only the framework's HTTP
     * kernel keeps such a list (every app's: Application::configure() binds it); any other kernel
     * is refused, so no app runs without the guard unnoticed.
     */
    public static function appendTo(mixed $kernel): void
    {
        if (! $kernel instanceof Kernel) {
            throw new LogicException(self::class.' needs the framework\'s HTTP kernel, not '.get_debug_type($kernel));
        }
        $kernel->pushMiddleware(self::class);
    }

    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws ValidationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isJson()) {
            $path = self::firstNonFinitePath($request->json()->all());
            if ($path !== null) {
                $named = self::named($path);
                throw ValidationException::withMessages([$named => "The {$named} field must be a finite number."]);
            }
        }

        return $next($request);
    }

    /**
     * The dotted path of the first number in $data that is not finite (depth first, in order;
     * keys joined with '.' as the validator names them), or null when there is none.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function firstNonFinitePath(array $data): ?string
    {
        $keys = self::keysToFirstNonFinite($data);

        return $keys === null ? null : implode('.', $keys);
    }

    /**
     * The path as the 422 names it: as it is when it has at most PATH_BYTES bytes; else its first
     * PATH_BYTES bytes, less a character the cut would split (the answer stays valid UTF-8, so
     * valid JSON), followed by '...'.
     */
    public static function named(string $path): string
    {
        return strlen($path) <= self::PATH_BYTES ? $path : mb_strcut($path, 0, self::PATH_BYTES, 'UTF-8').'...';
    }

    /**
     * The keys from $data down to its first non-finite number, or null when there is none. Nothing
     * is built on the way down; on a hit, each level puts its key before the keys below it.
     *
     * @param  array<array-key, mixed>  $data
     * @return ?list<array-key>
     */
    private static function keysToFirstNonFinite(array $data): ?array
    {
        foreach ($data as $key => $value) {
            if (is_float($value) && ! is_finite($value)) {
                return [$key];
            }
            if (is_array($value)) {
                $below = self::keysToFirstNonFinite($value);
                if ($below !== null) {
                    return [$key, ...$below];
                }
            }
        }

        return null;
    }
}
