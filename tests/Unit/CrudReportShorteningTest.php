<?php

namespace NewSolari\Core\Tests\Unit;

// (the core package's tests are not in webos's autoload-dev)
require_once __DIR__.'/../Property/Support/PropertyIterationsRollBack.php';
require_once __DIR__.'/../Property/Support/Crud/CrudPropertyTestCase.php';

use NewSolari\Core\Tests\Property\Support\Crud\CrudPropertyTestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The CRUD harness's failure report prints long values as a prefix and their length (D-37; CORE-6,
 * coverage/core.md CORE-28): report() printed the shrunk commands in full, so one 65,535-character
 * body value filled the log, and its step lines and failure message were not cut either. Values in
 * the shrunk commands longer than 80 characters keep their first 24 and their length; a step line
 * keeps 1000 characters, the failure message 2000, each with its length.
 */
class CrudReportShorteningTest extends TestCase
{
    private static function call(string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(CrudPropertyTestCase::class, $method);

        return $m->invoke(null, ...$args);
    }

    #[Test]
    public function test_long_values_in_the_shrunk_commands_keep_a_prefix_and_their_length(): void
    {
        $commands = [[
            'op' => 'create', 'actor' => 'a_owner',
            'body' => ['title' => str_repeat('k', 65535), 'note' => str_repeat('語', 81), 'short' => str_repeat('x', 80), 'n' => 7, 'list' => [str_repeat('Ω', 300)]],
        ]];

        $shortened = self::call('shortened', $commands);

        $this->assertSame(str_repeat('k', 24).'…(65535 characters)', $shortened[0]['body']['title']);
        $this->assertSame(str_repeat('語', 24).'…(81 characters)', $shortened[0]['body']['note']);
        $this->assertSame(str_repeat('x', 80), $shortened[0]['body']['short'], 'up to 80 characters as is');
        $this->assertSame(7, $shortened[0]['body']['n']);
        $this->assertSame([str_repeat('Ω', 24).'…(300 characters)'], $shortened[0]['body']['list']);
        $this->assertSame(['op', 'actor', 'body'], array_keys($shortened[0]), 'keys kept');
        $this->assertLessThan(400, strlen((string) json_encode($shortened, JSON_UNESCAPED_UNICODE)));
    }

    #[Test]
    public function test_a_long_line_is_cut_with_its_length(): void
    {
        $this->assertSame('short line', self::call('capped', 'short line'));
        $this->assertSame(str_repeat('a', 1000).'…(5000 characters)', self::call('capped', str_repeat('a', 5000)));
        $this->assertSame(str_repeat('b', 2000).'…(2001 characters)', self::call('capped', str_repeat('b', 2001), 2000));
    }
}
