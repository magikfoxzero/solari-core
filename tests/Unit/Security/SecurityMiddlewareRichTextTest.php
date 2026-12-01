<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use NewSolari\Core\Security\SecurityMiddleware;
use Tests\TestCase;

/**
 * What a rich-text field (security.rich_text_fields) keeps after SecurityMiddleware: the allowed
 * tags (security.allowed_tags) with the one reviewed set of attributes, links only to http, https
 * and mailto, rel="nofollow" on external links, a target only of _blank; every other tag is
 * dropped and its text kept. On an enhanced route (security.enhanced_rich_text_routes: the news
 * app) the enhanced tag set applies and an image may be a data: URI - one that declares an image
 * type; data:text/html is the cross-site scripting this route must never let through. A field
 * that is not rich text loses every tag.
 *
 * The purifier's definitions are cached under storage/framework/cache/htmlpurifier, which the
 * middleware creates (group-writable, under the umask): HTMLPurifier's default cache directory is
 * inside vendor/, which the web worker cannot be relied on to write.
 */
class SecurityMiddlewareRichTextTest extends TestCase
{
    /** A 1x1 PNG: HTMLPurifier accepts a data: image only when its bytes are one. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    /**
     * The JSON body the next handler sees after the middleware handled $body POSTed to $path.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function through(array $body, string $path = '/api/notes', ?SecurityMiddleware $middleware = null): array
    {
        $request = Request::create($path, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'], json_encode($body, JSON_THROW_ON_ERROR));
        $response = ($middleware ?? new SecurityMiddleware)->handle($request, fn (Request $r) => response()->json($r->json()->all()));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The description field (rich text) after the middleware, sent to $path. */
    private function description(string $html, string $path = '/api/notes'): string
    {
        return $this->through(['description' => $html], $path)['description'];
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

    public function test_a_rich_text_field_keeps_the_allowed_tags_and_drops_every_other(): void
    {
        $out = $this->description('<p>One <strong>two</strong> <em>three</em></p><h1>Head</h1><div>block</div><script>alert(1)</script><img src="https://example.test/i.png" alt="i">');

        $this->assertStringContainsString('<p>One <strong>two</strong> <em>three</em></p>', $out);
        $this->assertStringContainsString('Head', $out);
        $this->assertStringContainsString('block', $out);
        foreach (['<h1', '<div', '<script', 'alert(1)', '<img'] as $dropped) {
            $this->assertStringNotContainsString($dropped, $out);
        }
    }

    public function test_a_plain_text_field_beside_it_loses_every_tag(): void
    {
        $out = $this->through(['title' => '<p>One <strong>two</strong></p>', 'description' => '<p>kept</p>']);

        $this->assertSame('One two', $out['title']);
        $this->assertSame('<p>kept</p>', $out['description']);
    }

    public function test_a_link_keeps_only_http_https_and_mailto(): void
    {
        $out = $this->description(
            '<a href="https://example.test/s">s</a> <a href="http://example.test/h">h</a> <a href="mailto:x@example.test">m</a> '
            .'<a href="ftp://example.test/f">f</a> <a href="javascript:alert(1)">j</a> <a href="data:image/png;base64,'.self::PNG.'">d</a>'
        );

        $this->assertStringContainsString('href="https://example.test/s"', $out);
        $this->assertStringContainsString('href="http://example.test/h"', $out);
        $this->assertStringContainsString('href="mailto:x@example.test"', $out);
        foreach (['ftp:', 'javascript:', 'data:'] as $scheme) {
            $this->assertStringNotContainsString($scheme, $out, "{$scheme} is no allowed link scheme");
        }
    }

    public function test_an_external_link_gets_nofollow_and_may_open_only_in_a_new_tab(): void
    {
        $blank = $this->description('<a href="https://example.test/" target="_blank">x</a>');
        $this->assertMatchesRegularExpression('/<a [^>]*rel="[^"]*\bnofollow\b[^"]*"/', $blank);
        $this->assertStringContainsString('target="_blank"', $blank);

        $top = $this->description('<a href="https://example.test/" target="_top">y</a>');
        $this->assertStringNotContainsString('target=', $top);
        $this->assertStringContainsString('href="https://example.test/"', $top);
    }

    public function test_the_default_rich_text_fields_and_tags_when_the_config_names_none(): void
    {
        $this->withoutConfig('rich_text_fields', 'allowed_tags');

        $out = $this->through(['notes' => '<p>n</p><h1>h</h1>', 'title' => '<p>t</p>']);

        $this->assertSame('<p>n</p>h', $out['notes'], 'notes is rich text by default, and p an allowed tag');
        $this->assertSame('t', $out['title']);
    }

    public function test_an_enhanced_route_allows_its_tags_and_declared_image_data_only(): void
    {
        config(['security.enhanced_rich_text_routes' => ['api/news'], 'security.enhanced_allowed_tags' => ['p', 'a', 'h1', 'img']]);

        $out = $this->description(
            '<h1>T</h1><img src="data:image/png;base64,'.self::PNG.'" alt="png">'
            .'<img src="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==" alt="html">'
            .'<img src="data:;base64,'.self::PNG.'" alt="untyped">'
            // no media type at all: HTMLPurifier's own data: scheme would take these PNG bytes and
            // write the type in; the route's filter refuses a data: URI that does not declare image/*
            .'<img src="data:base64,'.self::PNG.'" alt="undeclared">'
            .'<a href="data:text/html,%3Cscript%3Ealert(1)%3C/script%3E">d</a><a href="http://example.test/n">n</a>',
            '/api/news/7'
        );

        $this->assertStringContainsString('<h1>T</h1>', $out);
        $this->assertStringContainsString('src="data:image/png;base64,'.self::PNG.'"', $out);
        $this->assertStringContainsString('alt="png"', $out);
        $this->assertStringNotContainsString('alt="html"', $out, 'an HTML document is no image');
        $this->assertStringNotContainsString('alt="untyped"', $out, 'a data: image must declare an image type');
        $this->assertStringNotContainsString('alt="undeclared"', $out, 'a data: image must declare an image type');
        $this->assertStringNotContainsString('text/html', $out);
        $this->assertStringContainsString('href="http://example.test/n"', $out);
    }

    public function test_a_data_uri_allowed_on_an_enhanced_route_stays_refused_on_the_others(): void
    {
        // HTMLPurifier keeps its URI schemes in one registry per process, and by default
        // (URI.OverrideAllowedSchemes) a scheme any purifier has loaded is allowed in all of them:
        // after one enhanced (news) field, every rich-text field of the process took data: links
        config(['security.enhanced_rich_text_routes' => ['api/news'], 'security.enhanced_allowed_tags' => ['p', 'a', 'img']]);
        $link = '<a href="data:image/png;base64,'.self::PNG.'">d</a>';

        $this->assertStringContainsString('href="data:image/png;base64,', $this->description($link, '/api/news/1'));

        $this->assertStringNotContainsString('data:', $this->description($link, '/api/notes'));
        $this->assertStringNotContainsString('data:', $this->through(['description' => $link], '/api/notes', new SecurityMiddleware)['description']);
    }

    public function test_only_the_listed_routes_are_enhanced(): void
    {
        config(['security.enhanced_rich_text_routes' => ['api/news'], 'security.enhanced_allowed_tags' => ['p', 'h1', 'img']]);
        $middleware = new SecurityMiddleware;

        $html = '<h1>T</h1><img src="data:image/png;base64,'.self::PNG.'" alt="png">';
        $this->assertStringContainsString('<h1>T</h1>', $this->through(['description' => $html], '/api/news', $middleware)['description']);

        // the same instance, then a route that is not listed: the standard tags and no data:
        $plain = $this->through(['description' => $html], '/api/notes', $middleware)['description'];
        $this->assertSame('T', $plain);

        // and back: the enhanced purifier again
        $this->assertStringContainsString('alt="png"', $this->through(['description' => $html], '/api/news/1', $middleware)['description']);

        config(['security.enhanced_rich_text_routes' => []]);
        $this->assertSame('T', $this->description($html, '/api/news'), 'no route is enhanced when none is listed');
    }

    public function test_the_purifier_cache_lives_in_storage_and_its_directory_is_created_group_writable(): void
    {
        $saved = $this->app->storagePath();
        $root = sys_get_temp_dir().'/sec-mw-purifier-'.bin2hex(random_bytes(6));
        $this->app->useStoragePath($root);
        try {
            $cache = $root.'/framework/cache/htmlpurifier';
            $this->assertDirectoryDoesNotExist($cache);

            $middleware = new SecurityMiddleware;
            $this->assertDirectoryExists($cache);
            $this->assertSame(0775 & ~umask(), fileperms($cache) & 0777);

            $this->assertSame('<p>x</p>', $this->through(['description' => '<p>x</p>'], '/api/notes', $middleware)['description']);
            $this->assertNotSame([], glob($cache.'/*/*.ser') ?: [], 'the definitions are serialized under storage');
        } finally {
            $this->app->useStoragePath($saved);
            File::deleteDirectory($root);
        }
    }
}
