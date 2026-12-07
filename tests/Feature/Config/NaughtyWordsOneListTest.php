<?php

namespace NewSolari\Core\Tests\Feature\Config;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use NewSolari\Core\CoreServiceProvider;
use NewSolari\Core\Rules\ValidUsername;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * One naughty-words list (A-12; CORE-6, coverage/core.md CORE-60). Every app reads core's
 * security.naughty_words_list: CoreServiceProvider merges core's config/security.php under the
 * app's own (mergeConfigFrom: array_merge(core's, the app's), so a key in the app's file WINS).
 * 23 module services carried their own copy of the key in service/config/security.php, which
 * overrode core's; the copies are gone, and so is bottles' unread bottles.naughty_words_list.
 *
 * Generic: it runs in core's suite (webos) and, unchanged, in any module service - give the file
 * to that service's PHPUnit (`solari test-backend <svc> <this file>`; CORE-6 ran it in all 23).
 * In the app it runs in:
 *  - the app's own config/security.php has no naughty_words_list key;
 *  - the app's security config, built as at boot (its own file, then core's merged under it by
 *    the provider's own mergeConfigFrom), gives the list NAUGHTY_WORDS_LIST names - core's - and
 *    an app file with its own key would override it (the reason the copies had to go);
 *  - a request to one of the app's own module routes with a word of the list is refused
 *    (NaughtyWordsFilter, 400) and the same request without it is not; a username with it is
 *    refused (ValidUsername).
 */
class NaughtyWordsOneListTest extends TestCase
{
    private const LIST = 'zorkquux,blorpfizz';

    /** @var array{string|false, mixed, mixed} getenv(), $_ENV, $_SERVER before the test */
    private array $saved = [false, null, null];

    protected function setUp(): void
    {
        parent::setUp();
        $this->saved = [getenv('NAUGHTY_WORDS_LIST'), $_ENV['NAUGHTY_WORDS_LIST'] ?? null, $_SERVER['NAUGHTY_WORDS_LIST'] ?? null];
        putenv('NAUGHTY_WORDS_LIST='.self::LIST);
        $_ENV['NAUGHTY_WORDS_LIST'] = self::LIST;
        $_SERVER['NAUGHTY_WORDS_LIST'] = self::LIST;
    }

    protected function tearDown(): void
    {
        [$env, $envConst, $server] = $this->saved;
        putenv($env === false ? 'NAUGHTY_WORDS_LIST' : "NAUGHTY_WORDS_LIST={$env}");
        if ($envConst === null) {
            unset($_ENV['NAUGHTY_WORDS_LIST']);
        } else {
            $_ENV['NAUGHTY_WORDS_LIST'] = $envConst;
        }
        if ($server === null) {
            unset($_SERVER['NAUGHTY_WORDS_LIST']);
        } else {
            $_SERVER['NAUGHTY_WORDS_LIST'] = $server;
        }
        parent::tearDown();
    }

    private static function coreConfigFile(): string
    {
        $file = dirname((string) (new \ReflectionClass(CoreServiceProvider::class))->getFileName()).'/../config/security.php';
        self::assertFileExists($file);

        return $file;
    }

    /** @return array<string, mixed> the app's own config/security.php ([] when it has none) */
    private function ownSecurityConfig(): array
    {
        $file = $this->app->configPath('security.php');
        if (! is_file($file)) {
            return [];
        }
        $own = require $file;
        $this->assertIsArray($own);

        return $own;
    }

    /** The app's security config as at boot: the given own array, then core's merged under it by the provider. */
    private function bootSecurityConfig(array $own): void
    {
        $this->assertFalse($this->app->configurationIsCached(), 'a cached config skips mergeConfigFrom');
        config(['security' => $own]);
        $merge = new \ReflectionMethod(CoreServiceProvider::class, 'mergeConfigFrom');
        $merge->invoke(new CoreServiceProvider($this->app), self::coreConfigFile(), 'security');
    }

    #[Test]
    public function test_the_app_reads_cores_one_list(): void
    {
        $own = $this->ownSecurityConfig();
        $this->assertArrayNotHasKey('naughty_words_list', $own, $this->app->configPath('security.php').' has its own naughty_words_list: it overrides core\'s');

        $this->bootSecurityConfig($own);
        $core = require self::coreConfigFile();
        $this->assertIsArray($core);
        $this->assertSame(self::LIST, $core['naughty_words_list'] ?? null, 'core\'s list is NAUGHTY_WORDS_LIST');
        $this->assertSame(self::LIST, config('security.naughty_words_list'), 'the app\'s list is core\'s');

        // the merge's rule: a key in the app's own file wins over core's
        $this->bootSecurityConfig(['naughty_words_list' => 'own-copy']);
        $this->assertSame('own-copy', config('security.naughty_words_list'));
    }

    #[Test]
    public function test_a_word_of_the_list_is_refused_through_a_module_route(): void
    {
        $this->bootSecurityConfig($this->ownSecurityConfig());

        // the app's first POST route of a module (not core's, not identity's)
        $posts = array_values(array_filter(Route::getRoutes()->getRoutes(),
            fn (RoutingRoute $r): bool => in_array('POST', $r->methods(), true) && str_starts_with($r->uri(), 'api/')));
        $routes = array_values(array_filter($posts, function (RoutingRoute $r): bool {
            $action = ltrim($r->getActionName(), '\\'); // (tags' routes name it with a leading '\')

            return str_starts_with($action, 'NewSolari\\') && ! str_starts_with($action, 'NewSolari\\Core\\')
                && ! str_starts_with($action, 'NewSolari\\Identity\\');
        }));
        $this->assertNotEmpty($routes, 'no module POST route in this app; its POST routes: '
            .implode(', ', array_map(fn (RoutingRoute $r): string => $r->uri().' '.$r->getActionName(), $posts)));
        $uri = '/'.preg_replace('/\{[^}]+\}/', '00000000-0000-4000-8000-000000000000', $routes[0]->uri());

        $naughty = $this->postJson($uri, ['title' => 'a Zorkquux here', 'name' => 'n', 'content' => 'c']);
        $this->assertSame(400, $naughty->status(), "POST {$uri}: ".$naughty->getContent());
        $this->assertStringContainsString('inappropriate language', (string) $naughty->json('result'));

        $clean = $this->postJson($uri, ['title' => 'a quiet title', 'name' => 'n', 'content' => 'c']);
        $this->assertStringNotContainsString('inappropriate language', (string) $clean->getContent(), "POST {$uri} without the word");

        $this->assertTrue(Validator::make(['username' => 'blorpfizz'], ['username' => [new ValidUsername]])->fails(), 'a username of the list');
        $this->assertFalse(Validator::make(['username' => 'quietname42'], ['username' => [new ValidUsername]])->fails(), 'a username without it');
    }
}
