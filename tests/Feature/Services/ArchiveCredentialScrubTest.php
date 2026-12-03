<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Support\ArrayShape;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Archives keep no credentials (FIXUP-4, 2026-12-02; the coordinator's decision for the owner's
 * review). ArchiveService copies a row's columns into its table's _archive table as they are, so an
 * archived user's password_hash, remember_token and account_recovery_token sat in
 * identity_users_archive until archive:purge (never, while ARCHIVE_PURGE_DAYS is unset). Each
 * table's `scrub` columns (config/archive.php) are now null in the archive copy; nothing else
 * changes (the round trip of every other column: CORE-22, ArchiveRoundTripPropertyTest).
 *
 *  - a deleted user archived through ArchiveService with webos' own configuration keeps none of its
 *    credentials in the archive, and every other column as it was;
 *  - every column of a table that has an _archive table (the tables ArchiveService can archive) whose
 *    name looks like a credential is scrubbed or accounted for in NOT_CREDENTIALS with its reason, and
 *    every scrubbed column exists and is nullable in its archive (else no row would archive).
 */
class ArchiveCredentialScrubTest extends TestCase
{
    use RefreshDatabase;

    /** A column name that may hold a credential (the coordinator's list, and their usual spellings). */
    private const CREDENTIAL = '/password|passwd|passphrase|secret|token|recover|totp|otp|passkey|credential|private|api_?key|key|hash|salt|signature/i';

    /**
     * Columns that match CREDENTIAL but hold no credential: table.column => why it is kept.
     *
     * @var array<string, string>
     */
    private const NOT_CREDENTIALS = [
        'blocknotes.previous_hash' => 'the version chain\'s link: the previous version\'s content hash (integrity data the chain publishes)',
        'blocknotes.current_hash' => 'the version\'s content hash (integrity data the chain publishes)',
        'blocknotes.supersedes_hash' => 'the superseded version\'s content hash (integrity data the chain publishes)',
        'blocknotes.signature' => 'the version\'s signature, checked with the public key (integrity, not a secret)',
        'files.file_hash' => 'the content\'s checksum',
        'file_versions.file_hash' => 'the content\'s checksum',
        'files.encryption_key' => 'the file\'s data key wrapped by the master key, as in the live row: not a credential, and the archived file is unreadable without it (owner decision, FIXUP-4 report)',
        'notes.encryption_key' => 'the note\'s data key wrapped by the master key, as in the live row: not a credential, and the archived content is unreadable without it (owner decision, FIXUP-4 report)',
        'identity_users.password_required' => 'a flag',
        'identity_users.password_change_required' => 'a flag',
        'identity_users.account_recovery_expires' => 'when the (scrubbed) recovery token expired',
        'identity_users.tokens_valid_after' => 'a time (tokens issued before it are refused), not a token',
        'prompt_responses.input_tokens' => 'how many tokens an AI call read',
        'prompt_responses.output_tokens' => 'how many tokens an AI call wrote',
        'registry_settings.key' => 'the setting\'s name (its value is encrypted at rest by RegistrySetting)',
    ];

    /** identity_users' credentials (webos' config/archive.php). */
    private const USER_CREDENTIALS = ['password_hash', 'remember_token', 'account_recovery_token'];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'archive.enabled' => true,
            'archive.chunk_delay_ms' => 0,
            'archive.logging.enabled' => false,
        ]);
    }

    #[Test]
    public function test_an_archived_user_keeps_no_credentials_and_everything_else(): void
    {
        $this->assertSame(self::USER_CREDENTIALS, config('archive.tables.identity_users.scrub'), 'webos\' configuration scrubs the user\'s credentials');
        $now = now()->format('Y-m-d H:i:s');
        DB::table('identity_partitions')->insert(['record_id' => 'partition-scrub', 'name' => 'Scrub', 'is_active' => true,
            'deleted' => false, 'created_at' => $now, 'updated_at' => $now]);
        foreach (['user-scrub-keep' => false, 'user-scrub-gone' => true] as $id => $deleted) {
            DB::table('identity_users')->insert([
                'record_id' => $id, 'partition_id' => 'partition-scrub', 'username' => $id, 'email' => "{$id}@example.com",
                'first_name' => 'First', 'last_name' => 'Last',
                'password_hash' => '$2y$04$abcdefghijklmnopqrstuuJ3xT0m0Gx2V1nqkUQ6TrW9Ow1v2Hm5a',
                'remember_token' => "remember-{$id}", 'account_recovery_token' => "recovery-{$id}",
                'account_recovery_expires' => '2026-12-03 10:00:00', 'tokens_valid_after' => '2026-12-01 09:00:00',
                'pending_email' => "pending-{$id}@example.com", 'is_active' => true, 'deleted' => $deleted,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $before = (array) DB::table('identity_users')->where('record_id', 'user-scrub-gone')->first();
        foreach (self::USER_CREDENTIALS as $column) {
            $this->assertNotNull($before[$column] ?? null, "the user had a {$column} to scrub");
        }

        $result = app(ArchiveService::class)->archiveTable('identity_users', null, true);

        $this->assertSame([1, 0, 0], [$result->archived, $result->failed, $result->skipped], $result->message);
        $this->assertSame(['user-scrub-keep'], DB::table('identity_users')->pluck('record_id')->all(), 'only the live user stays');
        $live = (array) DB::table('identity_users')->where('record_id', 'user-scrub-keep')->first();
        $this->assertSame('remember-user-scrub-keep', $live['remember_token'], 'a live user keeps its credentials');
        $archived = (array) DB::table('identity_users_archive')->where('original_record_id', 'user-scrub-gone')->first();
        $this->assertNotSame([], $archived, 'the user is in the archive');
        unset($before['record_id']);
        foreach ($before as $column => $value) {
            $this->assertArrayHasKey($column, $archived, "identity_users_archive has {$column}");
            if (in_array($column, self::USER_CREDENTIALS, true)) {
                $this->assertNull($archived[$column], "identity_users_archive.{$column} keeps no credential");
            } else {
                $this->assertEquals($value, $archived[$column], "identity_users_archive.{$column} is as it was");
            }
        }
    }

    #[Test]
    public function test_every_credential_column_of_an_archived_table_is_scrubbed_or_accounted_for(): void
    {
        $listing = Schema::getTableListing(Schema::getCurrentSchemaName(), false);
        $configured = config('archive.tables');
        $this->assertIsArray($configured);
        $tables = array_map('strval', array_keys($configured));
        foreach ($listing as $name) {
            if (str_ends_with($name, '_archive')) {
                $tables[] = substr($name, 0, -8);
            }
        }

        $problems = [];
        $matched = [];
        $scrubbedCount = 0;
        foreach (array_unique($tables) as $table) {
            if (! in_array($table, $listing, true) || ! in_array($table.'_archive', $listing, true)) {
                continue; // nothing of it is archived (ArchiveService skips a table without an archive)
            }
            $scrub = isset($configured[$table]) && is_array($configured[$table]) && array_key_exists('scrub', $configured[$table])
                ? ArrayShape::stringList($configured[$table], 'scrub') : [];
            $archive = [];
            foreach (Schema::getColumns($table.'_archive') as $column) {
                $archive[ArrayShape::string($column, 'name')] = $column;
            }
            $columns = array_map(fn (array $c): string => ArrayShape::string($c, 'name'), Schema::getColumns($table));
            foreach ($columns as $column) {
                if (preg_match(self::CREDENTIAL, $column) !== 1) {
                    continue;
                }
                $matched["{$table}.{$column}"] = true;
                if (! in_array($column, $scrub, true) && ! isset(self::NOT_CREDENTIALS["{$table}.{$column}"])) {
                    $problems[] = "{$table}.{$column} may hold a credential: scrub it (archive.tables.{$table}.scrub) or account for it in NOT_CREDENTIALS";
                }
            }
            foreach ($scrub as $column) {
                $scrubbedCount++;
                if (! in_array($column, $columns, true)) {
                    $problems[] = "archive.tables.{$table}.scrub names {$column}, which {$table} does not have";
                } elseif (($archive[$column]['nullable'] ?? false) !== true) {
                    $problems[] = "{$table}_archive.{$column} is scrubbed but NOT NULL: no row of {$table} could be archived";
                }
                if (isset(self::NOT_CREDENTIALS["{$table}.{$column}"])) {
                    $problems[] = "{$table}.{$column} is scrubbed and accounted for as no credential";
                }
            }
        }
        foreach (array_keys(self::NOT_CREDENTIALS) as $entry) {
            if (! isset($matched[$entry])) {
                $problems[] = "NOT_CREDENTIALS names {$entry}, which no archived table has: remove it";
            }
        }

        $this->assertArrayHasKey('identity_users.password_hash', $matched, 'the archived tables\' columns were read');
        $this->assertSame([], $problems, 'archives keep no credentials');
        $this->assertGreaterThanOrEqual(count(self::USER_CREDENTIALS), $scrubbedCount, 'the declared scrub columns were found');
    }
}
