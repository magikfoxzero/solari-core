<?php

namespace NewSolari\Core\Tests\Unit\Entity;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;
use Tests\TestCase;

/**
 * What core's SoftDeletes trait (webos/packages/core/src/Entity/Traits/SoftDeletes.php) promises where no other
 * test checked it: a security mutation target since 2026-12-19 (lane D8C-D-TAIL; its first restricted run,
 * verification/mutation/reports/core/20261219-100235-restricted, left these unchecked). On a Note, a BaseEntity.
 *
 * - A 'deleting' listener that answers false cancels the soft delete: it answers false and stores nothing.
 * - Every 'deleted' and 'restored' listener runs, whatever an earlier one answers (the events do not halt, as
 *   Eloquent's own delete() fires 'deleted').
 * - forceDelete() answers the delete's own answer and is "force deleting" only while it runs: SoftDeleteCascade
 *   and the models' deleting hooks read isForceDeleting() (SoftDeleteCascade.php:29).
 * - freshIfLive(), the re-read after a write, asks for no lock; lockIfLive() asks for FOR UPDATE (DECISIONS-8C).
 *   SQLite compiles no lock clause, so there a grammar records the lock each query asks for, as
 *   tests/Feature/Entity/ShareLocksRecipientRowsTest.php does; on MySQL the SQL itself is read.
 * - Its public methods answer a caller outside the model (MUT-8 "Who can reach a method"): made protected, a
 *   direct call goes Model::__call to the query builder, which has no such method (BadMethodCallException).
 */
class SoftDeletesTraitContractTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'p-soft-deletes';

    private const OWNER = 'u-sd-owner';

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => self::P, 'name' => 'Soft deletes']);
        IdentityUser::create([
            'record_id' => self::OWNER, 'partition_id' => self::P, 'username' => 'sd_owner',
            'email' => 'sd-owner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
    }

    public function test_a_deleting_listener_that_answers_false_cancels_the_soft_delete(): void
    {
        $note = $this->note();
        Note::deleting(static fn (): bool => false);

        $this->assertFalse($note->softDelete(), 'the soft delete answers that it did not happen');
        $this->assertFalse($this->storedDeleted($note), 'and the row is not deleted');
    }

    public function test_every_deleted_listener_runs_whatever_an_earlier_one_answers(): void
    {
        $note = $this->note();
        $calls = 0;
        Note::deleted(static fn (): string => 'an answer');
        Note::deleted(static function () use (&$calls): void {
            $calls++;
        });

        $this->assertTrue($note->softDelete());
        $this->assertTrue($this->storedDeleted($note));
        $this->assertSame(1, $calls, 'the later deleted listener ran: the event does not stop at the first answer');
    }

    public function test_every_restored_listener_runs_whatever_an_earlier_one_answers(): void
    {
        $note = $this->note();
        $this->assertTrue($note->softDelete());
        $calls = 0;
        Note::restored(static fn (): string => 'an answer');
        Note::restored(static function () use (&$calls): void {
            $calls++;
        });

        $this->assertTrue($note->restore());
        $this->assertFalse($this->storedDeleted($note));
        $this->assertSame(1, $calls, 'the later restored listener ran: the event does not stop at the first answer');
    }

    public function test_force_delete_answers_the_delete_and_is_force_deleting_only_while_it_runs(): void
    {
        $note = $this->note();
        $during = null;
        Note::deleting(static function (Note $deleting) use (&$during): void {
            $during = $deleting->isForceDeleting();
        });

        $this->assertTrue($note->forceDelete(), "the delete's own answer");
        $this->assertTrue($during, 'force deleting while its listeners run');
        $this->assertFalse($note->isForceDeleting(), 'and not after it');
        $this->assertNull(DB::table('notes')->where('record_id', $note->record_id)->first(), 'the row is gone');
    }

    public function test_the_re_read_asks_for_no_lock_and_the_locked_read_asks_for_one(): void
    {
        $note = $this->note();

        $this->assertSame([], $this->locksAsked(function () use ($note): void {
            $this->assertNotNull($note->freshIfLive());
        }), 'freshIfLive(): no lock');
        $this->assertSame([['notes', true]], $this->locksAsked(function () use ($note): void {
            DB::transaction(function () use ($note): void {
                $this->assertNotNull($note->lockIfLive());
            });
        }), 'lockIfLive(): one read, of notes, FOR UPDATE');
    }

    public function test_its_public_methods_answer_a_caller_outside_the_model(): void
    {
        $live = $this->note('Live');
        $gone = $this->note('Gone');
        $this->assertTrue($gone->softDelete());
        $ids = [$live->record_id, $gone->record_id];
        sort($ids);

        $with = $this->onlyNotDeletedScope();
        $this->assertSame($with, (new Note)->scopeWithDeleted($with));
        $this->assertSame($ids, self::ids($with), 'withDeleted: the soft-deleted note too');
        $only = $this->onlyNotDeletedScope();
        $this->assertSame($only, (new Note)->scopeOnlyDeleted($only));
        $this->assertSame([$gone->record_id], self::ids($only), 'onlyDeleted: the soft-deleted note alone');
        $this->assertSame([$live->record_id], self::ids($this->onlyNotDeletedScope()), 'the scope hides it otherwise');

        $probe = new Note;
        $probe->initializeSoftDeletes(); // a second time: it ran when the model was made
        $this->assertSame('boolean', $probe->getCasts()['deleted']);
        $this->assertSame(['deleted'], array_values(array_filter($probe->getFillable(), static fn (string $f): bool => $f === 'deleted')), 'fillable once, however often it runs');
    }

    /** Note's query with its notDeleted scope and no other global scope, limited to this test's notes. */
    private function onlyNotDeletedScope(): Builder
    {
        $others = array_values(array_diff(array_keys((new Note)->getGlobalScopes()), ['notDeleted']));

        return Note::query()->withoutGlobalScopes($others)->where('partition_id', self::P);
    }

    /** @return list<string> */
    private static function ids(Builder $query): array
    {
        return $query->orderBy('record_id')->pluck('record_id')->all();
    }

    /**
     * The locks the queries of $act asked for: [table, lock] (true: FOR UPDATE).
     *
     * @return list<array{0: mixed, 1: mixed}>
     */
    private function locksAsked(callable $act): array
    {
        $connection = DB::connection();
        if ($connection->getDriverName() === 'mysql') {
            $locks = new \ArrayObject;
            $on = true;
            DB::listen(static function (QueryExecuted $query) use ($locks, &$on): void {
                $sql = strtolower($query->sql);
                if ($on && str_starts_with($sql, 'select') && str_ends_with($sql, 'for update')
                    && preg_match('/ from `([^`]+)`/', $sql, $m) === 1) {
                    $locks[] = [$m[1], true];
                }
            });
            try {
                $act();
            } finally {
                $on = false;
            }

            return array_values($locks->getArrayCopy());
        }

        $this->assertSame('sqlite', $connection->getDriverName());
        $grammar = $connection->getQueryGrammar();
        $locks = new \ArrayObject;
        $connection->setQueryGrammar(new class($connection, $locks) extends SQLiteGrammar
        {
            /** @param \ArrayObject<int, array{0: mixed, 1: mixed}> $locks */
            public function __construct(Connection $connection, private \ArrayObject $locks)
            {
                parent::__construct($connection);
            }

            /**
             * @param  bool|string  $value
             * @return string
             */
            protected function compileLock(QueryBuilder $query, $value)
            {
                $this->locks[] = [$query->from, $value];

                return parent::compileLock($query, $value);
            }
        });
        try {
            $act();
        } finally {
            $connection->setQueryGrammar($grammar);
        }

        return array_values($locks->getArrayCopy());
    }

    private function note(string $title = 'Soft deletes'): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::P, 'created_by' => self::OWNER,
            'title' => $title, 'content' => 'body', 'is_public' => false,
        ])->save();

        return $note;
    }

    private function storedDeleted(Note $note): bool
    {
        return (bool) DB::table('notes')->where('record_id', $note->record_id)->value('deleted');
    }
}
