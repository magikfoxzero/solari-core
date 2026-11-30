<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Eris\Generator;
use Eris\Generators;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use NewSolari\Core\Security\PlainTextSanitizer;
use NewSolari\Core\Security\SecurityMiddleware;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * SecurityMiddleware's input sanitizing over generated nested JSON bodies (keys include "0",
 * "", unicode, '*', secret- and raw-looking names; leaves are markup strings, numbers, bools,
 * null), run through handle() exactly as a POST request is.
 *
 * Each string leaf is judged by its TRUE key path (the list of keys from the body's root):
 *  - left exactly as sent only when the path is one key long and that key is a secret name
 *    (/(^|_)(password|passphrase|secret)(_confirmation)?$/i) or a plain raw field, or the path
 *    matches a dotted security.raw_fields entry segment by segment ('*' = any one key);
 *  - otherwise rich-text sanitized when its last key is a rich-text field, else plain-text.
 */
class SecurityMiddlewareSanitizePropertyTest extends PropertyTestCase
{
    private const SECRET = '/(^|_)(password|passphrase|secret)(_confirmation)?$/i';

    /** Raw fields for these tests: the shipped ones plus '*' in other positions. */
    private const RAW_FIELDS = ['csv_data', 'prompt_text', 'system_prompt', 'prompts.*.prompt_text',
        'settings.*', '*.meta.raw', 'a.0.b'];

    private const RICH = ['notes', 'description', 'content', 'body'];

    /** Keys whose names no dotted path can be confused with: no '.' and not ''. */
    private const PLAIN_KEYS = ['0', '1', '2', 'a', 'b', 'meta', 'raw', 'settings', 'prompts', 'tags',
        'password', 'x_password', 'Password', 'user_PASSWORD', 'password_confirmation', 'secret',
        'api_secret', 'passphrase', 'mypassword', 'password_x', 'prompt_text', 'system_prompt',
        'csv_data', 'notes', 'description', 'content', 'body', 'title', '*', 'é', '日本', ' ', 'naïve'];

    /** Keys a dotted path string can be confused with (below the top level: see the known deviations). */
    private const AMBIGUOUS_KEYS = ['', '.', 'a.b', 'prompts.0', '0.prompt_text', 'x.password',
        'title.notes', 'meta.raw', 'settings.x', '..'];

    private SecurityMiddleware $middleware;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'security.raw_fields' => self::RAW_FIELDS,
            'security.rich_text_fields' => self::RICH,
            'security.raw_routes' => ['api/ai/'],
        ]);
        $this->middleware = new SecurityMiddleware;
    }

    /**
     * Below the top level every key is allowed, the ambiguous ones included: the body keeps its
     * keys, order and nesting, every non-string leaf is untouched, and every string leaf is
     * either as sent or sanitized (plain or rich) — never anything else. Top-level keys contain
     * no '.' or '*' here: Request::merge() writes them with data_set(), see the known deviation.
     */
    #[Test]
    public function structure_and_non_string_leaves_are_preserved(): void
    {
        $top = array_values(array_diff(self::PLAIN_KEYS, ['*']));
        $this->property(150)
            ->forAll(self::body($top, array_merge(self::PLAIN_KEYS, self::AMBIGUOUS_KEYS)))
            ->withMaxSize(6)
            ->then(function (array $body): void {
                [$sent, $out] = $this->send($body);
                $this->assertSame(self::shape($sent), self::shape($out), 'structure changed for '.self::show($sent));
                foreach (self::leaves($sent) as [$path, $value]) {
                    $got = self::at($out, $path);
                    if (! is_string($value)) {
                        $this->assertSame($value, $got, 'non-string leaf changed at '.self::show($path));

                        continue;
                    }
                    $this->assertContains($got, [$value, PlainTextSanitizer::clean($value), $this->rich($value)], 'leaf at '.self::show($path));
                }
            });
    }

    /**
     * Over keys without '.' and other than '': exemptions apply exactly to top-level secret/raw
     * keys and listed paths, and everything else gets the sanitizer its last key calls for.
     */
    #[Test]
    public function exemptions_apply_only_to_top_level_names_and_listed_paths(): void
    {
        $this->property(200)
            ->forAll(self::body(array_values(array_diff(self::PLAIN_KEYS, ['*'])), self::PLAIN_KEYS))
            ->withMaxSize(6)
            ->then(function (array $body): void {
                [$sent, $out] = $this->send($body);
                foreach (self::leaves($sent) as [$path, $value]) {
                    if (! is_string($value)) {
                        continue;
                    }
                    $this->assertSame(self::expected($path, $value, fn (string $v) => $this->rich($v)), self::at($out, $path),
                        'leaf at '.self::show($path).' of '.self::show($sent));
                }
            });
    }

    /**
     * Known deviation, reported (Security/** belongs to the session-hardening work): the
     * middleware judges a leaf by its keys joined with '.', so a key that contains '.' (or a
     * top-level '' key, whose children then look top-level) makes one path look like another:
     * each body below keeps its markup unsanitized although no exemption names its path.
     * Passing the key list down instead of a joined string fixes all four.
     */
    #[Test]
    public function dotted_and_empty_keys_impersonate_exempt_paths_known_deviation(): void
    {
        $markup = '<img src=x onerror=alert(1)>';
        $cases = [
            'empty top-level key: child looks top-level' => [['' => ['x_password' => $markup]], ['', 'x_password']],
            'dotted child key matches prompts.*.prompt_text' => [['prompts' => ['0.prompt_text' => $markup]], ['prompts', '0.prompt_text']],
            'dotted parent key matches prompts.*.prompt_text' => [['prompts.0' => ['prompt_text' => $markup]], ['prompts.0', 'prompt_text']],
            'dotted top-level key matches prompts.*.prompt_text' => [['prompts.0.prompt_text' => $markup], ['prompts.0.prompt_text']],
        ];
        $kept = [];
        foreach ($cases as $label => [$body, $path]) {
            [, $out] = $this->send($body);
            if (self::at($out, $path) === $markup) {
                $kept[] = $label.': '.self::show($body);
            }
        }
        $this->assertSame([], $kept);
    }

    /**
     * Known deviation, reported (session-hardening): sanitizeInput() writes the result back with
     * $request->merge(), which since Laravel 11 stores each top-level key with data_set(). A
     * top-level key containing '.' is therefore written to a nested path while the literal key
     * keeps the value exactly as sent (visible in all(), collect(), keys()); a top-level '*'
     * overwrites every other top-level field. Replacing the bags (getInputSource()->replace(),
     * query->replace(), each with its own sanitized array) instead of merge() fixes both.
     */
    #[Test]
    public function top_level_dotted_and_star_keys_reshape_the_body_known_deviation(): void
    {
        $problems = [];
        [, $out] = $this->send(['a.b' => '<img src=x onerror=alert(1)>']);
        if ($out !== ['a.b' => '']) {
            $problems[] = '{"a.b": "<img src=x onerror=alert(1)>"} became '.self::show($out);
        }
        [, $out] = $this->send(['title' => 'Hello', '*' => 'x']);
        if ($out !== ['title' => 'Hello', '*' => 'x']) {
            $problems[] = '{"title": "Hello", "*": "x"} became '.self::show($out);
        }
        $this->assertSame([], $problems);
    }

    /** @return array{0: array, 1: array} the body as the middleware received it, and after */
    private function send(array $body): array
    {
        $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $request = Request::create('/api/property-probe', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $json);
        $sent = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $response = $this->middleware->handle($request, fn () => new Response('ok'));
        $this->assertSame(200, $response->getStatusCode(), 'refused: '.$response->getContent());

        return [$sent, $request->json()->all()];
    }

    private array $richCache = [];

    /** What the rich-text sanitizer makes of $value (as a top-level 'notes' field). */
    private function rich(string $value): string
    {
        if (! array_key_exists($value, $this->richCache)) {
            [, $out] = $this->send(['notes' => $value]);
            $this->richCache[$value] = $out['notes'];
        }

        return $this->richCache[$value];
    }

    /** The model: what a string leaf at $path must become. */
    private static function expected(array $path, string $value, callable $rich): string
    {
        $keys = array_map('strval', $path);
        $exempt = count($keys) === 1
            && (preg_match(self::SECRET, $keys[0]) === 1 || in_array($keys[0], self::RAW_FIELDS, true));
        foreach (self::RAW_FIELDS as $pattern) {
            $segments = explode('.', $pattern);
            if (count($segments) < 2 || count($segments) !== count($keys)) {
                continue;
            }
            $matches = true;
            foreach ($segments as $i => $segment) {
                $matches = $matches && ($segment === '*' || $segment === $keys[$i]);
            }
            $exempt = $exempt || $matches;
        }
        if ($exempt) {
            return $value;
        }

        return in_array(end($keys), self::RICH, true) ? $rich($value) : PlainTextSanitizer::clean($value);
    }

    private static function body(array $topKeys, array $nestedKeys): Generator
    {
        return Generators::map(static fn (array $pairs): array => self::assoc($pairs), Generators::seq(
            Generators::tuple(Generators::elements($topKeys), self::node($nestedKeys, 3)),
        ));
    }

    private static function node(array $keys, int $depth): Generator
    {
        if ($depth === 0) {
            return self::leaf();
        }

        return Generators::frequency(
            [3, self::leaf()],
            [2, Generators::map(static fn (array $pairs): array => self::assoc($pairs), Generators::seq(
                Generators::tuple(Generators::elements($keys), self::node($keys, $depth - 1)),
            ))],
        );
    }

    private static function leaf(): Generator
    {
        return Generators::frequency(
            [6, Generators::map(
                static fn (array $t): string => $t[0].$t[1],
                Generators::tuple(
                    Generators::elements(['<script>alert(1)</script>', '<img src=x onerror=alert(1)>',
                        '<b>bold</b> ', 'a<b>c&d', '<a href="javascript:alert(1)">x</a>', '<p>p</p>',
                        '<!-- c --><i>i</i>']),
                    Generators::elements(['', 'text', ' R&D ', 'é', ' <', '3 < 5', '>', "\t", '&amp;']),
                ),
            )],
            [1, Generators::elements([0, 1, -7, PHP_INT_MAX])],
            [1, Generators::elements([0.5, -1.25, 1.0e300, 3.0])],
            [1, Generators::elements([true, false, null])],
            [1, Generators::elements(['', '12', 'plain'])],
        );
    }

    private static function assoc(array $pairs): array
    {
        $array = [];
        foreach ($pairs as [$key, $value]) {
            $array[$key] = $value;
        }

        return $array;
    }

    /** @return list<array{0: list<int|string>, 1: mixed}> every leaf with its true key path */
    private static function leaves(array $data, array $path = []): array
    {
        $leaves = [];
        foreach ($data as $key => $value) {
            if (is_array($value) && $value !== []) {
                array_push($leaves, ...self::leaves($value, [...$path, $key]));
            } elseif (! is_array($value)) {
                $leaves[] = [[...$path, $key], $value];
            }
        }

        return $leaves;
    }

    private static function at(array $data, array $path): mixed
    {
        foreach ($path as $key) {
            if (! is_array($data) || ! array_key_exists($key, $data)) {
                return '(missing)';
            }
            $data = $data[$key];
        }

        return $data;
    }

    /** Keys, order and nesting, with string leaves replaced by a placeholder. */
    private static function shape(array $data): array
    {
        $shape = [];
        foreach ($data as $key => $value) {
            $shape[] = [$key, is_array($value) ? self::shape($value) : (is_string($value) ? '(string)' : $value)];
        }

        return $shape;
    }
}
