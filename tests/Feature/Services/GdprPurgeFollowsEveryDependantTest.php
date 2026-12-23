<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Services\GdprPurgeResult;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** A record of gn_plans for the links' morph types (the morph map names it gn_plan and gn_plans). */
class GnPlan extends Model
{
    protected $table = 'gn_plans';
}

/** A record of gn_seats, in no morph map: its links store this class's name. */
class GnSeat extends Model
{
    protected $table = 'gn_seats';
}

/**
 * Everything a GDPR purge deletes before the record, on made-up tables of a SQLite window database (so it
 * runs the same in the SQLite and the MySQL suite), C-GDPR (batch C, 2026-12-22):
 *
 * - nested cascades (BACKLOG "MEDIUM (REVIEW-CORE2 MEDIUM-1"): each child's own cascade, recursively, over
 *   live and archived rows (an archived child of a live record, an archived grandchild of an archived child),
 *   a cycle of cascade config ending at a record already on the way down, every row counted. Until then the
 *   purge went one level down and answered success while seat_tables_archive and seat_assignments_archive
 *   kept guests' names, e-mails and diets;
 * - a user's purge from the user's archived records too (MEDIUM-2): until then only from the live ones, so
 *   an archived person's archived addresses stayed;
 * - the links naming a purged record or any row purged with it (W8A CORE-GDPR b): entity_relationships and
 *   record_shares rows (and their archive copies) whose type names the row's table (a morph-map alias, a
 *   registered entity type, a model class) and whose id is the row's; a type of no table is left;
 * - archive.tables' purge-only keys (item 5 of the lane): purge_with (rows that are the record's own,
 *   deleted with it by the columns given, a table without record_id or archive included), unlink (rows of
 *   others that name it: the column is nulled, in their archive copies too), refuse_purge (a table whose
 *   records are never purged: the answer says why, nothing is deleted);
 * - shared_through (the owner, 2026-12-21: "Erasing a rooms creator should anonymize those rooms"): a user's
 *   purge keeps a record another user takes part in (a row of the table named, live or archived, whose
 *   created_by or user_id is someone else), anonymized (its created_by, updated_by and deleted_by that name
 *   the user: null, or the nil UUID where the column is NOT NULL), and deletes only the user's own rows of
 *   its dependants; a record only the user takes part in goes, with everything in it.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class GdprPurgeFollowsEveryDependantTest extends TestCase
{
    /** @var array<string, class-string<Model>> the morph map as the test found it */
    private array $morphMap = [];

    protected function setUp(): void
    {
        parent::setUp();
        $core = dirname((string) (new \ReflectionClass(DeletionLedger::class))->getFileName(), 3);
        $this->openSqliteWindow('gn', migrate: [$core.'/database/migrations/2026_12_06_000700_create_deletion_ledger_table.php']);
        $this->morphMap = Relation::morphMap();
        // gn_guest_m: an alias the registry gives another table (links()), which it names
        Relation::morphMap(['gn_plan' => GnPlan::class, 'gn_plans' => GnPlan::class, 'gn_guest_m' => GnPlan::class]);
        config([
            'archive.gdpr' => ['enabled' => true, 'audit_log' => false],
            'archive.logging.channel' => 'null',
            'archive.tables' => [
                // gn_notes: a cascade table no column of which names a plan (as entity_relationships was of
                // entities'): nothing of it goes
                'gn_plans' => ['priority' => 5, 'cascade' => ['gn_seats', 'gn_notes'], 'purge_with' => ['gn_pivots' => ['plan_ref']],
                    'unlink' => ['gn_forks' => ['forked_from']]],
                'gn_seats' => ['priority' => 5, 'cascade' => ['gn_guests']],
                // a cycle of cascade config: a guest's seats (gn_seats.gn_guest_id)
                'gn_guests' => ['priority' => 5, 'cascade' => ['gn_seats']],
                'gn_rooms' => ['priority' => 3, 'cascade' => ['gn_posts', 'gn_members'], 'shared_through' => ['gn_members']],
                // gn_tags: rows with no user column, which neither make a board shared nor are a user's
                'gn_boards' => ['priority' => 3, 'cascade' => ['gn_runs', 'gn_tags'], 'shared_through' => ['gn_runs', 'gn_tags']],
                'gn_vaults' => ['priority' => 2, 'refuse_purge' => 'a vault is never purged'],
            ],
        ]);
        $this->world();
    }

    protected function tearDown(): void
    {
        Relation::morphMap($this->morphMap, false);
        parent::tearDown();
    }

    /** A table of the window: record_id (unless $keyed is false), the given nullable columns. */
    private function table(string $name, array $columns, bool $keyed = true, bool $archive = false): void
    {
        Schema::connection('gn_a')->create($name, function (Blueprint $table) use ($columns, $keyed, $archive): void {
            if ($archive) {
                $table->increments('archive_id');
                $table->string('original_record_id');
            } elseif ($keyed) {
                $table->string('record_id')->primary();
            }
            foreach ($columns as $column) {
                $table->string($column)->nullable();
            }
        });
    }

    private function world(): void
    {
        foreach (['gn_plans' => [], 'gn_seats' => ['gn_plan_id', 'gn_guest_id'], 'gn_guests' => ['gn_seat_id', 'email'],
            'gn_forks' => ['forked_from'], 'gn_rooms' => ['updated_by'], 'gn_posts' => ['gn_room_id', 'user_id'],
            'gn_members' => ['gn_room_id', 'user_id']] as $name => $columns) {
            $this->table($name, [...$columns, 'created_by']);
            $this->table($name.'_archive', [...$columns, 'created_by'], archive: true);
        }
        $this->table('gn_pivots', ['plan_ref', 'label'], keyed: false);
        // an archive of the pivots without their plan column: none of its rows names a plan, and the pivots
        // have no record_id its copies could be found by
        $this->table('gn_pivots_archive', ['label'], archive: true);
        $this->table('gn_notes', ['label']);
        $this->table('gn_vaults', ['label']);
        // a NOT NULL creator: an anonymized board names the nil UUID
        Schema::connection('gn_a')->create('gn_boards', function (Blueprint $table): void {
            $table->string('record_id')->primary();
            $table->string('created_by');
        });
        $this->table('gn_runs', ['gn_board_id', 'created_by']);
        Schema::connection('gn_a')->create('gn_tags', function (Blueprint $table): void {
            $table->string('record_id')->primary();
            $table->string('gn_board_id')->nullable();
        });
        foreach (['entity_relationships' => ['source_type', 'source_id', 'target_type', 'target_id'], 'record_shares' => ['shareable_type', 'shareable_id']] as $name => $columns) {
            $this->table($name, [...$columns, 'created_by']);
            $this->table($name.'_archive', [...$columns, 'created_by'], archive: true);
        }
        Schema::connection('gn_a')->create('entity_type_registry', function (Blueprint $table): void {
            $table->string('type_key')->primary();
            $table->string('table_name');
        });

        $db = DB::connection('gn_a');
        $db->table('gn_plans')->insert([['record_id' => 'p1', 'created_by' => 'u1'], ['record_id' => 'p2', 'created_by' => 'u2']]);
        $db->table('gn_plans_archive')->insert([['original_record_id' => 'p1', 'created_by' => 'u1'], ['original_record_id' => 'p3', 'created_by' => 'u1']]);
        // p1 -> s1 -> g1 -> s2 -> g2 -> s1 again (the cycle); p2's s7 -> g7
        $db->table('gn_seats')->insert([
            ['record_id' => 's1', 'gn_plan_id' => 'p1', 'gn_guest_id' => 'g2', 'created_by' => 'u2'],
            ['record_id' => 's2', 'gn_plan_id' => null, 'gn_guest_id' => 'g1', 'created_by' => 'u2'],
            ['record_id' => 's7', 'gn_plan_id' => 'p2', 'gn_guest_id' => null, 'created_by' => 'u2'],
        ]);
        $db->table('gn_guests')->insert([
            ['record_id' => 'g1', 'gn_seat_id' => 's1', 'email' => 'g1@example.com', 'created_by' => 'u2'],
            ['record_id' => 'g2', 'gn_seat_id' => 's2', 'email' => 'g2@example.com', 'created_by' => 'u2'],
            ['record_id' => 'g7', 'gn_seat_id' => 's7', 'email' => 'g7@example.com', 'created_by' => 'u2'],
        ]);
        // s1's archive copy; s9 an archived seat of p1; s3 an archived seat of the archived p3
        $db->table('gn_seats_archive')->insert([
            ['original_record_id' => 's1', 'gn_plan_id' => 'p1', 'gn_guest_id' => null, 'created_by' => 'u2'],
            ['original_record_id' => 's9', 'gn_plan_id' => 'p1', 'gn_guest_id' => null, 'created_by' => 'u2'],
            ['original_record_id' => 's3', 'gn_plan_id' => 'p3', 'gn_guest_id' => null, 'created_by' => 'u2'],
        ]);
        // g9 of the archived s9, g8 of the live s1, g3 of the archived s3, g6 of p2's s7
        $db->table('gn_guests_archive')->insert([
            ['original_record_id' => 'g9', 'gn_seat_id' => 's9', 'email' => 'g9@example.com', 'created_by' => 'u2'],
            ['original_record_id' => 'g8', 'gn_seat_id' => 's1', 'email' => 'g8@example.com', 'created_by' => 'u2'],
            ['original_record_id' => 'g3', 'gn_seat_id' => 's3', 'email' => 'g3@example.com', 'created_by' => 'u2'],
            ['original_record_id' => 'g6', 'gn_seat_id' => 's7', 'email' => 'g6@example.com', 'created_by' => 'u2'],
        ]);
        $db->table('gn_pivots')->insert([['plan_ref' => 'p1', 'label' => 'a'], ['plan_ref' => 'p2', 'label' => 'b']]);
        $db->table('gn_forks')->insert([
            ['record_id' => 'f1', 'forked_from' => 'p1', 'created_by' => 'u2'], ['record_id' => 'f2', 'forked_from' => 'p2', 'created_by' => 'u2'],
        ]);
        $db->table('gn_forks_archive')->insert(['original_record_id' => 'f0', 'forked_from' => 'p1', 'created_by' => 'u2']);
        $db->table('gn_vaults')->insert(['record_id' => 'v1', 'label' => 'v']);
        $db->table('gn_notes')->insert(['record_id' => 'n0', 'label' => 'p1']);
        $db->table('gn_pivots_archive')->insert(['original_record_id' => 'x0', 'label' => 'p1']);
    }

    /** @return array{bool, int, int, int, string} */
    private static function answer(GdprPurgeResult $result): array
    {
        return [$result->success, $result->mainDeleted, $result->archiveDeleted, $result->cascadeDeleted, $result->message];
    }

    /** @return list<string> a table's ids in order (original_record_id in an archive, label in gn_pivots) */
    private function ids(string $table): array
    {
        $key = str_ends_with($table, '_archive') ? 'original_record_id' : ($table === 'gn_pivots' ? 'label' : 'record_id');

        return DB::connection('gn_a')->table($table)->orderBy($key)->pluck($key)->all();
    }

    /** @return array<string, list<string>> */
    private function seats(): array
    {
        $out = [];
        foreach (['gn_plans', 'gn_plans_archive', 'gn_seats', 'gn_seats_archive', 'gn_guests', 'gn_guests_archive', 'gn_pivots'] as $table) {
            $out[$table] = $this->ids($table);
        }

        return $out;
    }

    #[Test]
    public function test_a_records_purge_follows_each_childs_own_cascade_over_live_and_archived_rows(): void
    {
        $result = app(ArchiveService::class)->gdprPurge('gn_plans', 'p1');

        // s1, g1, s2, g2 (s1 again ends the cycle); s1's archive copy, the archived s9, g9 (of s9) and g8 (of
        // s1); p1's pivot: 9
        $this->assertSame([true, 1, 1, 9, 'GDPR purge completed successfully'], self::answer($result));
        $this->assertSame([
            'gn_plans' => ['p2'], 'gn_plans_archive' => ['p3'], 'gn_seats' => ['s7'], 'gn_seats_archive' => ['s3'],
            'gn_guests' => ['g7'], 'gn_guests_archive' => ['g3', 'g6'], 'gn_pivots' => ['b'],
        ], $this->seats());
        $this->assertSame([['n0'], ['x0']], [$this->ids('gn_notes'), $this->ids('gn_pivots_archive')]);
    }

    #[Test]
    public function test_an_archived_records_purge_follows_its_archived_childrens_cascade(): void
    {
        $result = app(ArchiveService::class)->gdprPurge('gn_plans', 'p3');

        $this->assertSame([true, 0, 1, 2, 'GDPR purge completed successfully'], self::answer($result));
        $this->assertSame(['s1', 's9'], $this->ids('gn_seats_archive'));
        $this->assertSame(['g6', 'g8', 'g9'], $this->ids('gn_guests_archive'));
    }

    #[Test]
    public function test_a_users_purge_follows_the_cascades_of_the_users_live_and_archived_records(): void
    {
        $result = app(ArchiveService::class)->gdprPurgeByUser('u1');

        // p1's 9 as above, the archived p3's s3 and g3: 11; p1, its copy and p3's copy
        $this->assertSame([true, 1, 2, 11, 'GDPR purge by user completed successfully'], self::answer($result));
        $this->assertSame([
            'gn_plans' => ['p2'], 'gn_plans_archive' => [], 'gn_seats' => ['s7'], 'gn_seats_archive' => [],
            'gn_guests' => ['g7'], 'gn_guests_archive' => ['g6'], 'gn_pivots' => ['b'],
        ], $this->seats());
    }

    #[Test]
    public function test_the_rows_that_name_a_purged_record_lose_the_reference(): void
    {
        $result = app(ArchiveService::class)->gdprPurge('gn_plans', 'p1');

        $this->assertTrue($result->success, $result->message);
        $forks = fn (string $table): array => DB::connection('gn_a')->table($table)->orderBy($table === 'gn_forks' ? 'record_id' : 'original_record_id')
            ->get(['forked_from'])->map(fn (object $row): mixed => $row->forked_from ?? null)->all();
        $this->assertSame([null, 'p2'], $forks('gn_forks'));
        $this->assertSame([null], $forks('gn_forks_archive'));
    }

    #[Test]
    public function test_a_table_that_refuses_its_purge_answers_why_and_deletes_nothing(): void
    {
        $result = app(ArchiveService::class)->gdprPurge('gn_vaults', 'v1');

        $this->assertSame([false, 0, 0, 0, 'GDPR purge refused: a vault is never purged'], self::answer($result));
        $this->assertSame(['v1'], $this->ids('gn_vaults'));
    }

    /** Links of p1, of s1 and s2 (purged with it), under each kind of type; and links that are not theirs. */
    private function links(): void
    {
        $db = DB::connection('gn_a');
        $db->table('entity_type_registry')->insert([
            ['type_key' => 'gn-guest', 'table_name' => 'gn_guests'],
            // the registry's table, not the morph map's (HasUnifiedRelationships::getEntityType() prefers it)
            ['type_key' => 'gn_guest_m', 'table_name' => 'gn_guests'],
        ]);
        $seat = GnSeat::class;
        $db->table('entity_relationships')->insert([
            ['record_id' => 'r1', 'source_type' => 'gn_plan', 'source_id' => 'p1', 'target_type' => 'note', 'target_id' => 'n1', 'created_by' => 'u2'],
            ['record_id' => 'r2', 'source_type' => 'note', 'source_id' => 'n1', 'target_type' => 'gn_plans', 'target_id' => 'p1', 'created_by' => 'u2'],
            ['record_id' => 'r3', 'source_type' => $seat, 'source_id' => 's1', 'target_type' => 'note', 'target_id' => 'n5', 'created_by' => 'u2'],
            ['record_id' => 'r4', 'source_type' => 'note', 'source_id' => 'n6', 'target_type' => 'gn-guest', 'target_id' => 'g1', 'created_by' => 'u2'],
            // not theirs: p2's; p1's id under a type of no table, under a name that is no class name, under another table's type
            ['record_id' => 'r5', 'source_type' => 'gn_plan', 'source_id' => 'p2', 'target_type' => 'note', 'target_id' => 'p1', 'created_by' => 'u2'],
            ['record_id' => 'r6', 'source_type' => 'gn_nothing', 'source_id' => 'p1', 'target_type' => 'note', 'target_id' => 'n1', 'created_by' => 'u2'],
            ['record_id' => 'r7', 'source_type' => '..\\gn_plans', 'source_id' => 'p1', 'target_type' => 'note', 'target_id' => 'n1', 'created_by' => 'u2'],
            ['record_id' => 'r8', 'source_type' => $seat, 'source_id' => 'p1', 'target_type' => 'gn-guest', 'target_id' => 'p1', 'created_by' => 'u2'],
            // a guest's (g1 goes with p1) and not a plan's, though the morph map gives gn_guest_m to plans
            ['record_id' => 'r11', 'source_type' => 'gn_guest_m', 'source_id' => 'g1', 'target_type' => 'note', 'target_id' => 'n1', 'created_by' => 'u2'],
            ['record_id' => 'r12', 'source_type' => 'gn_guest_m', 'source_id' => 'p1', 'target_type' => 'note', 'target_id' => 'n1', 'created_by' => 'u2'],
        ]);
        $db->table('entity_relationships_archive')->insert([
            ['original_record_id' => 'r9', 'source_type' => 'note', 'source_id' => 'n2', 'target_type' => 'gn_plan', 'target_id' => 'p1', 'created_by' => 'u2'],
            ['original_record_id' => 'r10', 'source_type' => 'gn_plan', 'source_id' => 'p2', 'target_type' => 'note', 'target_id' => 'n2', 'created_by' => 'u2'],
        ]);
        $db->table('record_shares')->insert([
            ['record_id' => 'h1', 'shareable_type' => 'gn_plan', 'shareable_id' => 'p1', 'created_by' => 'u2'],
            ['record_id' => 'h2', 'shareable_type' => $seat, 'shareable_id' => 's2', 'created_by' => 'u2'],
            ['record_id' => 'h3', 'shareable_type' => 'gn_plan', 'shareable_id' => 'p2', 'created_by' => 'u2'],
        ]);
        $db->table('record_shares_archive')->insert([
            ['original_record_id' => 'h4', 'shareable_type' => 'gn_plans', 'shareable_id' => 'p1', 'created_by' => 'u2'],
            ['original_record_id' => 'h5', 'shareable_type' => 'gn-guest', 'shareable_id' => 's1', 'created_by' => 'u2'],
        ]);
    }

    #[Test]
    public function test_the_links_of_a_purged_record_and_of_its_dependants_go_with_it(): void
    {
        $this->links();

        $result = app(ArchiveService::class)->gdprPurge('gn_plans', 'p1');

        // the 9 dependants; links r1-r4, r11, r9, h1, h2, h4: 9
        $this->assertSame([true, 1, 1, 18, 'GDPR purge completed successfully'], self::answer($result));
        $this->assertSame(['r12', 'r5', 'r6', 'r7', 'r8'], $this->ids('entity_relationships'));
        $this->assertSame(['r10'], $this->ids('entity_relationships_archive'));
        $this->assertSame(['h3'], $this->ids('record_shares'));
        $this->assertSame(['h5'], $this->ids('record_shares_archive'));
    }

    /** The stored types are read anew by every purge: one service, a type first stored after its first purge. */
    #[Test]
    public function test_each_purge_reads_the_stored_types_anew(): void
    {
        $service = app(ArchiveService::class);
        $this->assertTrue($service->gdprPurge('gn_plans', 'p2')->success);
        DB::connection('gn_a')->table('record_shares')->insert(['record_id' => 'h6', 'shareable_type' => GnSeat::class, 'shareable_id' => 's1', 'created_by' => 'u2']);

        $result = $service->gdprPurge('gn_plans', 'p1');

        $this->assertSame([true, 10], [$result->success, $result->cascadeDeleted], $result->message);
        $this->assertSame([], $this->ids('record_shares'));
    }

    /** @param \Closure(): mixed $run @return list<string> the link tables whose stored types $run read, a reading of a column each */
    private static function typeReads(\Closure $run): array
    {
        $reads = [];
        $on = true;
        DB::connection('gn_a')->listen(function (QueryExecuted $query) use (&$reads, &$on): void {
            if ($on && preg_match('/^select distinct .*_type.* from .(entity_relationships|record_shares)(_archive)?.$/', $query->sql, $of) === 1) {
                $reads[] = $of[1].($of[2] ?? '');
            }
        });
        try {
            $run();
        } finally {
            $on = false;
        }

        return $reads;
    }

    /** Many records' purges in one run read the stored types once, before the first; the purge after the run reads anew. */
    #[Test]
    public function test_a_run_of_purges_reads_the_stored_types_once_and_forgets_them(): void
    {
        $this->links();
        $service = app(ArchiveService::class);
        $once = ['entity_relationships', 'entity_relationships', 'entity_relationships_archive', 'entity_relationships_archive', 'record_shares', 'record_shares_archive'];
        $level = null;
        $answers = null;

        $this->assertSame($once, self::typeReads(function () use ($service, &$level, &$answers, $once): void {
            $answers = $service->purgingMany(function () use ($service, &$level): array {
                $level = 'read before the run\'s first purge';

                return [self::typeReads(fn () => $service->gdprPurge('gn_plans', 'p1')), $service->gdprPurge('gn_plans', 'p2')->success];
            });
        }));
        $this->assertSame([[], true], $answers);
        $this->assertSame(['r12', 'r6', 'r7', 'r8'], $this->ids('entity_relationships'), 'p1\'s links and p2\'s');

        // forgotten: a type first stored after the run is known to the next purge, and to the one after it
        $this->assertSame($once, self::typeReads(fn () => $service->gdprPurge('gn_plans', 'p3')));
        DB::connection('gn_a')->table('gn_plans')->insert(['record_id' => 'p4', 'created_by' => 'u1']);
        $this->assertSame($once, self::typeReads(fn () => $service->gdprPurge('gn_plans', 'p4')));
    }

    #[Test]
    public function test_a_run_that_throws_forgets_the_stored_types_too(): void
    {
        $service = app(ArchiveService::class);
        try {
            $service->purgingMany(fn () => throw new \RuntimeException('stopped'));
            $this->fail('the run\'s own exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('stopped', $e->getMessage());
        }
        DB::connection('gn_a')->table('record_shares')->insert(['record_id' => 'h7', 'shareable_type' => 'gn_plan', 'shareable_id' => 'p1', 'created_by' => 'u2']);

        $service->gdprPurge('gn_plans', 'p1');

        $this->assertSame([], $this->ids('record_shares'));
    }

    /** A user's purge reads the stored types anew too: one service, a type first stored after a purge it ran. */
    #[Test]
    public function test_each_users_purge_reads_the_stored_types_anew(): void
    {
        $service = app(ArchiveService::class);
        $this->assertTrue($service->gdprPurge('gn_plans', 'p2')->success);
        DB::connection('gn_a')->table('record_shares')->insert(['record_id' => 'h6', 'shareable_type' => GnSeat::class, 'shareable_id' => 's1', 'created_by' => 'u2']);

        $result = $service->gdprPurgeByUser('u1');

        // u1's 11 (above) and s1's share
        $this->assertSame([true, 12], [$result->success, $result->cascadeDeleted], $result->message);
        $this->assertSame([], $this->ids('record_shares'));
    }

    /** A user's purge takes the links of the user's archived records too. */
    #[Test]
    public function test_a_users_purge_takes_the_links_of_the_users_archived_records(): void
    {
        DB::connection('gn_a')->table('record_shares')->insert([
            ['record_id' => 'h7', 'shareable_type' => 'gn_plan', 'shareable_id' => 'p3', 'created_by' => 'u2'],
            ['record_id' => 'h8', 'shareable_type' => 'gn_plan', 'shareable_id' => 'p2', 'created_by' => 'u2'],
        ]);

        $result = app(ArchiveService::class)->gdprPurgeByUser('u1');

        $this->assertSame([true, 12], [$result->success, $result->cascadeDeleted], $result->message);
        $this->assertSame(['h8'], $this->ids('record_shares'));
    }

    private function rooms(): void
    {
        $db = DB::connection('gn_a');
        // r1: u1's, u2 a member; r2: u1's, u1 its only member (u2's post stays from before); r4: u1's, u2 a member
        // and its last editor; r5: u2's, u1 a member
        $db->table('gn_rooms')->insert([
            ['record_id' => 'r1', 'updated_by' => 'u1', 'created_by' => 'u1'], ['record_id' => 'r2', 'updated_by' => null, 'created_by' => 'u1'],
            ['record_id' => 'r4', 'updated_by' => 'u2', 'created_by' => 'u1'], ['record_id' => 'r5', 'updated_by' => null, 'created_by' => 'u2'],
        ]);
        $db->table('gn_members')->insert([
            ['record_id' => 'm1', 'gn_room_id' => 'r1', 'user_id' => 'u1', 'created_by' => null], ['record_id' => 'm2', 'gn_room_id' => 'r1', 'user_id' => 'u2', 'created_by' => null],
            ['record_id' => 'm3', 'gn_room_id' => 'r2', 'user_id' => 'u1', 'created_by' => null], ['record_id' => 'm4', 'gn_room_id' => 'r4', 'user_id' => 'u2', 'created_by' => null],
            ['record_id' => 'm5', 'gn_room_id' => 'r5', 'user_id' => 'u2', 'created_by' => null], ['record_id' => 'm6', 'gn_room_id' => 'r5', 'user_id' => 'u1', 'created_by' => null],
        ]);
        // c3: u1's post with no creator (its user_id names u1)
        $db->table('gn_posts')->insert([
            ['record_id' => 'c1', 'gn_room_id' => 'r1', 'user_id' => 'u1', 'created_by' => 'u1'], ['record_id' => 'c2', 'gn_room_id' => 'r1', 'user_id' => 'u2', 'created_by' => 'u2'],
            ['record_id' => 'c3', 'gn_room_id' => 'r1', 'user_id' => 'u1', 'created_by' => null], ['record_id' => 'c4', 'gn_room_id' => 'r2', 'user_id' => 'u2', 'created_by' => 'u2'],
            ['record_id' => 'c5', 'gn_room_id' => 'r5', 'user_id' => 'u2', 'created_by' => 'u2'],
        ]);
        $db->table('gn_posts_archive')->insert([
            ['original_record_id' => 'a1', 'gn_room_id' => 'r1', 'user_id' => 'u1', 'created_by' => 'u1'], ['original_record_id' => 'a2', 'gn_room_id' => 'r1', 'user_id' => 'u2', 'created_by' => 'u2'],
            // the archived room r3's posts
            ['original_record_id' => 'a3', 'gn_room_id' => 'r3', 'user_id' => 'u2', 'created_by' => 'u2'], ['original_record_id' => 'a4', 'gn_room_id' => 'r3', 'user_id' => 'u1', 'created_by' => 'u1'],
        ]);
        // r3: u1's archived room, u2 an archived member; r6: u1's archived room, u1 its only member
        $db->table('gn_rooms_archive')->insert([
            ['original_record_id' => 'r3', 'updated_by' => 'u1', 'created_by' => 'u1'], ['original_record_id' => 'r6', 'updated_by' => null, 'created_by' => 'u1'],
        ]);
        $db->table('gn_members_archive')->insert([
            ['original_record_id' => 'm7', 'gn_room_id' => 'r3', 'user_id' => 'u2', 'created_by' => null], ['original_record_id' => 'm8', 'gn_room_id' => 'r3', 'user_id' => 'u1', 'created_by' => null],
            ['original_record_id' => 'm9', 'gn_room_id' => 'r6', 'user_id' => 'u1', 'created_by' => null],
        ]);
        // shares of r1 (kept by u1's purge: its share stays) and of r2 (gone with it)
        $db->table('entity_type_registry')->insert(['type_key' => 'gn-room', 'table_name' => 'gn_rooms']);
        $db->table('record_shares')->insert([
            ['record_id' => 'h11', 'shareable_type' => 'gn-room', 'shareable_id' => 'r1', 'created_by' => 'u2'],
            ['record_id' => 'h12', 'shareable_type' => 'gn-room', 'shareable_id' => 'r2', 'created_by' => 'u2'],
        ]);
    }

    /** @return array<string, list<array<string, mixed>>> the rooms' rows */
    private function roomsLeft(): array
    {
        $db = DB::connection('gn_a');

        return [
            'gn_rooms' => $db->table('gn_rooms')->orderBy('record_id')->get(['record_id', 'created_by', 'updated_by'])->map(fn (object $r): array => (array) $r)->all(),
            'gn_rooms_archive' => $db->table('gn_rooms_archive')->orderBy('original_record_id')->get(['original_record_id', 'created_by', 'updated_by'])->map(fn (object $r): array => (array) $r)->all(),
            'gn_members' => $this->ids('gn_members'), 'gn_members_archive' => $this->ids('gn_members_archive'),
            'gn_posts' => $this->ids('gn_posts'), 'gn_posts_archive' => $this->ids('gn_posts_archive'),
        ];
    }

    #[Test]
    public function test_a_users_purge_keeps_a_room_another_user_belongs_to_anonymized_with_their_rows(): void
    {
        $this->rooms();

        $result = app(ArchiveService::class)->gdprPurgeByUser('u1');

        // r1: c1, c3, a1, m1; r3 (archived): a4, m8; r4: nothing of u1's; r2: c4, m3, its share h12; r6
        // (archived): m9: 10. The rooms deleted: r2, and r6's copy; gn_plans p1 (+9 +2 of p3) and its copies as
        // in the seats' cases
        $this->assertSame([true, 2, 3, 21], array_slice(self::answer($result), 0, 4), $result->message);
        $this->assertSame(['h11'], $this->ids('record_shares'), 'a kept room keeps its links');
        $this->assertSame([
            'gn_rooms' => [
                ['record_id' => 'r1', 'created_by' => null, 'updated_by' => null],
                ['record_id' => 'r4', 'created_by' => null, 'updated_by' => 'u2'],
                ['record_id' => 'r5', 'created_by' => 'u2', 'updated_by' => null],
            ],
            'gn_rooms_archive' => [['original_record_id' => 'r3', 'created_by' => null, 'updated_by' => null]],
            // u1's membership of u2's r5 is no row of u1's rooms (BACKLOG: rows that name a user by user_id)
            'gn_members' => ['m2', 'm4', 'm5', 'm6'], 'gn_members_archive' => ['m7'],
            'gn_posts' => ['c2', 'c5'], 'gn_posts_archive' => ['a2', 'a3'],
        ], $this->roomsLeft());
    }

    /** A record's own purge is not a user's: the room goes with everyone's rows. */
    #[Test]
    public function test_a_rooms_own_purge_deletes_it_with_everyones_rows(): void
    {
        $this->rooms();

        $result = app(ArchiveService::class)->gdprPurge('gn_rooms', 'r1');

        // c1-c3, a1, a2, m1, m2 and the share h11
        $this->assertSame([true, 1, 0, 8], array_slice(self::answer($result), 0, 4), $result->message);
        $this->assertSame(['m3', 'm4', 'm5', 'm6'], $this->ids('gn_members'));
        $this->assertSame(['c4', 'c5'], $this->ids('gn_posts'));
        $this->assertSame(['h12'], $this->ids('record_shares'));
    }

    #[Test]
    public function test_a_kept_record_whose_creator_column_is_not_null_names_the_nil_uuid(): void
    {
        $db = DB::connection('gn_a');
        $db->table('gn_boards')->insert([['record_id' => 'b1', 'created_by' => 'u1'], ['record_id' => 'b2', 'created_by' => 'u1']]);
        $db->table('gn_runs')->insert([
            ['record_id' => 'x1', 'gn_board_id' => 'b1', 'created_by' => 'u2'], ['record_id' => 'x2', 'gn_board_id' => 'b1', 'created_by' => 'u1'],
            ['record_id' => 'x3', 'gn_board_id' => 'b2', 'created_by' => 'u1'],
        ]);
        // a tag names no user: b2's does not make it shared, and b1's is no row of u1's
        $db->table('gn_tags')->insert([['record_id' => 't1', 'gn_board_id' => 'b1'], ['record_id' => 't2', 'gn_board_id' => 'b2']]);

        $result = app(ArchiveService::class)->gdprPurgeByUser('u1');

        $this->assertTrue($result->success, $result->message);
        $this->assertSame([['b1', '00000000-0000-0000-0000-000000000000']],
            $db->table('gn_boards')->orderBy('record_id')->get(['record_id', 'created_by'])->map(fn (object $r): array => [$r->record_id, $r->created_by])->all());
        $this->assertSame([['x1'], ['t1']], [$this->ids('gn_runs'), $this->ids('gn_tags')]);
        $this->assertSame('00000000-0000-0000-0000-000000000000', ArchiveService::ERASED_USER);
    }

    /**
     * The schema's foreign keys are read before the purge's transaction opens (BACKLOG "LOW, performance (W8A
     * CORE-GDPR"): on SQLite the write lock was held while ~220 tables' keys were read.
     */
    #[Test]
    public function test_the_foreign_keys_are_read_before_the_purges_transaction(): void
    {
        $reads = [];
        DB::listen(function (QueryExecuted $query) use (&$reads): void {
            if ($query->connectionName === 'gn_a' && str_contains($query->sql, 'foreign_key_list')) {
                $reads[] = $query->connection->transactionLevel();
            }
        });

        $this->assertTrue(app(ArchiveService::class)->gdprPurge('gn_plans', 'p1')->success);
        $this->assertTrue(app(ArchiveService::class)->gdprPurgeByUser('u1')->success);

        $this->assertNotSame([], $reads);
        $this->assertSame([0], array_values(array_unique($reads)), 'each foreign key read outside the transaction');
    }

    /** The link tables are written to only for a row whose table some stored type names: no statement per row. */
    #[Test]
    public function test_a_purge_sends_no_delete_to_the_link_tables_when_no_link_names_the_rows_tables(): void
    {
        $deletes = [];
        DB::listen(function (QueryExecuted $query) use (&$deletes): void {
            if (preg_match('/^delete from "(entity_relationships|record_shares)/', $query->sql) === 1) {
                $deletes[] = $query->sql;
            }
        });

        $this->assertTrue(app(ArchiveService::class)->gdprPurge('gn_plans', 'p1')->success);

        $this->assertSame([], $deletes);
    }

    /**
     * A stored type is taken for a class name only when it is one: no other string reaches the autoloader (a
     * type is stored as the request sent it), neither one with a class name at its end ('9gn_plans') nor at its
     * start ('gn_plans\'). (PHP 8.3 itself passes no name with a '.' or a '/' to an autoloader, so r7's
     * '..\gn_plans' would not get there anyway; a leading digit, a trailing backslash or a non-ASCII byte would.)
     */
    #[Test]
    public function test_a_type_that_is_no_class_name_is_never_autoloaded(): void
    {
        $this->links();
        DB::connection('gn_a')->table('entity_relationships')->insert([
            ['record_id' => 'r13', 'source_type' => '9gn_plans', 'source_id' => 'p1', 'target_type' => 'note', 'target_id' => 'n1', 'created_by' => 'u2'],
            ['record_id' => 'r14', 'source_type' => 'gn_plans\\', 'source_id' => 'p1', 'target_type' => 'note', 'target_id' => 'n1', 'created_by' => 'u2'],
        ]);
        $asked = [];
        $spy = function (string $class) use (&$asked): void {
            $asked[] = $class;
        };
        spl_autoload_register($spy, true, true);
        try {
            $this->assertTrue(app(ArchiveService::class)->gdprPurge('gn_plans', 'p1')->success);
        } finally {
            spl_autoload_unregister($spy);
        }

        $this->assertSame([], array_values(array_intersect($asked, ['9gn_plans', 'gn_plans\\', '..\\gn_plans'])));
        $this->assertContains('gn_nothing', $asked, 'a name that is a class name is looked up');
        $this->assertSame(['r12', 'r13', 'r14', 'r5', 'r6', 'r7', 'r8'], $this->ids('entity_relationships'));
    }
}
