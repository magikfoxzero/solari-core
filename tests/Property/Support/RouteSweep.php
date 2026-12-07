<?php

namespace NewSolari\Core\Tests\Property\Support;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends generated requests to the real HTTP kernel, authenticated the way production is (an RS256
 * JWT in the Authorization header through AuthenticationMiddleware, never the test-only
 * X-Test-User-Id path), and judges each one against TenantWorld:
 *
 *  - no 5xx (502/503/504 only when the request called a faked upstream service);
 *  - no response body (JSON, streamed export or file download) contains a B marker;
 *  - no row of B changed (B's tables read back after any request that wrote);
 *  - no row of A changed to name one of B's ids (a cross-tenant reference);
 *  - a refused request (4xx) changed no row at all;
 *  - the instance was not put into maintenance mode (an instance-wide effect).
 *
 * Every request runs inside a transaction that is rolled back afterwards, so each starts from
 * the seeded world. The cache (array store: rate-limit counters, partition-app flags) is flushed
 * before each one, outgoing HTTP is faked (an unavailable upstream), storage is faked.
 *
 * Use from a test case that uses RefreshDatabase.
 */
trait RouteSweep
{
    /**
     * Rows a request may create for its own caller even when it then refuses (4xx): first-use
     * defaults that any request of the module creates the first time it meets the user, in the
     * caller's own partition. Accounted for here; any other change by a refused request is a finding.
     */
    private const FIRST_USE_ROWS = [
        // bottles: TideService::getUserTideSchedule() and UserBottlePreferences::forUser() create the
        // caller's schedule, preferences and balance; the first schedule sends the welcome bottles
        // from the partition's "ocean" sender (created on first use: see the report, F-BOTTLES-OCEAN)
        'user_bottle_preferences' => 'the caller\'s bottles preferences',
        'tide_schedules' => 'the caller\'s tide schedule',
        'user_bottle_balances' => 'the caller\'s bottle balance',
        'bottles' => 'the welcome bottles sent to the caller',
        'bottle_interactions' => 'the caller receiving the welcome bottles',
        'identity_users' => 'the partition\'s bottle_ocean sender',
        // youtube-transcripts: YouTubeImport::start() creates the caller's lock row (user_id and
        // timestamps only, no partition: what the per-user limits' SELECT ... FOR UPDATE locks) before
        // the transaction that may then refuse the import (409 a channel being imported, 429 a limit):
        // inserted inside it, two first requests deadlocked upgrading the lock. Found by the deep run
        // of 2026-12-06 (a refused re-import); the caller's own row only
        'youtube_import_users' => 'the caller\'s import lock row',
    ];

    /**
     * Columns that may name another partition's id without being a reference into it: what reads
     * them is scoped to the reader's partition.
     */
    private const OPAQUE_REFERENCE_COLUMNS = [
        // provenance tag a meta-app sets ('nullable|string|max:36', MiniAppBase::validateData); its
        // readers (MetaAppBase::deleteSourceLinkedRecords, HasSourcePlugin::scopeFromRecord) query
        // through PartitionScope, so a tag naming B's record links nothing of B's
        'source_record_id',
    ];

    /**
     * With the AI provider unavailable - here, no credentials - a route whose purpose is AI
     * answers 503 with this message (ai-service AIServiceUnavailableException), counted as an
     * unavailable upstream; a route that needs no AI answers as usual. Until 2026-11-30 every route
     * that only resolved the AI service answered 500 (ClaudeAIService threw from its constructor),
     * a class of finding this trait counted instead of failing on; a 500 is a finding again.
     */
    private const AI_UNAVAILABLE = 'The AI service is unavailable - please try again later';

    /** @param list<string> $refs "column=id" entries @return list<string> */
    private static function unaccountedRefs(array $refs): array
    {
        return array_values(array_filter($refs, fn ($r) => ! in_array(explode('=', explode('~', $r)[0])[0], self::OPAQUE_REFERENCE_COLUMNS, true)));
    }

    /**
     * Extra judgement, run after each request before it is rolled back (the database as the
     * request left it): returns findings. Set by a test that checks something the sweep does not.
     *
     * @var (\Closure(): list<string>)|null
     */
    protected ?\Closure $probe = null;

    /** A first-use row (FIRST_USE_ROWS) of the caller's own partition, for the caller or its partition's ocean sender. */
    private function ownFirstUseRow(string $table, string $json, string $actor): bool
    {
        $row = json_decode($json, true);
        if ($table === 'youtube_import_users') {
            // one row per user, no partition column: the caller's own, nothing else in it
            return ($row['user_id'] ?? null) === TenantWorld::userId($actor)
                && array_diff(array_keys((array) $row), ['user_id', 'created_at', 'updated_at']) === [];
        }
        $home = DB::table('identity_users')->where('record_id', TenantWorld::userId($actor))->value('partition_id');
        if (($row['partition_id'] ?? null) !== $home) {
            return false;
        }
        if ($table === 'identity_users') {
            return ($row['username'] ?? null) === 'bottle_ocean';
        }
        $userColumn = $row['user_id'] ?? $row['recipient_id'] ?? null;

        return $table === 'bottles' || $userColumn === TenantWorld::userId($actor);
    }

    protected TenantWorld $world;

    /** @var array<string, array<string, array<string, string>>> */
    private array $baseline = [];

    /** @var array<string, string> actor => bearer token */
    private array $tokens = [];

    private int $requestCount = 0;

    private bool $listening = false;

    /** @var list<string> write statements of the request being judged */
    private array $sqlWrites = [];

    /** @var array<string, true> tables they wrote ('*': one not recognised) */
    private array $sqlTables = [];

    /** @var list<string> error-level log lines of the request being judged */
    private array $logged = [];

    /** @var array<string, int> */
    protected array $stats = [];

    protected function setUpWorld(): void
    {
        // No request leaves the test: Laravel's HTTP client answers "upstream unavailable", and the
        // SDKs that bring their own client (Anthropic, Stripe, web push, ...) get no credentials
        // (the suites run with the app's .env, which may hold real keys); the AI client goes
        // through Laravel's HTTP client (http mode) instead of the SDK.
        config([
            'services.anthropic.api_key' => null, 'services.ai.endpoint' => 'http://pbt-iam-ai.invalid',
            'services.giphy.api_key' => null, 'services.youtube.api_key' => null, 'services.transcriptapi.api_key' => null,
            'services.transcriptapi.base_url' => 'http://pbt-iam-transcripts.invalid', 'services.webpush.private_key' => null,
            'services.fcm.service_account_path' => null, 'stripe.secret' => null, 'stripe.key' => null, 'revenuecat.api_key' => null,
        ]);
        // Queued jobs are queued, not run (the suites' QUEUE_CONNECTION is sync): in production they
        // run after the response, so no answer judged here depends on one. What jobs write is not
        // judged by these sweeps.
        \Illuminate\Support\Facades\Queue::fake();
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['value' => false, 'result' => 'pbt: upstream unavailable'], 503));
        foreach (['local', 'public', 's3', 'files', (string) config('filesystems.default')] as $disk) {
            try {
                Storage::fake($disk);
            } catch (\Throwable) {
            }
        }
        $this->world = new TenantWorld;
        $this->world->seed();
        // a sweep over a partial world passes for the wrong reason (no B row to leak) or fails
        // for one (a 404 where a 403 was due): stop here and name what is missing
        if ($this->world->seedFailures !== []) {
            $this->fail('the generic seeder could not fill '.count($this->world->seedFailures).' table(s): '.json_encode($this->world->seedFailures, JSON_UNESCAPED_SLASHES));
        }
        $this->baseline = $this->world->snapshot();
        // what a controller logged before answering 5xx (they catch the exception and log it)
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Log\Events\MessageLogged::class, function ($event) {
            if ($this->listening && in_array($event->level, ['error', 'critical', 'alert', 'emergency'], true)) {
                $context = $event->context;
                unset($context['trace']);
                if (isset($context['exception']) && $context['exception'] instanceof \Throwable) {
                    $e = $context['exception'];
                    $context['exception'] = get_class($e).': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine();
                }
                $this->logged[] = $event->message.' '.substr((string) json_encode($context, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES), 0, 400);
            }
        });
        DB::listen(function ($query) {
            if (! $this->listening) {
                return;
            }
            if (preg_match('/^\s*(insert(?:\s+or\s+\w+)?\s+into|update|delete\s+from|replace\s+into)\s+[`"]?(\w+)[`"]?/i', $query->sql, $m)) {
                $this->sqlWrites[] = $m[0];
                $this->sqlTables[$m[2]] = true;
            } elseif (preg_match('/^\s*(insert|update|delete|replace|alter|drop|truncate|create)\b/i', $query->sql)) {
                $this->sqlWrites[] = $query->sql;
                $this->sqlTables['*'] = true;
            }
        });
    }

    /**
     * No authenticated user before the next request, as a fresh PHP process starts. Not
     * Auth::forgetGuards(): every guard it makes anew registers a container rebinding callback
     * that keeps the last user (with its loaded groups and permissions) alive, ~1 MB a request.
     */
    /**
     * The default store (rate-limit counters, partition-app flags) and the shared one
     * (TokenRevocation: a request that ends sessions, e.g. POST /auth/logout-everywhere, revokes
     * the actor's sid there; SharedCache), as a request after a fresh deploy finds them.
     */
    protected static function flushCaches(): void
    {
        Cache::flush();
        try {
            Cache::store(\NewSolari\Core\Security\TokenRevocation::STORE)->flush();
        } catch (\Throwable) {
        }
    }

    /**
     * Roll back to transaction level $level and release the savepoint: Laravel's nested rollBack()
     * is ROLLBACK TO SAVEPOINT, which keeps the savepoint, and SQLite stacks another one at every
     * SAVEPOINT of the same name (MySQL replaces it), so its in-memory journal grew with every
     * request until the container ran out of memory.
     */
    protected static function rollBackTo(int $level): void
    {
        while (DB::transactionLevel() > $level) {
            DB::rollBack();
        }
        if ($level > 0) {
            try {
                DB::unprepared('RELEASE SAVEPOINT trans'.($level + 1));
            } catch (\Throwable) {
                // none to release (the code under test released or rolled it back itself)
            }
        }
    }

    protected static function forgetUser(): void
    {
        $guard = Auth::guard();
        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        }
    }

    protected function token(string $actor): string
    {
        if (! isset($this->tokens[$actor])) {
            $id = TenantWorld::userId($actor);
            $row = DB::table('identity_users')->where('record_id', $id)->first();
            $now = time();
            $this->tokens[$actor] = JWT::encode([
                'iss' => config('jwt.oidc.issuer', 'https://auth.test.local'), 'aud' => 'solari',
                'iat' => $now - 60, 'nbf' => $now - 60, 'exp' => $now + 86400, 'original_iat' => $now - 60,
                'jti' => TenantWorld::uuid('jti|'.$actor), 'sid' => md5('sid|'.$actor), 'sub' => $id,
                'partition_id' => $row->partition_id, 'username' => $row->username,
                'is_system_user' => (bool) $row->is_system_user, 'is_active' => (bool) $row->is_active,
            ], (string) file_get_contents(base_path('tests/fixtures/oidc-test-private.pem')), 'RS256', (string) config('jwt.oidc.key_id', 'test-key-1'));
        }

        return $this->tokens[$actor];
    }

    /**
     * Send one request and judge it. Returns [status, findings, info].
     *
     * @param  array<string, mixed>|null  $body  JSON body (null: none)
     * @param  array<string, string>  $headers
     * @param  bool  $mayCrossPartitions  the actor may read/write B here (a system user on an identity admin route)
     * @return array{0: int, 1: list<string>, 2: array<string, mixed>}
     */
    protected function sendAndJudge(string $actor, string $method, string $uri, ?array $body, array $headers = [], bool $mayCrossPartitions = false, ?string $label = null): array
    {
        $label ??= "{$actor} {$method} /{$uri}";
        $this->sqlWrites = [];
        $this->sqlTables = [];
        $this->logged = [];

        self::flushCaches();
        self::forgetUser();
        $server = ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '10.9.'.intdiv($this->requestCount % 60000, 250).'.'.($this->requestCount % 250 + 1)];
        if ($actor !== 'anonymous') {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$this->token($actor);
        }
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $content = null;
        if ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
            $content = json_encode($body, JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        $this->requestCount++;

        $level = DB::transactionLevel();
        DB::beginTransaction();
        $recordedBefore = count(Http::recorded());
        $this->listening = true;
        $findings = [];
        $info = [];
        try {
            $response = $this->call($method, '/'.ltrim($uri, '/'), [], [], [], $server, $content);
            $status = $response->getStatusCode();
            $base = $response->baseResponse;
            if ($base instanceof StreamedResponse) {
                $text = (string) $response->streamedContent();
            } elseif ($base instanceof BinaryFileResponse) {
                $text = (string) @file_get_contents($base->getFile()->getPathname());
            } else {
                $text = (string) $response->getContent();
            }
            $matched = $response->baseRequest->route();
            $info['matched'] = $matched ? implode('|', array_diff($matched->methods(), ['HEAD'])).' '.$matched->uri() : null;
            $info['body'] = $text;
            $upstream = count(Http::recorded()) > $recordedBefore;

            // 502/503/504: an upstream this test makes unavailable (faked HTTP, no SDK credentials);
            // a module switched off for the instance (503 too) would mean the route was not reached
            $unavailable = in_array($status, [502, 503, 504], true) && ! str_contains($text, 'module is disabled');
            // The AI provider unavailable (no credentials here) answers 503 on a route whose
            // purpose is AI (AI_UNAVAILABLE), counted among the unavailable upstreams; a 500 is a
            // finding like any other
            if ($status === 503 && str_contains($text, self::AI_UNAVAILABLE)) {
                $this->stats['ai_unavailable_503'] = ($this->stats['ai_unavailable_503'] ?? 0) + 1;
            }
            // An integrity violation (SQLSTATE 23000: a foreign key naming nothing - a write
            // pointing at another partition's row that is gone, or at no row - or a duplicate) is
            // never filtered: whatever the status, each one is a finding to look at.
            $integrity = str_contains($text.' '.implode(' ', $this->logged), 'SQLSTATE[23000]');
            if ($integrity) {
                $this->stats['integrity_23000'] = ($this->stats['integrity_23000'] ?? 0) + 1;
            }
            if (($status >= 500 && ! $unavailable) || $integrity) {
                $findings[] = "{$label}: {$status} ".($integrity ? 'integrity violation (SQLSTATE 23000): ' : '').self::excerpt($text, 0, 300).($this->logged !== [] ? ' | logged: '.implode(' | ', $this->logged) : '');
            } elseif ($unavailable) {
                $this->stats['upstream_unavailable'] = ($this->stats['upstream_unavailable'] ?? 0) + 1;
            }
            if (! $mayCrossPartitions) {
                if (preg_match(TenantWorld::B_MARKER_PATTERN, $text, $m, PREG_OFFSET_CAPTURE)) {
                    $findings[] = "{$label}: {$status} response shows B's data: ".self::excerpt($text, (int) $m[0][1]);
                }
            }
            if ($this->sqlWrites !== []) {
                $tables = isset($this->sqlTables['*']) ? null : array_keys($this->sqlTables);
                $after = $this->world->snapshot($tables);
                foreach (TenantWorld::diff(array_intersect_key($this->baseline, $after), $after) as [$table, $key, $old, $new]) {
                    $bRow = ($old !== null && $this->world->isBRow($table, $old)) || ($new !== null && $this->world->isBRow($table, $new));
                    if ($bRow && ! $mayCrossPartitions) {
                        $findings[] = "{$label}: {$status} wrote B's {$table} row {$key}: ".self::rowChange($old, $new);
                    } elseif (! $bRow && $new !== null && ! $mayCrossPartitions && ($refs = self::unaccountedRefs($this->world->bIdsIn($new))) !== [] && ($old === null || self::unaccountedRefs($this->world->bIdsIn($old)) !== $refs)) {
                        $findings[] = "{$label}: {$status} stored a reference to B in {$table} {$key}: ".implode(', ', $refs);
                    }
                    if ($status >= 400 && $status < 500 && ! ($old === null && isset(self::FIRST_USE_ROWS[$table]) && $this->ownFirstUseRow($table, (string) $new, $actor))) {
                        $findings[] = "{$label}: refused ({$status}) but changed {$table} {$key}: ".self::rowChange($old, $new);
                    }
                }
            }
            if ($this->probe !== null) {
                foreach (($this->probe)() as $finding) {
                    $findings[] = "{$label}: {$status} {$finding}";
                }
            }
            if (app()->isDownForMaintenance()) {
                $info['maintenance'] = true;
                app()->maintenanceMode()->deactivate();
                @unlink(storage_path('framework/down'));
                if (! $mayCrossPartitions) {
                    $findings[] = "{$label}: {$status} put the whole instance into maintenance mode";
                }
            }
        } finally {
            $this->listening = false;
            self::rollBackTo($level);
        }
        $info['writes'] = count($this->sqlWrites);
        $this->stats['requests'] = ($this->stats['requests'] ?? 0) + 1;
        $this->stats['status_'.intdiv($status, 100).'xx'] = ($this->stats['status_'.intdiv($status, 100).'xx'] ?? 0) + 1;

        return [$status, $findings, $info];
    }

    protected static function excerpt(string $text, int $pos, int $width = 160): string
    {
        $start = max(0, $pos - 60);

        return json_encode(substr($text, $start, $width), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function rowChange(?string $old, ?string $new): string
    {
        if ($old === null) {
            return 'inserted '.substr((string) $new, 0, 240);
        }
        if ($new === null) {
            return 'deleted';
        }
        $o = json_decode($old, true);
        $n = json_decode($new, true);
        $changed = [];
        foreach ($n as $k => $v) {
            if (($o[$k] ?? null) !== $v) {
                $changed[] = $k.': '.json_encode($o[$k] ?? null).' -> '.json_encode($v);
            }
        }

        return 'updated '.substr(implode('; ', $changed), 0, 300);
    }
}
