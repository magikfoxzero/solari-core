<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Support/BuildsRows.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Core\Tests\Support\BuildsRows;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every column of the schema that may name a user is decided for a user's GDPR purge (C-GDPR round 2,
 * 2026-12-22): read from the database's own catalogue (SQLite and MySQL, every module's migrations), so a new
 * table cannot slip by. A column may name a user when its name says so (NAMES) or a foreign key ties it to
 * identity_users, and since C-GDPR round 3 (REVIEW-GDPR MEDIUM-1) when it is an id beside its type (<x>_id beside
 * <x>_type: target_type 'user'), a scope id beside its scope (scope_id beside scope: scope 'user'), or an e-mail
 * address (a column named *email*): those the name and key rules missed (a broadcast to a user, a user's setting, a
 * reset token). It is decided when it is
 *  - updated_by, deleted_by or archived_by (every table's: emptied by ArchiveService::gdprPurgeByUser() without an entry; a
 *    string column, or a user's id could not be matched),
 *  - created_by of an archive.tables entry (the user's records, purged),
 *  - a column of archive.gdpr.user_rows (the user's own rows, purged), of archive.gdpr.user_refs (others' rows,
 *    the reference emptied: the column or one of its companions), of archive.gdpr.user_rows_of_type (the id column
 *    and its type column), or of a table of archive.gdpr.elsewhere (another purge's, with its reason: the purge
 *    answers incomplete while such a row names the user),
 *  - a column of archive.tables.identity_users.purge_with (the account's own: they go with the account),
 *  - one of IN_CODE, decided by code outside archive.gdpr (where, each with its reason), or
 *  - one of NOT_USERS, which name no user, each with its reason.
 * An archive table's column is its live table's. And every column the configuration names is on the schema.
 *
 * What it cannot see: a column that names a user under another name, without a key to identity_users and beside no
 * type (an "account_ref"), and a user's id inside a JSON or text column (REVIEW-GDPR's shadow migration).
 */
class GdprUserColumnsAreAllDecidedTest extends TestCase
{
    use BuildsRows;
    use RefreshDatabase;

    private const NAMES = '/(user|_by$|owner|author|sender|recipient|creator|assignee|assigned_to|organi[sz]er|participant|member|invitee|inviter|host|attendee|guest|reviewer|approver|player|winner|buyer|seller|customer|reporter|investigator|subscriber|follower|friend|blocker|blocked|uploader|actor|holder|claimer|signer|editor|moderator)/';

    /** Columns NAMES finds that name no user (table.column => why). */
    private const NOT_USERS = [
        'bottle_distribution_runs.eligible_users' => 'a count of users',
        'bottle_distribution_runs.free_users' => 'a count of users',
        'bottle_distribution_runs.premium_users' => 'a count of users',
        'cache_locks.owner' => "a lock's owner token",
        'community_plans.user_prompt' => 'a text',
        'deletion_ledger.member_class' => "a restore ledger's member: a record's model class",
        'deletion_ledger.member_id' => "a restore ledger's member: a record's id",
        'deletion_ledger.member_table' => "a restore ledger's member: a record's table",
        'entities.email' => "an entity record's address: the record's data, purged with it",
        'entity_contacts.email' => "an entity's contact's address: the entity's data, purged with it",
        'event_plan_nodes.entity_id' => 'a record on the plan (entity_type: a person, a place, an entity...), not an account',
        'event_participants.participant_email' => "a participant's own details, with the event (the participant is a person, entity or other: participant_type)",
        'event_participants.participant_id' => 'a person or entity record (participant_type: person, entity, other), not an account',
        'event_participants.participant_name' => "a participant's own details, with the event",
        'event_participants.participant_phone' => "a participant's own details, with the event",
        'event_participants.participant_type' => 'a kind',
        'event_plans.expected_guests' => 'a count',
        'event_plans.organizer_entity_id' => 'an entity record, not an account',
        'events.organizer' => 'free text (EventsPlugin: nullable|string|max:255, searched with LIKE)',
        'identity_users.email' => "the account's own row: it goes with the account",
        'identity_users.email_verified_at' => "a time, in the account's own row",
        'identity_users.is_system_user' => "a flag of the account's own row",
        'identity_users.pending_email' => "the account's own row: it goes with the account",
        'identity_users.proposed_email' => "the account's own row: it goes with the account",
        'identity_users.remember_token' => "the account's own row: it goes with the account",
        'identity_users.requires_email_verification' => "a flag of the account's own row",
        'identity_users.username' => "the account's own row: it goes with the account",
        'investigation_nodes.entity_id' => 'a record in the investigation (entity_type: a person, a place, an entity...: InvestigationsPlugin), not an account',
        'moderation_queue.content_id' => 'the reported bottle or pen-pal message (ModerationQueueItem: content_type in:bottle,pen_pal_message)',
        'pen_pal_connections.archived_by_user_a' => 'a flag',
        'pen_pal_connections.archived_by_user_b' => 'a flag',
        'pen_pal_connections.user_a_display_name' => "a name beside user_a_id, in a table of bottles' (elsewhere)",
        'pen_pal_connections.user_b_display_name' => "a name beside user_b_id, in a table of bottles' (elsewhere)",
        'pen_pal_messages.deleted_by_recipient' => 'a flag',
        'pen_pal_messages.deleted_by_sender' => 'a flag',
        'person_emails.email_address' => "a person record's address: the person's data, purged with it",
        'person_emails.email_type' => 'a kind',
        'places.email' => "a place record's address: the record's data, purged with it",
        'push_subscriptions.user_agent' => "a browser's name, in the account's own row",
        'reference_materials.author' => "free text: a reference's author",
        'revenuecat_owner_moves.prev_owner_event_id' => "a store event's id",
        'revenuecat_owner_moves.prev_owner_event_ms' => "a store event's time",
        'revenuecat_owner_moves.prev_owner_event_type' => "a store event's kind",
        'revenuecat_subscriptions.owner_event_id' => "a store event's id",
        'revenuecat_subscriptions.owner_event_ms' => "a store event's time",
        'revenuecat_subscriptions.owner_event_type' => "a store event's kind",
        'revenuecat_subscriptions.cancellation_event_id' => "a store event's id",
        'revenuecat_subscriptions.last_event_id' => "a store event's id",
        'revenuecat_subscriptions.lifecycle_event_id' => "a store event's id",
        'revenuecat_subscriptions.product_event_id' => "a store event's id",
        'seat_assignments.guest_email' => "a guest's own details, with the event plan",
        'seat_assignments.guest_name' => "a guest's own details, with the event plan",
        'sessions.user_agent' => "a browser's name",
        // C-GDPR round 3 (REVIEW-GDPR LOW-5): until then "an integer ... cannot hold" a record_id, which on SQLite it can
        'sessions.user_id' => "Laravel's database sessions (SESSION_DRIVER's default): the session guard's user, an unsigned integer "
            .'(core migration 0001_01_01_0001), which on MySQL cannot hold a record_id and on SQLite would keep one as text; '
            .'sessions start on the web routes only (routes/web.php: the app shell), which sign nobody in (sign-in is by token, on the api routes)',
        'stripe_subscriptions.last_event_id' => "a store event's id",
        'stripe_subscriptions.stripe_customer_id' => "Stripe's customer id, in a row of iap's (elsewhere, by user_id)",
        'bottle_transactions.reference_id' => "what a transaction is for (BottleTransaction::reference(), a morph), in a row of bottles' purged by its user_id (elsewhere)",
        'user_bottle_preferences.blocked_bottle_types' => 'a list of kinds',
        'youtube_channels.subscriber_count' => 'a count',
    ];

    /** Columns decided by code outside archive.gdpr (table.column => where, and how). */
    private const IN_CODE = [
        'entity_relationships.source_id' => "a link's end (ArchiveService::LINKS): it goes with the record it names, the account's with the account (gdprPurgeLinks())",
        'entity_relationships.target_id' => "a link's end (ArchiveService::LINKS): it goes with the record it names, the account's with the account (gdprPurgeLinks())",
        'password_reset_tokens.email' => "the account's reset tokens, by its address: identity's gdpr:purge --delete-user deletes them before the account",
        'record_shares.shareable_id' => "a link's end (ArchiveService::LINKS): it goes with the record it names, the account's with the account (gdprPurgeLinks())",
    ];

    /** @return array<string, string> table.column => how a user's purge decides it, or '' */
    private static function decisions(): array
    {
        $decided = [];
        foreach (array_keys((array) config('archive.tables')) as $table) {
            $decided["{$table}.created_by"] = 'configured';
        }
        foreach ((array) config('archive.gdpr.user_rows') as $table => $columns) {
            foreach ((array) $columns as $column) {
                $decided["{$table}.{$column}"] = 'user_rows';
            }
        }
        foreach ((array) config('archive.gdpr.user_refs') as $table => $columns) {
            foreach ((array) $columns as $column => $companions) {
                $decided["{$table}.{$column}"] = 'user_refs';
                foreach ((array) $companions as $companion) {
                    $decided["{$table}.{$companion}"] = 'user_refs';
                }
            }
        }
        foreach ((array) config('archive.gdpr.elsewhere') as $group) {
            foreach ((array) ($group['tables'] ?? []) as $table => $columns) {
                foreach ((array) $columns as $column) {
                    $decided["{$table}.{$column}"] = 'elsewhere';
                }
            }
        }
        foreach ((array) config('archive.gdpr.user_rows_of_type') as $table => $byColumn) {
            foreach ((array) $byColumn as $column => $types) {
                $decided["{$table}.{$column}"] = 'user_rows_of_type';
                foreach (array_keys((array) $types) as $typeColumn) {
                    $decided["{$table}.{$typeColumn}"] = 'user_rows_of_type';
                }
            }
        }
        foreach ((array) config('archive.tables.identity_users.purge_with') as $table => $columns) {
            foreach ((array) $columns as $column) {
                $decided["{$table}.{$column}"] = 'account';
            }
        }
        foreach (array_keys(self::IN_CODE) as $column) {
            $decided[$column] = 'in code';
        }
        foreach (array_keys(self::NOT_USERS) as $column) {
            $decided[$column] = 'not a user';
        }

        return $decided;
    }

    #[Test]
    public function test_every_column_that_may_name_a_user_is_decided(): void
    {
        $toUsers = [];
        foreach (self::catalogueForeignKeys() as $key) {
            if ($key['foreign_table'] === 'identity_users' && count($key['columns']) === 1) {
                $toUsers["{$key['table']}.{$key['columns'][0]}"] = true;
            }
        }
        $decided = self::decisions();
        $all = [];
        foreach (self::catalogueColumns() as $c) {
            $all["{$c['table']}.{$c['column']}"] = true;
        }
        $undecided = [];
        $audit = [];
        $seen = 0;
        $paired = 0;
        foreach (self::catalogueColumns() as $c) {
            $live = preg_replace('/_archive$/', '', $c['table']);
            $name = "{$live}.{$c['column']}";
            // an id beside its type, a scope id beside its scope, an e-mail address (C-GDPR round 3)
            $pair = preg_match('/^(.+)_id$/', $c['column'], $m) === 1
                && (isset($all["{$c['table']}.{$m[1]}_type"]) || ($m[1] === 'scope' && isset($all["{$c['table']}.scope"])));
            $email = str_contains($c['column'], 'email');
            if (preg_match(self::NAMES, $c['column']) !== 1 && ! isset($toUsers["{$c['table']}.{$c['column']}"]) && ! $pair && ! $email) {
                continue;
            }
            $paired += $pair || $email ? 1 : 0;
            $seen++;
            if (in_array($c['column'], ['updated_by', 'deleted_by', 'archived_by'], true)) {
                if (preg_match('/char|text|uuid/', $c['type']) !== 1) {
                    $audit[] = "{$c['table']}.{$c['column']} ({$c['type']})";
                }

                continue;
            }
            if (! isset($decided[$name])) {
                $undecided[] = "{$c['table']}.{$c['column']}";
            }
        }

        $this->assertSame([], $undecided, 'columns that may name a user, decided by no purge rule (archive.gdpr, or NOT_USERS with a reason)');
        $this->assertSame([], $audit, 'audit columns a user id cannot be matched in');
        $this->assertGreaterThan(400, $seen, "the schema's columns were read");
        $this->assertGreaterThan(30, $paired, 'ids beside a type or scope, and e-mail columns, were looked at');
    }

    #[Test]
    public function test_every_column_the_decisions_name_is_on_the_schema(): void
    {
        $columns = [];
        foreach (self::catalogueColumns() as $c) {
            $columns["{$c['table']}.{$c['column']}"] = $c['nullable'];
        }
        $missing = [];
        foreach (self::decisions() as $name => $kind) {
            if (! array_key_exists($name, $columns) && $kind !== 'configured') {
                $missing[] = $name;
            }
        }
        $notNullCompanions = [];
        $notInArchive = [];
        foreach ((array) config('archive.gdpr.user_refs') as $table => $refs) {
            foreach ((array) $refs as $column => $companions) {
                foreach ((array) $companions as $companion) {
                    if (($columns["{$table}.{$companion}"] ?? true) === false) {
                        $notNullCompanions[] = "{$table}.{$companion}";
                    }
                }
                // the archive copy is emptied with the same update: it must have the column and its companions
                foreach ([$column, ...(array) $companions] as $name) {
                    if (array_key_exists("{$table}_archive.record_id", $columns) || array_key_exists("{$table}_archive.original_record_id", $columns)) {
                        if (! array_key_exists("{$table}_archive.{$name}", $columns)) {
                            $notInArchive[] = "{$table}_archive.{$name}";
                        }
                    }
                }
            }
        }

        $this->assertSame([], $missing, 'decided columns the schema does not have');
        $this->assertSame([], $notNullCompanions, 'companions are emptied: they must take NULL');
        // a type column is matched with the same delete in the archive, and a kept flag must be the table's (round 3)
        foreach ((array) config('archive.gdpr.user_rows_of_type') as $table => $byColumn) {
            foreach ((array) $byColumn as $column => $types) {
                foreach ([$column, ...array_keys((array) $types)] as $name) {
                    if (array_key_exists("{$table}_archive.original_record_id", $columns) && ! array_key_exists("{$table}_archive.{$name}", $columns)) {
                        $notInArchive[] = "{$table}_archive.{$name}";
                    }
                }
            }
        }
        $flags = [];
        foreach ((array) config('archive.tables') as $table => $entry) {
            foreach (is_array($entry) && is_array($entry['kept'] ?? null) ? $entry['kept'] : [] as $flag) {
                if (! array_key_exists("{$table}.{$flag}", $columns)) {
                    $flags[] = "{$table}.{$flag}";
                }
            }
        }

        $this->assertSame([], $notInArchive, 'user_refs and user_rows_of_type columns an archive table lacks');
        $this->assertSame([], $flags, 'kept flags the table lacks');
        foreach ((array) config('archive.gdpr.elsewhere') as $group) {
            $this->assertNotSame('', trim((string) ($group['reason'] ?? '')), 'every table left to another purge says which, and why');
        }
    }

    /**
     * BACKLOG 4 (C-GDPR round 1): a table whose purge is refused (archive.tables.<table>.refuse_purge) must not be
     * one a user's purge deletes from: gdprPurgeByUser() takes every archive.tables entry with created_by.
     */
    #[Test]
    public function test_no_table_that_refuses_a_purge_is_purged_by_its_creator(): void
    {
        $refusing = [];
        foreach ((array) config('archive.tables') as $table => $entry) {
            if (is_array($entry) && isset($entry['refuse_purge'])) {
                $refusing[] = $table;
            }
        }
        $byCreator = [];
        foreach (self::catalogueColumns() as $c) {
            if ($c['column'] === 'created_by' && in_array($c['table'], $refusing, true)) {
                $byCreator[] = $c['table'];
            }
        }

        $this->assertNotSame([], $refusing, 'identity_partitions refuses its purge');
        $this->assertSame([], $byCreator);
    }
}
