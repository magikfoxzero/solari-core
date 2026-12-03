<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Eris\Generators;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Services\ArchiveResult;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The archive round trip (CORE-22; CORE-REL, 2026-12-02): ArchiveService and the archive:records /
 * archive:purge commands over generated worlds of probe tables of its own (created and dropped
 * here, SQLite and MySQL alike), configured as archive.tables:
 *
 *   arc_probe_parents  cascade: kids, pets      (the table archived)
 *   arc_probe_kids     arc_probe_parent_id -> parents, foreign key RESTRICT (task_checklists' kind);
 *                      cascade: toys (configured, not enabled: archived only with a parent)
 *   arc_probe_pets     owner_id -> parents, ON DELETE CASCADE, a column outside the naming convention
 *                      (youtube_videos.channel_id's kind)
 *   arc_probe_toys     arc_probe_kid_id -> kids, ON DELETE CASCADE (a grandchild)
 *   arc_probe_notes    about_id -> parents, ON DELETE SET NULL, not declared (no archive table)
 *
 * Every table has a nullable `secret` column, which parents' and kids' configuration scrubs
 * (archives keep no credentials, FIXUP-4, 2026-12-02): null in their archive copies, the kids'
 * also when archived with their parent; pets and toys have no configuration and keep it.
 *
 * Parents, children and grandchildren deleted or not, of every age around the retention period, in
 * two partitions; archived through the service or the command, with or without --ignore-retention
 * and --partition, in batches of 2. After a run:
 *
 *  - every run ends (a bound on its queries) with no failure;
 *  - a parent is archived exactly when it is deleted, past retention (or retention ignored), in the
 *    partition asked for, every dependant of it (kids, their toys, pets) is deleted, and no other
 *    row names it; its dependants are archived with it; nothing else is archived;
 *  - every row is in its table or in its archive table, exactly once (nothing lost, nothing archived
 *    twice), and an archived row is the row it was, column for column, except its table's scrubbed
 *    columns, which are null: putting the archive back gives the world as generated, with the
 *    archived rows' scrubbed columns null;
 *  - a second run archives nothing more;
 *  - the result counts the rows archived and the parents skipped.
 *
 * And archive:purge removes exactly the archived rows past ARCHIVE_PURGE_DAYS (all of them with
 * --ignore-retention; none while purging is off), and nothing else.
 *
 * Before 2026-12-02 a deleted parent with a deleted kid failed on every batch and the run never
 * ended (the kid's key refuses the parent's delete; the failed parent was fetched again), and a
 * parent's pets were hard-deleted by their key's cascade, never archived.
 */
class ArchiveRoundTripPropertyTest extends PropertyTestCase
{
    private const PARENTS = 'arc_probe_parents';

    private const KIDS = 'arc_probe_kids';

    private const PETS = 'arc_probe_pets';

    private const TOYS = 'arc_probe_toys';

    private const NOTES = 'arc_probe_notes';

    /** the archived tables, parents first (the order rows go back in) */
    private const ARCHIVED = [self::PARENTS, self::KIDS, self::PETS, self::TOYS];

    /** the columns each table's configuration scrubs (null in its archive copies) */
    private const SCRUB = [self::PARENTS => ['secret'], self::KIDS => ['secret']];

    private const AGES = [0, 10, 31, 45, 400];

    private const QUERY_BOUND = 4000;

    private ArchiveService $service;

    private int $queries = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropTables();
        $this->createTables();
        config([
            'archive.enabled' => true,
            'archive.retention_days' => 30,
            'archive.batch_size' => 2,
            'archive.chunk_delay_ms' => 0,
            'archive.archive_purge_days' => 90,
            'archive.logging.enabled' => false,
            'archive.tables' => [
                self::PARENTS => ['priority' => 1, 'enabled' => true, 'cascade' => [self::KIDS, self::PETS], 'scrub' => self::SCRUB[self::PARENTS]],
                self::KIDS => ['priority' => 2, 'enabled' => false, 'cascade' => [self::TOYS], 'scrub' => self::SCRUB[self::KIDS]],
            ],
        ]);
        // one instance (it reads the schema's foreign keys once), also for the commands
        $this->service = new ArchiveService;
        $this->app->instance(ArchiveService::class, $this->service);
        Event::listen(QueryExecuted::class, function (): void {
            if (++$this->queries > self::QUERY_BOUND) {
                throw new \RuntimeException('the archive run did not end within '.self::QUERY_BOUND.' queries');
            }
        });
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    private function dropTables(): void
    {
        foreach ([self::NOTES, self::TOYS, self::PETS, self::KIDS, self::PARENTS] as $table) {
            Schema::dropIfExists($table);
            Schema::dropIfExists($table.'_archive');
        }
    }

    private function createTables(): void
    {
        $common = function (Blueprint $t): void {
            $t->string('partition_id', 36)->nullable();
            $t->string('title')->nullable();
            $t->string('secret')->nullable();
            $t->boolean('deleted')->default(false);
            $t->timestamps();
        };
        Schema::create(self::PARENTS, function (Blueprint $t) use ($common) {
            $t->string('record_id', 36)->primary();
            $common($t);
        });
        Schema::create(self::KIDS, function (Blueprint $t) use ($common) {
            $t->string('record_id', 36)->primary();
            $t->string('arc_probe_parent_id', 36);
            $common($t);
            $t->foreign('arc_probe_parent_id')->references('record_id')->on(self::PARENTS);
        });
        Schema::create(self::PETS, function (Blueprint $t) use ($common) {
            $t->string('record_id', 36)->primary();
            $t->string('owner_id', 36);
            $common($t);
            $t->foreign('owner_id')->references('record_id')->on(self::PARENTS)->cascadeOnDelete();
        });
        Schema::create(self::TOYS, function (Blueprint $t) use ($common) {
            $t->string('record_id', 36)->primary();
            $t->string('arc_probe_kid_id', 36);
            $common($t);
            $t->foreign('arc_probe_kid_id')->references('record_id')->on(self::KIDS)->cascadeOnDelete();
        });
        Schema::create(self::NOTES, function (Blueprint $t) use ($common) {
            $t->string('record_id', 36)->primary();
            $t->string('about_id', 36)->nullable();
            $common($t);
            $t->foreign('about_id')->references('record_id')->on(self::PARENTS)->nullOnDelete();
        });
        $keys = [self::PARENTS => null, self::KIDS => 'arc_probe_parent_id', self::PETS => 'owner_id', self::TOYS => 'arc_probe_kid_id'];
        foreach ($keys as $table => $key) {
            Schema::create($table.'_archive', function (Blueprint $t) use ($common, $key) {
                $t->bigIncrements('archive_id');
                $t->string('original_record_id', 36);
                if ($key !== null) {
                    $t->string($key, 36)->nullable();
                }
                $common($t);
                $t->timestamp('archived_at')->nullable();
                $t->string('archived_by')->nullable();
            });
        }
    }

    #[Test]
    public function test_archiving_moves_exactly_the_eligible_records_with_their_dependants_and_back(): void
    {
        $reached = ['archived_with_dependants' => 0, 'skipped_live_dependant' => 0, 'skipped_note' => 0,
            'command' => 0, 'partition' => 0, 'retention_kept' => 0, 'cascade_key_archived' => 0,
            'secret_scrubbed_parent' => 0, 'secret_scrubbed_dependant' => 0, 'secret_kept_unconfigured' => 0];
        $this->property(60)
            ->forAll(Generators::choose(0, 2147483647), Generators::choose(1, 5))
            ->then(function (int $seed, int $parents) use (&$reached): void {
                $this->runWorld($seed, $parents, $reached);
            });

        foreach ($reached as $what => $count) {
            $this->assertGreaterThan(0, $count, "coverage: no run reached '{$what}' (".json_encode($reached).')');
        }
    }

    /** @param array<string, int> $reached */
    private function runWorld(int $seed, int $parentCount, array &$reached): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        foreach ([self::NOTES, self::TOYS, self::PETS, self::KIDS, self::PARENTS] as $table) {
            DB::table($table)->delete();
            if ($table !== self::NOTES) {
                DB::table($table.'_archive')->delete();
            }
        }

        $partitions = ['part-arc-a', 'part-arc-b'];
        $ignore = $rng->getInt(0, 2) === 0;
        $partition = $rng->getInt(0, 3) === 0 ? $partitions[0] : null;
        $viaCommand = $rng->getInt(0, 3) === 0;
        $deletedRow = fn (int $outOf10): bool => $rng->getInt(0, 9) < $outOf10;
        $row = function (string $id, string $part, bool $deleted, array $extra = []) use ($rng): array {
            $age = self::AGES[$rng->getInt(0, count(self::AGES) - 1)];

            return ['record_id' => $id] + $extra + ['partition_id' => $part, 'title' => "t {$id}",
                'secret' => $rng->getInt(0, 3) === 0 ? null : "s {$id}", 'deleted' => $deleted,
                'created_at' => now()->subDays($age + 3)->format('Y-m-d H:i:s'), 'updated_at' => now()->subDays($age)->format('Y-m-d H:i:s')];
        };

        // the world, and the reference's verdict for each parent
        $expectArchived = [];
        $eligible = 0;
        for ($p = 0; $p < $parentCount; $p++) {
            $part = $partitions[$rng->getInt(0, 1)];
            $pid = "p{$p}";
            $parentRow = $row($pid, $part, $deletedRow(7));
            DB::table(self::PARENTS)->insert($parentRow);
            $isEligible = $parentRow['deleted']
                && ($ignore || $parentRow['updated_at'] < now()->subDays(30)->format('Y-m-d H:i:s'))
                && ($partition === null || $partition === $part);
            $dependants = [];
            $allDeleted = true;
            $kidCount = $rng->getInt(0, 2);
            for ($k = 0; $k < $kidCount; $k++) {
                $kid = $row("{$pid}k{$k}", $part, $deletedRow($parentRow['deleted'] ? 9 : 3), ['arc_probe_parent_id' => $pid]);
                DB::table(self::KIDS)->insert($kid);
                $dependants[] = [self::KIDS, $kid['record_id']];
                $allDeleted = $allDeleted && $kid['deleted'];
                $toyCount = $rng->getInt(0, 2);
                for ($y = 0; $y < $toyCount; $y++) {
                    $toy = $row("{$pid}k{$k}y{$y}", $part, $deletedRow($kid['deleted'] ? 9 : 3), ['arc_probe_kid_id' => $kid['record_id']]);
                    DB::table(self::TOYS)->insert($toy);
                    $dependants[] = [self::TOYS, $toy['record_id']];
                    $allDeleted = $allDeleted && $toy['deleted'];
                }
            }
            $petCount = $rng->getInt(0, 2);
            for ($q = 0; $q < $petCount; $q++) {
                $pet = $row("{$pid}q{$q}", $part, $deletedRow($parentRow['deleted'] ? 9 : 3), ['owner_id' => $pid]);
                DB::table(self::PETS)->insert($pet);
                $dependants[] = [self::PETS, $pet['record_id']];
                $allDeleted = $allDeleted && $pet['deleted'];
            }
            $noted = $rng->getInt(0, 5) === 0;
            if ($noted) {
                DB::table(self::NOTES)->insert($row("{$pid}n", $part, $deletedRow(5), ['about_id' => $pid]));
            }

            if ($isEligible) {
                $eligible++;
                if (! $allDeleted) {
                    $reached['skipped_live_dependant']++;
                } elseif ($noted) {
                    $reached['skipped_note']++;
                }
            } elseif ($parentRow['deleted'] && ! $ignore && ($partition === null || $partition === $part)) {
                $reached['retention_kept']++;
            }
            if ($isEligible && $allDeleted && ! $noted) {
                $expectArchived[self::PARENTS][] = $pid;
                foreach ($dependants as [$table, $id]) {
                    $expectArchived[$table][] = $id;
                }
                if ($dependants !== []) {
                    $reached['archived_with_dependants']++;
                }
                if (in_array(self::PETS, array_column($dependants, 0), true)) {
                    $reached['cascade_key_archived']++;
                }
            }
        }
        $world = $this->snapshot();
        $log = 'seed '.$seed.', parents '.$parentCount.', ignore retention '.var_export($ignore, true)
            .', partition '.var_export($partition, true).', via '.($viaCommand ? 'command' : 'service')
            ."\nworld: ".json_encode($world);
        if ($partition !== null) {
            $reached['partition']++;
        }

        // archive
        $this->queries = 0;
        if ($viaCommand) {
            $reached['command']++;
            $options = ['--force' => true];
            if ($ignore) {
                $options['--ignore-retention'] = true;
            }
            if ($partition !== null) {
                $options['--partition'] = $partition;
            }
            $exit = Artisan::call('archive:records', $options);
            $this->assertSame(0, $exit, "archive:records failed\n".Artisan::output()."\n{$log}");
        } else {
            $results = $this->service->archiveAll($partition, $ignore);
            $result = $results[self::PARENTS];
            $this->assertInstanceOf(ArchiveResult::class, $result);
            $this->assertSame('Archive completed successfully', $result->message, $log);
            $this->assertSame(0, $result->failed, $log);
            $this->assertSame(array_sum(array_map('count', $expectArchived)), $result->archived, "rows archived\n{$log}");
            $this->assertSame($eligible - count($expectArchived[self::PARENTS] ?? []), $result->skipped, "parents skipped\n{$log}");
        }

        // where every row is, and what the archive holds
        foreach ([...self::ARCHIVED, self::NOTES] as $table) {
            $expected = array_values(array_diff(array_keys($world[$table]), $expectArchived[$table] ?? []));
            sort($expected);
            $this->assertSame($expected, DB::table($table)->orderBy('record_id')->pluck('record_id')->all(), "{$table} keeps\n{$log}");
        }
        $archived = $this->archived();
        foreach (self::ARCHIVED as $table) {
            $expected = $expectArchived[$table] ?? [];
            sort($expected);
            $this->assertSame($expected, array_keys($archived[$table]), "{$table}_archive holds (each once)\n{$log}");
            foreach ($archived[$table] as $id => $data) {
                $this->assertSame(self::scrubbed($table, $world[$table][$id]), $data, "{$table}_archive {$id} is the row it was, its scrubbed columns null\n{$log}");
                if ($world[$table][$id]['secret'] !== null) {
                    $reached[match ($table) {
                        self::PARENTS => 'secret_scrubbed_parent',
                        self::KIDS => 'secret_scrubbed_dependant',
                        default => 'secret_kept_unconfigured',
                    }]++;
                }
            }
        }

        // a second run archives nothing more
        $this->queries = 0;
        $again = $this->service->archiveAll($partition, $ignore)[self::PARENTS];
        $this->assertSame(0, $again->archived, "a second run archived again\n{$log}");
        $this->assertSame(0, $again->failed, $log);
        $this->assertSame($archived, $this->archived(), "a second run changed the archive\n{$log}");

        // the round trip: the archive put back is the world as generated, the archived rows'
        // scrubbed columns null (the only change archiving makes)
        $back = $world;
        foreach (self::ARCHIVED as $table) {
            foreach ($archived[$table] as $id => $data) {
                DB::table($table)->insert($data);
                $back[$table][$id] = self::scrubbed($table, $world[$table][$id]);
            }
        }
        $this->assertSame($back, $this->snapshot(), "the archive put back\n{$log}");
    }

    /**
     * A row as its table's archive holds it: the table's scrubbed columns null.
     *
     * @param  array<string, string|null>  $row
     * @return array<string, string|null>
     */
    private static function scrubbed(string $table, array $row): array
    {
        foreach (self::SCRUB[$table] ?? [] as $column) {
            $row[$column] = null;
        }

        return $row;
    }

    /** @return array<string, array<string, array<string, mixed>>> table => record_id => row, every table in key order */
    private function snapshot(): array
    {
        $out = [];
        foreach ([...self::ARCHIVED, self::NOTES] as $table) {
            $out[$table] = [];
            foreach (DB::table($table)->orderBy('record_id')->get() as $row) {
                $out[$table][(string) $row->record_id] = self::normalised((array) $row);
            }
        }

        return $out;
    }

    /** @return array<string, array<string, array<string, mixed>>> table => original_record_id => the row as its table had it */
    private function archived(): array
    {
        $out = [];
        foreach (self::ARCHIVED as $table) {
            $out[$table] = [];
            foreach (DB::table($table.'_archive')->orderBy('original_record_id')->orderBy('archive_id')->get() as $row) {
                $data = (array) $row;
                $id = (string) $data['original_record_id'];
                $this->assertArrayNotHasKey($id, $out[$table], "{$table} {$id} archived twice");
                unset($data['archive_id'], $data['original_record_id'], $data['archived_at'], $data['archived_by']);
                $out[$table][$id] = self::normalised(['record_id' => $id] + $data);
            }
        }

        return $out;
    }

    /**
     * A row with its columns in name order and every value as text or null (drivers hand back 1 or
     * '1', and an archive table's own column order).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, string|null>
     */
    private static function normalised(array $row): array
    {
        ksort($row);

        return array_map(fn (mixed $v): ?string => $v === null ? null : (is_bool($v) ? ($v ? '1' : '0') : (string) $v), $row);
    }

    /**
     * The example of the cascading key alone (no kid, so no refused delete): the pets went with
     * their parent's delete, hard-deleted by owner_id's ON DELETE CASCADE, and never reached
     * arc_probe_pets_archive (investigation and event-plan nodes, youtube videos).
     */
    #[Test]
    public function test_dependants_whose_key_cascades_are_archived_not_dropped(): void
    {
        $old = now()->subDays(45)->format('Y-m-d H:i:s');
        DB::table(self::PARENTS)->insert(['record_id' => 'p0', 'partition_id' => 'part-arc-a', 'deleted' => true, 'created_at' => $old, 'updated_at' => $old]);
        foreach (['p0q0', 'p0q1'] as $pet) {
            DB::table(self::PETS)->insert(['record_id' => $pet, 'owner_id' => 'p0', 'partition_id' => 'part-arc-a', 'deleted' => true, 'created_at' => $old, 'updated_at' => $old]);
        }
        $this->queries = 0;

        $result = $this->service->archiveTable(self::PARENTS);

        $this->assertSame([3, 0], [$result->archived, $result->failed], $result->message);
        $this->assertSame(['p0q0', 'p0q1'], DB::table(self::PETS.'_archive')->orderBy('original_record_id')->pluck('original_record_id')->all(), 'the pets are in their archive');
        $this->assertSame(0, DB::table(self::PETS)->count());
        $this->assertSame(['p0'], DB::table(self::PARENTS.'_archive')->pluck('original_record_id')->all());
    }

    #[Test]
    public function test_purge_removes_exactly_the_archived_rows_past_their_retention(): void
    {
        $this->property(60)
            ->forAll(Generators::choose(0, 2147483647), Generators::elements([null, 0, 30, 90]), Generators::bool(), Generators::bool())
            ->then(function (int $seed, ?int $days, bool $ignore, bool $viaCommand): void {
                $rng = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
                config(['archive.archive_purge_days' => $days]);
                foreach (self::ARCHIVED as $table) {
                    DB::table($table.'_archive')->delete();
                }
                $expectKept = [];
                $kidsArchive = [];
                $rows = $rng->getInt(0, 6);
                for ($i = 0; $i < $rows; $i++) {
                    $age = [0, 10, 29, 31, 89, 91, 400][$rng->getInt(0, 6)];
                    $archivedAt = now()->subDays($age)->format('Y-m-d H:i:s');
                    DB::table(self::PARENTS.'_archive')->insert(['original_record_id' => "p{$i}", 'deleted' => true,
                        'archived_at' => $archivedAt, 'archived_by' => 'system-archive-daemon']);
                    $purged = $ignore || ($days !== null && $days > 0 && $age > $days);
                    if (! $purged) {
                        $expectKept[] = "p{$i}";
                    }
                    // a table archived but not enabled: purge leaves it alone
                    DB::table(self::KIDS.'_archive')->insert(['original_record_id' => "k{$i}", 'arc_probe_parent_id' => "p{$i}",
                        'deleted' => true, 'archived_at' => $archivedAt, 'archived_by' => 'system-archive-daemon']);
                    $kidsArchive[] = "k{$i}";
                }
                $log = 'purge days '.var_export($days, true).', ignore retention '.var_export($ignore, true).', via '.($viaCommand ? 'command' : 'service');

                $this->queries = 0;
                if ($viaCommand) {
                    $exit = Artisan::call('archive:purge', $ignore ? ['--force' => true, '--ignore-retention' => true] : ['--force' => true]);
                    $this->assertSame(0, $exit, Artisan::output()."\n{$log}");
                } else {
                    foreach ($this->service->purgeAllArchives($ignore) as $result) {
                        $this->assertSame(0, $result->failed, $log);
                    }
                }

                sort($expectKept);
                $this->assertSame($expectKept, DB::table(self::PARENTS.'_archive')->orderBy('original_record_id')->pluck('original_record_id')->all(), $log);
                sort($kidsArchive);
                $this->assertSame($kidsArchive, DB::table(self::KIDS.'_archive')->orderBy('original_record_id')->pluck('original_record_id')->all(), $log);
            });
    }
}
