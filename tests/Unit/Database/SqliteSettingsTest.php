<?php

namespace NewSolari\Core\Tests\Unit\Database;

use NewSolari\Core\Database\SqliteSettings;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SqliteSettings::connection() is the one definition of a SQLite connection (webos/config/database.php
 * and every module service's config use it; verification/bin/check_sqlite_settings.py). What it gives is
 * pinned whole, and webos's own config is pinned to it (the runtime half of the drift check: the probes'
 * openSqliteWindow() asserts WAL and the wait on the connections it makes from it).
 */
class SqliteSettingsTest extends TestCase
{
    #[Test]
    public function test_a_connection_is_the_driver_the_file_the_foreign_keys_and_productions_pragmas(): void
    {
        $this->assertSame([
            'driver' => 'sqlite', 'url' => null, 'database' => '/data/app.sqlite', 'prefix' => '', 'foreign_key_constraints' => true,
            'busy_timeout' => 5000, 'journal_mode' => 'wal', 'synchronous' => 'normal', 'transaction_mode' => 'DEFERRED',
        ], SqliteSettings::connection('/data/app.sqlite'));
    }

    #[Test]
    public function test_the_url_the_foreign_keys_and_a_probes_shorter_wait_are_the_callers(): void
    {
        $connection = SqliteSettings::connection(':memory:', 'sqlite:///x.sqlite', false, 100);

        $this->assertSame(
            ['sqlite:///x.sqlite', ':memory:', false, 100, 'wal'],
            [$connection['url'], $connection['database'], $connection['foreign_key_constraints'], $connection['busy_timeout'], $connection['journal_mode']],
        );
    }

    #[Test]
    public function test_webos_defines_its_sqlite_connection_with_it(): void
    {
        $sqlite = config('database.connections.sqlite');
        $this->assertIsArray($sqlite);
        $database = $sqlite['database'] ?? null;
        $this->assertIsString($database);

        $this->assertSame(SqliteSettings::connection($database, $sqlite['url'] ?? null, (bool) ($sqlite['foreign_key_constraints'] ?? true)), $sqlite);
    }
}
