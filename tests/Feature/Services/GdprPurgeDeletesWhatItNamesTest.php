<?php

namespace NewSolari\Core\Tests\Feature\Services;

require_once __DIR__.'/../../Support/CapturesLogs.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Core\Events\RecordsPurging;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Services\GdprPurgeResult;
use NewSolari\Core\Tests\Support\CapturesLogs;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What ArchiveService's GDPR purges delete, count, announce and log (gdprPurge(), gdprPurgeByUser(),
 * gdprPurgeCascade(); W8A CORE-MUT, 2026-12-21: they became method-restricted security mutation targets,
 * BACKLOG "LOW, follow-up (REVIEW-SCORE view 1"):
 *
 * - a record's purge: RecordsPurging(table, 'record_id', id) first, then each configured child table
 *   (archive.tables.<table>.cascade) - the child archive's copies of the children, the archived children
 *   of an archived record (a child archive that has the parent's key column), the children - then the
 *   record's archive copies and the record; its deletion-ledger entries and those it took are forgotten;
 *   a child table that is missing, or has no column naming the parent (a foreign key to it, or <parent
 *   singular>_id: columnsNaming(), since W8A CORE-GDPR 2026-12-21), is skipped;
 * - the parent key column (getParentForeignKey(); since REVIEW-COREMUT MEDIUM-2, 2026-12-21): a parent in
 *   'ies' gives <stem>y_id (entities: entity_id), one in a plural 's' drops it, one without keeps its name;
 * - a user's purge: every enabled table that is on the database with a created_by column, the highest
 *   archive priority first, each announced (RecordsPurging(table, 'created_by', user)), the children of
 *   each of the user's records (whoever made them), then the user's archive copies and rows; the counts
 *   are summed over the tables; an entry naming neither `enabled` nor `priority` is enabled, at 99
 *   (configuredTables());
 * - each logs its audit line (archive.gdpr.audit_log, on by default) with the counts, answers what it
 *   deleted, does nothing while archive.gdpr.enabled is false (on by default), and on a failure rolls
 *   back, logs the error and answers it with no counts.
 *
 * On a SQLite file database of its own (SqliteWriteWindow, no migrations but the deletion ledger's), so
 * the tables are made freely and it runs the same in the SQLite and the MySQL suite: on SQLite in both.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class GdprPurgeDeletesWhatItNamesTest extends TestCase
{
    use CapturesLogs;

    /** @var list<array{string, string, string}> the RecordsPurging events: [table, column, value] */
    private array $purging = [];

    protected function setUp(): void
    {
        parent::setUp();
        // the deletion ledger's own migration only (core's root: src/Entity/DeletionLedger.php, three up)
        $core = dirname((string) (new \ReflectionClass(DeletionLedger::class))->getFileName(), 3);
        $this->openSqliteWindow('gd', migrate: [$core.'/database/migrations/2026_12_06_000700_create_deletion_ledger_table.php']);
        $this->captureLogs();
        Event::listen(RecordsPurging::class, function (RecordsPurging $event): void {
            $this->purging[] = [$event->table, $event->column, $event->value];
        });
        config([
            'archive.gdpr' => ['enabled' => true, 'audit_log' => true],
            'archive.logging.channel' => 'null',
            'archive.tables' => [
                // in this order: the user's purge takes the higher priority first (gd_tasks)
                'gd_projects' => ['priority' => 2, 'enabled' => true, 'cascade' => ['gd_tasks', 'gd_files', 'gd_comments', 'gd_unkeyed', 'gd_missing']],
                'gd_tasks' => ['priority' => 3, 'enabled' => true, 'cascade' => []],
                'gd_off' => ['priority' => 5, 'enabled' => false, 'cascade' => []],
            ],
        ]);
        $this->world();
    }

    private function world(): void
    {
        $schema = Schema::connection('gd_a');
        foreach (['gd_projects', 'gd_tasks', 'gd_files', 'gd_comments', 'gd_off'] as $name) {
            $schema->create($name, function (Blueprint $table) use ($name): void {
                $table->string('record_id')->primary();
                if ($name !== 'gd_projects' && $name !== 'gd_off') {
                    $table->string('gd_project_id')->nullable();
                }
                $table->string('created_by')->nullable();
            });
        }
        $schema->create('gd_unkeyed', function (Blueprint $table): void { // a child table without gd_project_id
            $table->string('record_id')->primary();
            $table->string('created_by')->nullable();
        });
        foreach (['gd_projects_archive', 'gd_tasks_archive', 'gd_files_archive'] as $name) { // gd_comments has none
            $schema->create($name, function (Blueprint $table) use ($name): void {
                $table->increments('id');
                $table->string('original_record_id');
                if ($name === 'gd_tasks_archive') { // gd_files_archive has no parent key column
                    $table->string('gd_project_id')->nullable();
                }
                $table->string('created_by')->nullable();
            });
        }
        $db = DB::connection('gd_a');
        $db->table('gd_projects')->insert([['record_id' => 'p1', 'created_by' => 'u1'], ['record_id' => 'p2', 'created_by' => 'u2']]);
        $db->table('gd_projects_archive')->insert([
            ['original_record_id' => 'p1', 'created_by' => 'u1'], ['original_record_id' => 'p2', 'created_by' => 'u2'],
            ['original_record_id' => 'p3', 'created_by' => 'u1'],
        ]);
        $db->table('gd_tasks')->insert([
            ['record_id' => 't1', 'gd_project_id' => 'p1', 'created_by' => 'u2'], ['record_id' => 't2', 'gd_project_id' => 'p1', 'created_by' => 'u1'],
            ['record_id' => 't9', 'gd_project_id' => 'p2', 'created_by' => 'u1'],
        ]);
        $db->table('gd_tasks_archive')->insert([
            ['original_record_id' => 't1', 'gd_project_id' => 'p1', 'created_by' => 'u2'],
            ['original_record_id' => 't5', 'gd_project_id' => 'p1', 'created_by' => 'u1'], // an archived child of p1
            ['original_record_id' => 't9', 'gd_project_id' => 'p2', 'created_by' => 'u1'],
        ]);
        $db->table('gd_files')->insert([['record_id' => 'f1', 'gd_project_id' => 'p1', 'created_by' => 'u2'], ['record_id' => 'f9', 'gd_project_id' => 'p2', 'created_by' => 'u2']]);
        $db->table('gd_files_archive')->insert([['original_record_id' => 'f1', 'created_by' => 'u2'], ['original_record_id' => 'f8', 'created_by' => 'u2']]);
        $db->table('gd_comments')->insert([['record_id' => 'c1', 'gd_project_id' => 'p1', 'created_by' => 'u2'], ['record_id' => 'c9', 'gd_project_id' => 'p2', 'created_by' => 'u2']]);
        $db->table('gd_unkeyed')->insert(['record_id' => 'k1', 'created_by' => 'u1']);
        $db->table('gd_off')->insert(['record_id' => 'o1', 'created_by' => 'u1']);
        $db->table('deletion_ledger')->insert([
            ['batch_id' => 'b1', 'member_table' => 'gd_projects', 'member_id' => 'p1', 'member_class' => 'X', 'taken_by_table' => null, 'taken_by_id' => null, 'created_at' => now()],
            ['batch_id' => 'b1', 'member_table' => 'gd_tasks', 'member_id' => 't1', 'member_class' => 'X', 'taken_by_table' => 'gd_projects', 'taken_by_id' => 'p1', 'created_at' => now()],
            ['batch_id' => 'b2', 'member_table' => 'gd_projects', 'member_id' => 'p2', 'member_class' => 'X', 'taken_by_table' => null, 'taken_by_id' => null, 'created_at' => now()],
        ]);
    }

    /** @return array<string, list<string>> every table's ids (record_id, or original_record_id in an archive) */
    private function left(): array
    {
        $db = DB::connection('gd_a');
        $out = [];
        foreach (['gd_projects', 'gd_tasks', 'gd_files', 'gd_comments', 'gd_unkeyed', 'gd_off'] as $name) {
            $out[$name] = $db->table($name)->orderBy('record_id')->pluck('record_id')->all();
        }
        foreach (['gd_projects_archive', 'gd_tasks_archive', 'gd_files_archive'] as $name) {
            $out[$name] = $db->table($name)->orderBy('original_record_id')->pluck('original_record_id')->all();
        }
        $out['deletion_ledger'] = $db->table('deletion_ledger')->orderBy('id')->pluck('member_id')->all();

        return $out;
    }

    /** @return array<string, list<string>> left() with $changes applied */
    private function leftAfter(array $changes): array
    {
        return array_merge([
            'gd_projects' => ['p1', 'p2'], 'gd_tasks' => ['t1', 't2', 't9'], 'gd_files' => ['f1', 'f9'],
            'gd_comments' => ['c1', 'c9'], 'gd_unkeyed' => ['k1'], 'gd_off' => ['o1'],
            'gd_projects_archive' => ['p1', 'p2', 'p3'], 'gd_tasks_archive' => ['t1', 't5', 't9'], 'gd_files_archive' => ['f1', 'f8'],
            'deletion_ledger' => ['p1', 't1', 'p2'],
        ], $changes);
    }

    /** A table of the window's database: record_id (its key), the given key columns and created_by. */
    private function table(string $name, string ...$keys): void
    {
        Schema::connection('gd_a')->create($name, function (Blueprint $table) use ($keys): void {
            $table->string('record_id')->primary();
            foreach ($keys as $key) {
                $table->string($key)->nullable();
            }
            $table->string('created_by')->nullable();
        });
    }

    /** @return list<string> a table's record ids, in order */
    private function ids(string $table): array
    {
        return DB::connection('gd_a')->table($table)->orderBy('record_id')->pluck('record_id')->all();
    }

    /** @return array{bool, int, int, int, string} */
    private static function answer(GdprPurgeResult $result): array
    {
        return [$result->success, $result->mainDeleted, $result->archiveDeleted, $result->cascadeDeleted, $result->message];
    }

    /** @return array<string, mixed> the one 'info' line logged with $message, without its timestamp */
    private function auditLine(string $message): array
    {
        $contexts = $this->loggedContexts('info', $message);
        $this->assertCount(1, $contexts, "one audit line '{$message}'");
        $this->assertIsString($contexts[0]['timestamp'] ?? null);
        unset($contexts[0]['timestamp']);

        return $contexts[0];
    }

    #[Test]
    public function test_a_records_purge_deletes_the_record_its_children_and_their_archive_copies(): void
    {
        $result = app(ArchiveService::class)->gdprPurge('gd_projects', 'p1');

        // children: gd_tasks 1 archive copy (t1) + 1 archived child (t5) + 2 rows; gd_files 1 copy + 1 row;
        // gd_comments (no archive table) 1 row; gd_unkeyed (no gd_project_id) and gd_missing: none
        $this->assertSame([true, 1, 1, 7, 'GDPR purge completed successfully'], self::answer($result));
        $this->assertSame($this->leftAfter([
            'gd_projects' => ['p2'], 'gd_tasks' => ['t9'], 'gd_files' => ['f9'], 'gd_comments' => ['c9'],
            'gd_projects_archive' => ['p2', 'p3'], 'gd_tasks_archive' => ['t9'], 'gd_files_archive' => ['f8'],
            'deletion_ledger' => ['p2'], // its own entry and the one it took are forgotten
        ]), $this->left());
        $this->assertSame([['gd_projects', 'record_id', 'p1']], $this->purging);
        $this->assertSame(['operation' => 'gdpr_purge', 'table' => 'gd_projects', 'record_id' => 'p1', 'main_deleted' => 1,
            'archive_deleted' => 1, 'cascade_deleted' => 7], $this->auditLine('GDPR purge completed'));
    }

    #[Test]
    public function test_a_records_purge_of_a_table_without_configuration_or_archive_deletes_the_record_alone(): void
    {
        $result = app(ArchiveService::class)->gdprPurge('gd_comments', 'c1');

        $this->assertSame([true, 1, 0, 0, 'GDPR purge completed successfully'], self::answer($result));
        $this->assertSame($this->leftAfter(['gd_comments' => ['c9']]), $this->left());
        $this->assertSame([['gd_comments', 'record_id', 'c1']], $this->purging);
    }

    /**
     * A child table without the parent's key column is skipped, not queried: SQLite reads a double-quoted
     * name that is no column as a string literal, so `where "gd_project_id" = ?` on gd_unkeyed would match
     * every row for a record whose id is 'gd_project_id' (and MySQL refuses the unknown column).
     */
    #[Test]
    public function test_a_child_table_without_the_parent_key_is_skipped_whatever_the_records_id(): void
    {
        DB::connection('gd_a')->table('gd_projects')->insert(['record_id' => 'gd_project_id', 'created_by' => 'u3']);

        $result = app(ArchiveService::class)->gdprPurge('gd_projects', 'gd_project_id');

        $this->assertSame([true, 1, 0, 0, 'GDPR purge completed successfully'], self::answer($result));
        $this->assertSame($this->leftAfter([]), $this->left());
    }

    /**
     * A parent table in 'ies' names its children by its singular in 'y' and _id (getParentForeignKey():
     * archive.tables.entities cascades to entity_addresses and entity_contacts, whose key is entity_id): the
     * children go with the record, and a child table keyed by another spelling of the parent (gd_entitie_id:
     * the name with its trailing s trimmed, the plural branch's) keeps its rows. Under any other key the
     * children stayed while the purge answered success (REVIEW-COREMUT MEDIUM-2, 2026-12-21).
     */
    #[Test]
    public function test_the_children_of_a_parent_table_in_ies_are_found_by_its_singular_in_y(): void
    {
        config(['archive.tables.gd_entities' => ['priority' => 2, 'enabled' => true,
            'cascade' => ['gd_entity_addresses', 'gd_entity_contacts', 'gd_entity_misnamed']]]);
        $this->table('gd_entities');
        $this->table('gd_entity_addresses', 'gd_entity_id');
        $this->table('gd_entity_contacts', 'gd_entity_id');
        $this->table('gd_entity_misnamed', 'gd_entitie_id');
        $db = DB::connection('gd_a');
        $db->table('gd_entities')->insert([['record_id' => 'e1', 'created_by' => 'u1'], ['record_id' => 'e2', 'created_by' => 'u1']]);
        $db->table('gd_entity_addresses')->insert([
            ['record_id' => 'a1', 'gd_entity_id' => 'e1', 'created_by' => 'u2'], ['record_id' => 'a2', 'gd_entity_id' => 'e1', 'created_by' => 'u2'],
            ['record_id' => 'a9', 'gd_entity_id' => 'e2', 'created_by' => 'u2'],
        ]);
        $db->table('gd_entity_contacts')->insert([
            ['record_id' => 'k1', 'gd_entity_id' => 'e1', 'created_by' => 'u2'], ['record_id' => 'k9', 'gd_entity_id' => 'e2', 'created_by' => 'u2'],
        ]);
        $db->table('gd_entity_misnamed')->insert(['record_id' => 'm1', 'gd_entitie_id' => 'e1', 'created_by' => 'u2']);

        $result = app(ArchiveService::class)->gdprPurge('gd_entities', 'e1');

        // e1's two addresses and its contact
        $this->assertSame([true, 1, 0, 3, 'GDPR purge completed successfully'], self::answer($result));
        $this->assertSame([['e2'], ['a9'], ['k9'], ['m1']],
            array_map($this->ids(...), ['gd_entities', 'gd_entity_addresses', 'gd_entity_contacts', 'gd_entity_misnamed']));
    }

    /**
     * The other spellings: a parent in a plural 's' drops it (gd_projects: gd_project_id, the purges above),
     * and a parent with no trailing 's' is kept whole (gd_staff: gd_staff_id).
     */
    #[Test]
    public function test_the_children_of_a_parent_table_without_a_trailing_s_are_found_by_its_whole_name(): void
    {
        config(['archive.tables.gd_staff' => ['priority' => 2, 'enabled' => true, 'cascade' => ['gd_staff_shifts']]]);
        $this->table('gd_staff');
        $this->table('gd_staff_shifts', 'gd_staff_id');
        $db = DB::connection('gd_a');
        $db->table('gd_staff')->insert([['record_id' => 's1', 'created_by' => 'u1'], ['record_id' => 's2', 'created_by' => 'u1']]);
        $db->table('gd_staff_shifts')->insert([
            ['record_id' => 'h1', 'gd_staff_id' => 's1', 'created_by' => 'u2'], ['record_id' => 'h2', 'gd_staff_id' => 's1', 'created_by' => 'u2'],
            ['record_id' => 'h9', 'gd_staff_id' => 's2', 'created_by' => 'u2'],
        ]);

        $result = app(ArchiveService::class)->gdprPurge('gd_staff', 's1');

        $this->assertSame([true, 1, 0, 2, 'GDPR purge completed successfully'], self::answer($result));
        $this->assertSame([['s2'], ['h9']], array_map($this->ids(...), ['gd_staff', 'gd_staff_shifts']));
    }

    /**
     * A parent's singular is the English one (Str::singular; C-GDPR, 2026-12-22, BACKLOG "LOW, latent (W8A
     * CORE-GDPR"): gd_boxes names its children by gd_box_id, gd_people by gd_person_id. Until then every
     * trailing s was trimmed (gd_boxe_id, gd_people_id), so such children stayed while the purge answered
     * success, unless a foreign key named them.
     */
    #[Test]
    public function test_the_children_of_a_parent_table_are_found_by_its_english_singular(): void
    {
        config(['archive.tables.gd_boxes' => ['priority' => 2, 'enabled' => true, 'cascade' => ['gd_box_labels']],
            'archive.tables.gd_people' => ['priority' => 2, 'enabled' => true, 'cascade' => ['gd_person_notes']]]);
        $this->table('gd_boxes');
        $this->table('gd_box_labels', 'gd_box_id');
        $this->table('gd_people');
        $this->table('gd_person_notes', 'gd_person_id');
        $db = DB::connection('gd_a');
        $db->table('gd_boxes')->insert(['record_id' => 'b1', 'created_by' => 'u1']);
        $db->table('gd_box_labels')->insert([['record_id' => 'l1', 'gd_box_id' => 'b1', 'created_by' => 'u2'], ['record_id' => 'l9', 'gd_box_id' => 'b9', 'created_by' => 'u2']]);
        $db->table('gd_people')->insert(['record_id' => 'p1', 'created_by' => 'u1']);
        $db->table('gd_person_notes')->insert([['record_id' => 'q1', 'gd_person_id' => 'p1', 'created_by' => 'u2'], ['record_id' => 'q9', 'gd_person_id' => 'p9', 'created_by' => 'u2']]);

        $answers = [self::answer(app(ArchiveService::class)->gdprPurge('gd_boxes', 'b1')), self::answer(app(ArchiveService::class)->gdprPurge('gd_people', 'p1'))];

        $this->assertSame([[true, 1, 0, 1, 'GDPR purge completed successfully'], [true, 1, 0, 1, 'GDPR purge completed successfully']], $answers);
        $this->assertSame([['l9'], ['q9']], array_map($this->ids(...), ['gd_box_labels', 'gd_person_notes']));
    }

    /**
     * A child is found by its foreign keys to the record's id too, whatever their name (columnsNaming(); since
     * W8A CORE-GDPR, 2026-12-21: people's details name a person by person_id, which the naming rule spells
     * people_id), and by no other key: a key to another column of the parent (gd_books.shelf_code, to
     * gd_shelves.code) is not followed, even with a value that is a record's id. (Such a book does depend on
     * its shelf - its key would refuse the purge of a shelf whose code it holds - but not by the record's
     * id, which is all the purge deletes by; GdprCascadesFindTheirChildrenTest reports any such key to a
     * configured table: REVIEW-CORE2 NIT-1. The suite's real tables: GdprPurgeFindsChildrenByTheirForeignKeysTest,
     * GdprCascadesFindTheirChildrenTest.)
     */
    #[Test]
    public function test_a_child_is_found_by_its_foreign_keys_to_the_records_id_and_by_no_other_key(): void
    {
        config(['archive.tables.gd_shelves' => ['priority' => 2, 'enabled' => true, 'cascade' => ['gd_books']]]);
        $schema = Schema::connection('gd_a');
        $schema->create('gd_shelves', function (Blueprint $table): void {
            $table->string('record_id')->primary();
            $table->string('code')->unique();
        });
        $schema->create('gd_books', function (Blueprint $table): void {
            $table->string('record_id')->primary();
            $table->string('holder_id')->nullable();
            $table->string('shelf_code')->nullable();
            $table->foreign('holder_id')->references('record_id')->on('gd_shelves');
            $table->foreign('shelf_code')->references('code')->on('gd_shelves');
        });
        $db = DB::connection('gd_a');
        $db->table('gd_shelves')->insert([['record_id' => 's1', 'code' => 'c1'], ['record_id' => 's2', 'code' => 's1']]);
        $db->table('gd_books')->insert([
            ['record_id' => 'b1', 'holder_id' => 's1', 'shelf_code' => null],
            ['record_id' => 'b2', 'holder_id' => null, 'shelf_code' => 's1'], // s2's, by its code
            ['record_id' => 'b9', 'holder_id' => 's2', 'shelf_code' => null],
        ]);

        $result = app(ArchiveService::class)->gdprPurge('gd_shelves', 's1');

        $this->assertSame([true, 1, 0, 1, 'GDPR purge completed successfully'], self::answer($result));
        $this->assertSame([['s2'], ['b2', 'b9']], array_map($this->ids(...), ['gd_shelves', 'gd_books']));
    }

    /** (Which table the purge's write lock names is GdprPurgeLocksThePurgedTableTest's.) */
    #[Test]
    public function test_a_users_purge_takes_the_higher_priority_first_and_sums_its_counts(): void
    {
        $result = app(ArchiveService::class)->gdprPurgeByUser('u1');

        // gd_tasks first (priority 3): archive t5, t9 + rows t2, t9; then gd_projects: p1's children (t1: its
        // copy + row; f1: its copy + row; c1) = 5, archive p1, p3 + row p1. gd_off is disabled.
        $this->assertSame([true, 3, 4, 5, 'GDPR purge by user completed successfully'], self::answer($result));
        $this->assertSame([['gd_tasks', 'created_by', 'u1'], ['gd_projects', 'created_by', 'u1']], $this->purging);
        $this->assertSame($this->leftAfter([
            'gd_projects' => ['p2'], 'gd_tasks' => [], 'gd_files' => ['f9'], 'gd_comments' => ['c9'],
            'gd_projects_archive' => ['p2'], 'gd_tasks_archive' => [], 'gd_files_archive' => ['f8'],
        ]), $this->left());
        $this->assertSame(['operation' => 'gdpr_purge_by_user', 'user_id' => 'u1', 'main_deleted' => 3, 'archive_deleted' => 4],
            $this->auditLine('GDPR purge by user completed'));
    }

    #[Test]
    public function test_a_users_purge_purges_the_children_of_each_of_the_users_records(): void
    {
        DB::connection('gd_a')->table('gd_projects')->insert(['record_id' => 'p4', 'created_by' => 'u1']);
        DB::connection('gd_a')->table('gd_comments')->insert(['record_id' => 'c4', 'gd_project_id' => 'p4', 'created_by' => 'u2']);

        $result = app(ArchiveService::class)->gdprPurgeByUser('u1');

        // p1's children as above (5) and p4's comment (1)
        $this->assertSame([true, 4, 4, 6], array_slice(self::answer($result), 0, 4));
        $this->assertSame(['c9'], $this->left()['gd_comments']);
    }

    /**
     * archive.tables' defaults (configuredTables()): an entry that names neither `enabled` nor `priority` is
     * enabled, so a user's purge purges it, and goes at priority 99: after a table at 100, before one at 98
     * (REVIEW-COREMUT MEDIUM-2, 2026-12-21).
     */
    #[Test]
    public function test_a_configured_table_without_enabled_or_priority_is_purged_at_priority_99(): void
    {
        config(['archive.tables' => [
            'gd_low' => ['priority' => 98, 'enabled' => true],
            'gd_plain' => ['cascade' => []],
            'gd_high' => ['priority' => 100, 'enabled' => true],
        ]]);
        foreach (['gd_low', 'gd_plain', 'gd_high'] as $name) {
            $this->table($name);
            DB::connection('gd_a')->table($name)->insert([['record_id' => "{$name}_1", 'created_by' => 'u1'], ['record_id' => "{$name}_2", 'created_by' => 'u2']]);
        }

        $result = app(ArchiveService::class)->gdprPurgeByUser('u1');

        $this->assertSame([true, 3, 0, 0, 'GDPR purge by user completed successfully'], self::answer($result));
        $this->assertSame([['gd_high', 'created_by', 'u1'], ['gd_plain', 'created_by', 'u1'], ['gd_low', 'created_by', 'u1']], $this->purging);
        $this->assertSame([['gd_low_2'], ['gd_plain_2'], ['gd_high_2']], array_map($this->ids(...), ['gd_low', 'gd_plain', 'gd_high']));
    }

    #[Test]
    public function test_the_purges_are_on_and_audited_by_default(): void
    {
        config(['archive.gdpr' => []]);

        $record = app(ArchiveService::class)->gdprPurge('gd_comments', 'c1');
        $user = app(ArchiveService::class)->gdprPurgeByUser('u2');

        $this->assertSame([true, 1, 0, 0, 'GDPR purge completed successfully'], self::answer($record));
        $this->assertTrue($user->success, $user->message);
        $this->assertSame('gd_comments', $this->auditLine('GDPR purge completed')['table']);
        $this->assertSame('u2', $this->auditLine('GDPR purge by user completed')['user_id']);
    }

    #[Test]
    public function test_without_the_audit_log_nothing_is_logged(): void
    {
        config(['archive.gdpr.audit_log' => false]);

        $record = app(ArchiveService::class)->gdprPurge('gd_comments', 'c1');
        $user = app(ArchiveService::class)->gdprPurgeByUser('u2');

        $this->assertSame([true, true], [$record->success, $user->success]);
        $this->assertSame([], $this->loggedContexts('info', 'GDPR purge completed'));
        $this->assertSame([], $this->loggedContexts('info', 'GDPR purge by user completed'));
    }

    #[Test]
    public function test_while_disabled_the_purges_delete_nothing(): void
    {
        config(['archive.gdpr.enabled' => false]);

        $record = app(ArchiveService::class)->gdprPurge('gd_projects', 'p1');
        $user = app(ArchiveService::class)->gdprPurgeByUser('u1');

        $this->assertSame([false, 0, 0, 0, 'GDPR purge is disabled'], self::answer($record));
        $this->assertSame([false, 0, 0, 0, 'GDPR purge is disabled'], self::answer($user));
        $this->assertSame($this->leftAfter([]), $this->left());
        $this->assertSame([], $this->purging);
    }

    #[Test]
    public function test_a_failed_records_purge_rolls_back_and_logs_the_error(): void
    {
        Event::listen(RecordsPurging::class, static function (): void {
            throw new \RuntimeException('the stored bytes stay');
        });

        $result = app(ArchiveService::class)->gdprPurge('gd_projects', 'p1');

        $this->assertSame([false, 0, 0, 0, 'GDPR purge failed: the stored bytes stay'], self::answer($result));
        $this->assertSame($this->leftAfter([]), $this->left());
        $this->assertSame([['table' => 'gd_projects', 'record_id' => 'p1', 'error' => 'the stored bytes stay']],
            $this->loggedContexts('error', 'GDPR purge failed'));
        $this->assertSame([], $this->loggedContexts('info', 'GDPR purge completed'));
    }

    #[Test]
    public function test_a_failed_users_purge_rolls_back_every_table_and_logs_the_error(): void
    {
        Event::listen(RecordsPurging::class, static function (RecordsPurging $event): void {
            if ($event->table === 'gd_projects') { // the second table: gd_tasks' rows are deleted by then
                throw new \RuntimeException('the stored bytes stay');
            }
        });

        $result = app(ArchiveService::class)->gdprPurgeByUser('u1');

        $this->assertSame([false, 0, 0, 0, 'GDPR purge failed: the stored bytes stay'], self::answer($result));
        $this->assertSame($this->leftAfter([]), $this->left());
        $this->assertSame([['user_id' => 'u1', 'error' => 'the stored bytes stay']],
            $this->loggedContexts('error', 'GDPR purge by user failed'));
        $this->assertSame([], $this->loggedContexts('info', 'GDPR purge by user completed'));
    }
}
