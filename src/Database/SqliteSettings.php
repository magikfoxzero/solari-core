<?php

namespace NewSolari\Core\Database;

/**
 * The one definition of a SQLite connection: webos/config/database.php and every module service's
 * config/database.php define their 'sqlite' connection as SqliteSettings::connection(...)
 * (verification/bin/check_sqlite_settings.py refuses any other definition, and any of these settings
 * written elsewhere). A SQLite install is webos, which runs the modules inside it (webos/composer.json's
 * path repositories) with webos's config; the module services use the same settings for their own
 * suites and when they run on their own, so a probe of a module sees what production runs (found
 * 2026-12-19: a service without the entry ran on Laravel's default, a rollback journal, where a reader's
 * lock holds another connection's commit back and the window a probe looks for never opens).
 *
 * The values (PRAGMAS):
 *   - busy_timeout 5000: a writer waits up to 5 s for another's write lock (WriteLock) before it fails;
 *   - journal_mode wal: readers never block the writer, nor the writer them;
 *   - synchronous normal: what WAL makes safe against a crash of the process (not of the machine);
 *   - transaction_mode DEFERRED: Laravel begins each transaction in this mode (since PHP 8.4,
 *     Illuminate\Database\SQLiteConnection). IMMEDIATE would make a transaction that only reads hold up
 *     every writer, and fail in a way no retry catches; what cures a read-then-write transaction is
 *     WriteLock, whose docblock has the measurements.
 *
 * There is deliberately no generic "overrides" argument: a config could set a pragma through it and
 * pass the drift check. The one other value anything needs is a probe's second connection's shorter
 * wait (Testing\SqliteWriteWindow): $busyTimeoutMs.
 *
 * The callers read env() and pass the values in, so `config:cache` keeps working (env() only in the
 * config files); this class reads no environment and no config.
 */
final class SqliteSettings
{
    /** @var array{busy_timeout: int, journal_mode: string, synchronous: string, transaction_mode: string} */
    public const PRAGMAS = [
        'busy_timeout' => 5000,
        'journal_mode' => 'wal',
        'synchronous' => 'normal',
        'transaction_mode' => 'DEFERRED',
    ];

    /**
     * A complete 'sqlite' connection: the driver, $database (a file path, or ':memory:'), $url, the
     * foreign keys, and PRAGMAS; $busyTimeoutMs, when given, instead of PRAGMAS' busy_timeout.
     *
     * @return array{driver: string, url: string|null, database: string, prefix: string, foreign_key_constraints: bool, busy_timeout: int, journal_mode: string, synchronous: string, transaction_mode: string}
     */
    public static function connection(string $database, ?string $url = null, bool $foreignKeys = true, ?int $busyTimeoutMs = null): array
    {
        $connection = [
            'driver' => 'sqlite',
            'url' => $url,
            'database' => $database,
            'prefix' => '',
            'foreign_key_constraints' => $foreignKeys,
        ] + self::PRAGMAS;
        if ($busyTimeoutMs !== null) {
            $connection['busy_timeout'] = $busyTimeoutMs;
        }

        return $connection;
    }
}
