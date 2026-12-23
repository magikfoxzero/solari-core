<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use NewSolari\Core\Security\SecurityMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * SecurityMiddleware's request checks, in order: the IP lists (a refusal is a 403 in the API's
 * error shape, logged with the address, path and method); then, for POST, PUT and PATCH only, the
 * body's Content-Type (JSON, form, multipart, or a +json type, compared case-insensitively and
 * without parameters; anything else with a body is a 415), its declared size (over
 * security.max_request_size is a 413), and the sanitizing of the body and query (not on the raw
 * routes). A GET is never sanitized: its query is a search, not stored input.
 *
 * And the defaults the middleware falls back to when an app's config names none: a 2 GB size
 * limit, prompt_text and system_prompt as raw fields, api/ai/ as the raw route.
 */
class SecurityMiddlewareRequestChecksTest extends TestCase
{
    /** @param  array<string, string>  $server */
    private function send(string $method, string $uri, array $server = [], ?string $body = null, array $form = []): Response
    {
        $request = Request::create($uri, $method, $form, [], [], ['REMOTE_ADDR' => '127.0.0.1', ...$server], $body);

        return (new SecurityMiddleware)->handle($request, fn (Request $r) => response()->json([
            'query' => $r->query->all(),
            'request' => $r->isJson() ? $r->json()->all() : $r->request->all(),
        ]));
    }

    /** @return array<string, mixed> */
    private function decoded(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Remove keys from the security config, so the middleware's own defaults apply. */
    private function withoutConfig(string ...$keys): void
    {
        $security = config('security');
        foreach ($keys as $key) {
            unset($security[$key]);
        }
        config(['security' => $security]);
    }

    // ---- IP refusal ------------------------------------------------------------------------------

    public function test_a_refused_address_gets_the_error_shape_and_is_logged(): void
    {
        config(['security.ip_blacklist' => ['203.0.113.0/24'], 'security.ip_whitelist' => []]);
        Log::spy();

        $request = Request::create('/api/notes', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']);
        $response = (new SecurityMiddleware)->handle($request, fn () => response('passed'));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['value' => false, 'result' => 'Access denied', 'code' => 403], $this->decoded($response));
        Log::shouldHaveReceived('warning', ['IP access denied', ['ip' => '203.0.113.7', 'path' => 'api/notes', 'method' => 'GET']])->once();
    }

    // ---- which methods are checked and sanitized -------------------------------------------------

    public function test_a_get_is_neither_checked_for_a_content_type_nor_sanitized(): void
    {
        $response = $this->send('GET', '/api/notes?q=%3Cb%3Ex%3C%2Fb%3E', ['CONTENT_TYPE' => 'text/html'], 'a body');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['q' => '<b>x</b>'], $this->decoded($response)['query'], 'a search is kept as typed');
    }

    public function test_post_put_and_patch_bodies_and_queries_are_sanitized(): void
    {
        foreach (['POST', 'PUT', 'PATCH'] as $method) {
            $response = $this->send($method, '/api/notes?q=%3Cb%3Ex%3C%2Fb%3E', ['CONTENT_TYPE' => 'application/json'], '{"title":"<b>t</b>"}');

            $this->assertSame(200, $response->getStatusCode(), $method);
            $this->assertSame(['query' => ['q' => 'x'], 'request' => ['title' => 't']], $this->decoded($response), $method);
        }
    }

    public function test_a_form_body_is_sanitized_too(): void
    {
        $response = $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], null, ['title' => '<b>t</b>']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['title' => 't'], $this->decoded($response)['request']);
    }

    // ---- Content-Type ----------------------------------------------------------------------------

    public function test_a_post_without_a_body_is_not_checked_for_its_content_type(): void
    {
        $this->assertSame(200, $this->send('POST', '/api/notes/1/archive', ['CONTENT_TYPE' => 'text/html'])->getStatusCode());
    }

    public function test_a_body_of_another_content_type_is_refused(): void
    {
        $refused = [
            'text/html', 'text/plain; charset=utf-8', 'multipart/form-data garbage', 'application/xml',
            // a +json type is application/<subtype>+json, the whole type: Request::isJson(), which
            // finds '+json' or '/json' anywhere (a parameter too), decides nothing here
            'X-APPLICATION/VND+JSON', 'APPLICATION/VND+JSONX', 'x-application/vnd+json', 'text/plain; a=/json',
        ];
        foreach ($refused as $type) {
            $response = $this->send('POST', '/api/notes', ['CONTENT_TYPE' => $type], '<x/>');

            $this->assertSame(415, $response->getStatusCode(), "'{$type}'");
            $this->assertSame([
                'value' => false,
                'result' => 'Invalid Content-Type. Expected application/json, multipart/form-data, or application/x-www-form-urlencoded',
                'code' => 415,
            ], $this->decoded($response), "'{$type}'");
        }
    }

    public function test_the_accepted_content_types_in_any_case_and_with_parameters(): void
    {
        $accepted = [
            'application/json', 'APPLICATION/JSON', 'Application/Json; charset=utf-8',
            'text/json', 'TEXT/JSON', '  TEXT/JSON  ', 'TEXT/JSON; charset=utf-8', 'TEXT/JSON ; charset=utf-8',
            'application/vnd.api+json', 'application/merge-patch+json', 'APPLICATION/VND.API+JSON',
            'multipart/form-data; boundary=x1', 'Multipart/Form-Data; boundary=x1',
            'application/x-www-form-urlencoded', 'APPLICATION/X-WWW-FORM-URLENCODED; charset=utf-8',
        ];
        foreach ($accepted as $type) {
            $this->assertSame(200, $this->send('POST', '/api/notes', ['CONTENT_TYPE' => $type], '{}')->getStatusCode(), "'{$type}'");
        }
    }

    // ---- request size ----------------------------------------------------------------------------

    public function test_a_body_declared_larger_than_the_limit_is_refused(): void
    {
        config(['security.max_request_size' => 1000]);

        $this->assertSame(200, $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '1000'], '{}')->getStatusCode(), 'at the limit');
        $this->assertSame(200, $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/json'], '{}')->getStatusCode(), 'no length declared');
        $this->assertSame(200, $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => 'abc'], '{}')->getStatusCode(), 'a length that is no number is no size');

        $over = $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '1001'], '{}');
        $this->assertSame(413, $over->getStatusCode());
        $this->assertSame(['value' => false, 'result' => 'Request body too large. Maximum size is 0.00095367431640625 MB', 'code' => 413], $this->decoded($over));
    }

    public function test_the_size_limit_may_be_given_as_digits_and_defaults_to_two_gigabytes(): void
    {
        config(['security.max_request_size' => '1000']);
        $this->assertSame(413, $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '1001'], '{}')->getStatusCode(), 'digits as text');
        $this->assertSame(200, $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '1000'], '{}')->getStatusCode());

        $this->withoutConfig('max_request_size');
        $this->assertSame(200, $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '2147483648'], '{}')->getStatusCode());
        $over = $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '2147483649'], '{}');
        $this->assertSame(413, $over->getStatusCode());
        $this->assertSame('Request body too large. Maximum size is 2 GB', $this->decoded($over)['result']);
    }

    /** @return array<string, array{int, string}> limit in bytes, the size the 413 names */
    public static function limits(): array
    {
        return [
            'just under 1024 MB' => [1073217536, '1023.5 MB'],
            '1024 MB is 1 GB' => [1073741824, '1 GB'],
            '1075 MB, rounded down to a tenth' => [1127219200, '1 GB'],
            '1076 MB, rounded up to a tenth' => [1128267776, '1.1 GB'],
        ];
    }

    #[DataProvider('limits')]
    public function test_the_refusal_names_the_limit_in_megabytes_or_gigabytes(int $limit, string $shown): void
    {
        config(['security.max_request_size' => $limit]);

        $over = $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => (string) ($limit + 1)], '{}');

        $this->assertSame(413, $over->getStatusCode());
        $this->assertSame("Request body too large. Maximum size is {$shown}", $this->decoded($over)['result']);
    }

    public function test_a_limit_of_more_digits_than_an_int_holds_is_the_largest_limit(): void
    {
        config(['security.max_request_size' => '99999999999999999999']);

        $this->assertSame(200, $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '2147483649'], '{}')->getStatusCode());
    }

    public function test_refused_content_types_and_sizes_are_logged(): void
    {
        config(['security.max_request_size' => 1000]);
        Log::spy();

        $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'Text/HTML; charset=x'], '<x/>');
        $this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '1001'], '{}');

        Log::shouldHaveReceived('warning', ['Invalid Content-Type header', [
            'content_type' => 'Text/HTML; charset=x', 'normalized' => 'text/html', 'path' => 'api/notes', 'method' => 'POST', 'ip' => '127.0.0.1',
        ]])->once();
        Log::shouldHaveReceived('warning', ['Request size exceeded', [
            'content_length' => '1001', 'max_size' => 1000, 'path' => 'api/notes', 'method' => 'POST', 'ip' => '127.0.0.1',
        ]])->once();
    }

    public function test_a_size_limit_that_is_no_whole_number_is_refused_loudly(): void
    {
        foreach (['abc', '10.5', false, 1.5] as $value) {
            config(['security.max_request_size' => $value]);
            try {
                new SecurityMiddleware;
                $this->fail('no exception for '.var_export($value, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Configuration value for key [security.max_request_size] must be a whole number of bytes.', $e->getMessage());
            }
        }
    }

    // ---- defaults for an app whose config names no raw fields or routes ---------------------------

    public function test_the_default_raw_fields_are_prompt_text_and_system_prompt(): void
    {
        $this->withoutConfig('raw_fields');

        $response = $this->send('POST', '/api/prompts', ['CONTENT_TYPE' => 'application/json'], json_encode([
            'prompt_text' => 'Answer in <answer>tags</answer>', 'system_prompt' => 'Use <b>', 'title' => '<b>t</b>',
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(['prompt_text' => 'Answer in <answer>tags</answer>', 'system_prompt' => 'Use <b>', 'title' => 't'], $this->decoded($response)['request']);
    }

    public function test_the_default_raw_route_is_the_ai_service(): void
    {
        $this->withoutConfig('raw_routes');
        $body = json_encode(['title' => '<b>t</b>'], JSON_THROW_ON_ERROR);

        $this->assertSame(['title' => '<b>t</b>'], $this->decoded($this->send('POST', '/api/ai/complete', ['CONTENT_TYPE' => 'application/json'], $body))['request']);
        $this->assertSame(['title' => 't'], $this->decoded($this->send('POST', '/api/notes', ['CONTENT_TYPE' => 'application/json'], $body))['request']);
    }
}
