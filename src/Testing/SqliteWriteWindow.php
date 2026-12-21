<?php

namespace NewSolari\Core\Testing;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Database\SqliteSettings;

/**
 * A probe of SQLite's read-then-write window (SQLITE-SWEEP-PLAN §4; WriteLock): a FILE SQLite database
 * with production's settings (SqliteSettings), two connections to it, and another connection's write
 * right after a chosen statement of the code under test.
 *
 * On SQLite (WAL, DEFERRED) a transaction's first read only opens a snapshot. If another connection
 * commits before the transaction's first write, that write fails at once ("database is locked",
 * SQLITE_BUSY_SNAPSHOT): a 500. A transaction that takes the write lock first (WriteLock) makes the other
 * connection wait instead. In one process the other connection cannot wait for the lock, so it gives up
 * after its own busy_timeout of 100 ms, where a real request would wait: the probe sees 'waits for the
 * lock'. So a probe is red on code that reads first (the other write 'committed', the code's write failed
 * "database is locked") and green on code that locks first ('waits for the lock', the code's write
 * stored).
 *
 * Use (in setUp() or the test; then drive the code under test, usually through its real route):
 *   $this->openSqliteWindow('fl');                         // connections fl_a (the default now) and fl_b
 *   $this->commitFromAnotherConnectionAfter('select "record_id" from "folders"');   // or a Closure
 *   ... the request ...
 *   [$this->otherConnectionsWrite(), $this->loggedError('Update failed')]   // 'waits for the lock', null
 *   $this->otherSqliteConnection()->table(...)                               // what was stored
 *
 * It never touches the suite's own database, so a probe runs the same in the SQLite and the MySQL suite
 * (in both it tests SQLite; statementsOnMysql() / assertNoExtraStatementOnMysql() show what MySQL runs).
 * The file is named by process id and monotonic nanoseconds (two suites of one app can run at once over
 * one storage/framework, and a pid alone could repeat in two containers; no CSPRNG: the name protects
 * nothing, and crypto/scan.py inventories every random_bytes()), and is removed with its
 * -wal/-shm/-journal files when the application is destroyed, before RefreshDatabase's rollback (which
 * acts on the default connection, restored first).
 *
 * It collapses the setup the first probes copied: core's LockIfLiveTakesTheWriteLockFirstTest (now on
 * it), folders' FolderRenameTakesTheWriteLockFirstTest, tasks' TaskUpdateWhileAnotherRequestCommitsOnSqliteTest,
 * support's FeedbackUpdateWhileAnotherRequestWritesOnSqliteTest, prompts'
 * PromptUpdateWhileAnotherRequestCommitsOnSqliteTest, investigations'
 * InvestigationUpdateWhileAnotherRequestCommitsOnSqliteTest, bottles' AchievementAwardTakesTheWriteLockFirstTest
 * (each module lane moves its own; blocknotes' BlockNoteChainWriteTakesTheWriteLockFirstTest is lane A's).
 * Core's TestCase uses it (a trait no analysed class uses is a PHPStan error); a module's TestCase or
 * probe uses it directly. Probes carry #[RequiresPhpExtension('pdo_sqlite')].
 */
trait SqliteWriteWindow
{
    /** @var array{prefix: string, file: string, default: string}|null the open window */
    private ?array $sqliteWindow = null;

    /** What the other connection's write in the window met: null (the window never opened), 'committed', 'waits for the lock', or the error. */
    private ?string $sqliteWindowOther = null;

    /** @var list<array{message: string, error: string}> what was logged with an error, in order */
    private array $sqliteWindowLog = [];

    /**
     * Open the window: a new SQLite file; connections <prefix>_a (production's settings; made the
     * default connection) and <prefix>_b (the same, busy_timeout 100); the app's migrations run on
     * <prefix>_a ($migrate true), or only those under the given absolute paths, or none (false); the
     * table window_other(id) for the other connection's writes. Fails at once unless <prefix>_a
     * runs WAL with busy_timeout 5000 and <prefix>_b busy_timeout 100: a probe without production's
     * settings proves nothing (in a rollback journal the window does not open in one process).
     *
     * @param  bool|list<string>  $migrate
     */
    protected function openSqliteWindow(string $prefix = 'sw', bool|array $migrate = true): void
    {
        if ($this->sqliteWindow !== null) {
            throw new \LogicException('openSqliteWindow(): a test opens one window');
        }
        $file = storage_path('framework/sqlite_window_'.$prefix.'_'.getmypid().'_'.hrtime(true).'.sqlite');
        touch($file);
        $a = $prefix.'_a';
        $b = $prefix.'_b';
        config([
            "database.connections.$a" => SqliteSettings::connection($file),
            "database.connections.$b" => SqliteSettings::connection($file, busyTimeoutMs: 100),
        ]);
        $this->sqliteWindow = ['prefix' => $prefix, 'file' => $file, 'default' => DB::getDefaultConnection()];
        // first of the teardown callbacks: RefreshDatabase's (registered in setUp) rolls back the
        // connection config('database.default') names, which must be the suite's own again by then
        array_unshift($this->beforeApplicationDestroyedCallbacks, function (): void {
            $this->closeSqliteWindow();
        });
        DB::setDefaultConnection($a);
        Event::listen(MessageLogged::class, function (MessageLogged $log): void {
            $error = $log->context['error'] ?? $log->context['exception'] ?? null;
            $text = $error instanceof \Throwable ? $error->getMessage() : $error;
            if (is_string($text)) {
                $this->sqliteWindowLog[] = [
                    'message' => $log->message,
                    'error' => str_contains($text, 'database is locked') ? 'database is locked' : $text,
                ];
            }
        });

        if ($migrate !== false) {
            $options = ['--database' => $a, '--force' => true];
            if (is_array($migrate)) {
                $options += ['--path' => $migrate, '--realpath' => true];
            }
            $code = Artisan::call('migrate', $options);
            $this->assertSame(0, $code, 'openSqliteWindow(): migrate failed: '.Artisan::output());
        }
        Schema::connection($a)->create('window_other', function (Blueprint $table): void {
            $table->string('id')->primary();
        });

        $this->assertSame(
            ['wal', '5000', '100'],
            [$this->sqliteWindowPragma($a, 'journal_mode'), $this->sqliteWindowPragma($a, 'busy_timeout'), $this->sqliteWindowPragma($b, 'busy_timeout')],
            'openSqliteWindow(): the connections do not run production\'s SQLite settings (SqliteSettings)',
        );
    }

    /**
     * The other connection writes right after the first statement on <prefix>_a, inside a transaction,
     * that starts with $statement (or for which $statement(QueryExecuted) is true). Once per test.
     *
     * @param  string|Closure(QueryExecuted): bool  $statement
     */
    protected function commitFromAnotherConnectionAfter(string|Closure $statement): void
    {
        $a = $this->sqliteWindowName('a');
        DB::listen(function (QueryExecuted $query) use ($a, $statement): void {
            if ($this->sqliteWindowOther !== null || $query->connectionName !== $a || $query->connection->transactionLevel() < 1) {
                return;
            }
            if (is_string($statement) ? str_starts_with($query->sql, $statement) : $statement($query)) {
                $this->writeFromTheOtherConnection();
            }
        });
    }

    /**
     * The other connection writes at the first Eloquent $event ('saving', 'deleting', ...) of $model
     * that fires inside a transaction on <prefix>_a. Once per test.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     */
    protected function commitFromAnotherConnectionWhen(string $event, string $model): void
    {
        $a = $this->sqliteWindowName('a');
        Event::listen("eloquent.$event: $model", function () use ($a): void {
            if ($this->sqliteWindowOther === null && DB::connection($a)->transactionLevel() >= 1) {
                $this->writeFromTheOtherConnection();
            }
        });
    }

    /** What the other connection's write met: 'waits for the lock' (green), 'committed' (red), the error, or null (no window). */
    protected function otherConnectionsWrite(): ?string
    {
        return $this->sqliteWindowOther;
    }

    /**
     * After the code under test: the other connection writes again (the lock ends with the
     * transaction, so this must succeed), and the ids it has written: ['after'] when the window's write
     * waited, ['after', 'window'] when it committed.
     *
     * @return list<mixed>
     */
    protected function otherConnectionWritesAfter(): array
    {
        $other = $this->otherSqliteConnection();
        $other->table('window_other')->insert(['id' => 'after']);

        return array_values($other->table('window_other')->orderBy('id')->pluck('id')->all());
    }

    /** The window's write waited for the lock, and the other connection can write once the transaction is over. */
    protected function assertOtherConnectionWaited(): void
    {
        $this->assertSame(
            ['waits for the lock', ['after']],
            [$this->sqliteWindowOther, $this->otherConnectionWritesAfter()],
            'another connection committed inside the transaction: it did not take the write lock first',
        );
    }

    /** <prefix>_b: to read what was stored, as another request would. */
    protected function otherSqliteConnection(): Connection
    {
        return DB::connection($this->sqliteWindowName('b'));
    }

    /** The error logged with $message ('Update failed', ...), 'database is locked' for that one; null when none was. */
    protected function loggedError(string $message): ?string
    {
        foreach ($this->sqliteWindowLog as $entry) {
            if ($entry['message'] === $message) {
                return $entry['error'];
            }
        }

        return null;
    }

    /**
     * The statements $fn runs on MySQL: on <prefix>_my, a MySQL connection (MySQL's grammar and driver
     * name) whose PDO is an in-memory SQLite one so that transactions can begin, made the default
     * connection for $fn, in pretend mode (nothing runs; a read returns no row).
     *
     * @param  Closure(Connection): mixed  $fn
     * @return list<string>
     */
    protected function statementsOnMysql(Closure $fn): array
    {
        $name = $this->sqliteWindowName('my');
        if (config("database.connections.$name") === null) {
            config(["database.connections.$name" => ['driver' => 'mysql', 'database' => 'sqlite_window', 'prefix' => '']]);
            DB::extend($name, static fn (array $config, string $connection): MySqlConnection => new MySqlConnection(
                new \PDO('sqlite::memory:'), 'sqlite_window', '', $config + ['name' => $connection],
            ));
        }
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection($name);
        try {
            $log = DB::connection($name)->pretend($fn);
        } finally {
            DB::setDefaultConnection($default);
        }
        return array_column($log, 'query');
    }

    /**
     * On MySQL, $fn runs no write-lock statement (the no-op `... where 0 = 1` is SQLite's alone: there
     * the FOR UPDATE locks).
     *
     * @param  Closure(Connection): mixed  $fn
     */
    protected function assertNoExtraStatementOnMysql(Closure $fn): void
    {
        $locks = array_values(array_filter($this->statementsOnMysql($fn), static fn (string $sql): bool => str_ends_with($sql, ' where 0 = 1')));
        $this->assertSame([], $locks, 'on MySQL the write lock must be no statement');
    }

    private function writeFromTheOtherConnection(): void
    {
        try {
            $this->otherSqliteConnection()->table('window_other')->insert(['id' => 'window']); // another request's write
            $this->sqliteWindowOther = 'committed';
        } catch (QueryException $e) {
            $this->sqliteWindowOther = str_contains($e->getMessage(), 'database is locked') ? 'waits for the lock' : $e->getMessage();
        }
    }

    private function sqliteWindowName(string $suffix): string
    {
        if ($this->sqliteWindow === null) {
            throw new \LogicException('call openSqliteWindow() first');
        }

        return $this->sqliteWindow['prefix'].'_'.$suffix;
    }

    private function sqliteWindowPragma(string $connection, string $pragma): string
    {
        $row = DB::connection($connection)->selectOne('pragma '.$pragma);
        $value = is_object($row) ? (array_values(get_object_vars($row))[0] ?? null) : null;

        return is_scalar($value) ? (string) $value : '';
    }

    private function closeSqliteWindow(): void
    {
        if ($this->sqliteWindow === null) {
            return;
        }
        ['prefix' => $prefix, 'file' => $file, 'default' => $default] = $this->sqliteWindow;
        $this->sqliteWindow = null;
        DB::setDefaultConnection($default);
        foreach (['a', 'b', 'my'] as $suffix) {
            DB::purge($prefix.'_'.$suffix);
        }
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (is_file($file.$suffix)) {
                unlink($file.$suffix);
            }
        }
    }
}
