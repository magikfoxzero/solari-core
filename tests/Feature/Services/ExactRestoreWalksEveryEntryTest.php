<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The exact restore (CORE-47) walks every entry a deletion took, past the ones it cannot bring back
 * (W8A CORE-MUT, 2026-12-21: DeletionLedger's bringBack() and taken() became method-restricted security
 * mutation targets): a relationship row that is gone, or live again (not through restore()), has its
 * entry forgotten; one whose other end is gone is forgotten, one whose other end was deleted on its own
 * is handed over to that end; and the rows after each still come back. A force delete is no recorded
 * deletion: its relationship rows are soft-deleted (HasUnifiedRelationships' deleting listener) and
 * nothing is written to the ledger. ExactRestoreTest has each case alone; here each is followed by a row
 * that must still come back, in the order the ledger took them.
 */
class ExactRestoreWalksEveryEntryTest extends TestCase
{
    use RefreshDatabase;

    private const PART = 'part-exwalk-0000-0000-00000000000a';

    private string $owner = '';

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::PART, 'name' => 'Exact restore walk']);
        $user = new IdentityUser;
        $user->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::PART,
            'username' => 'exact_walk_owner',
            'email' => 'exact_walk_owner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
            'is_system_user' => false,
        ])->save();
        $this->owner = $user->record_id;
    }

    private function note(string $title): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::PART,
            'created_by' => $this->owner,
            'title' => $title,
            'content' => "{$title} body",
            'is_public' => false,
        ])->save();

        return $note;
    }

    /** @return list<string> a's relationship rows to $to, in the order given */
    private function links(Note $a, array $to): array
    {
        return array_map(fn (Note $b): string => (string) $a->attachEntity($b, 'related_to', [], ['created_by' => $this->owner])->record_id, $to);
    }

    /** @return list<string> the relationship rows the deletion of $note took, in the order taken */
    private static function takenRows(Note $note): array
    {
        return DB::table(DeletionLedger::TABLE)->where('taken_by_table', 'notes')->where('taken_by_id', $note->record_id)
            ->where('member_table', DeletionLedger::RELATIONSHIPS)->orderBy('id')->pluck('member_id')->all();
    }

    private static function rowDeleted(string $id): ?bool
    {
        $value = DB::table('entity_relationships')->where('record_id', $id)->value('deleted');

        return $value === null ? null : (bool) $value;
    }

    private static function otherEnd(string $row, Note $a): string
    {
        $r = DB::table('entity_relationships')->where('record_id', $row)->first();

        return (string) ($r->source_id === $a->record_id ? $r->target_id : $r->source_id);
    }

    private static function deleted(Note $note): Note
    {
        return Note::withoutGlobalScopes()->findOrFail($note->record_id);
    }

    #[Test]
    public function test_a_row_gone_or_live_again_is_forgotten_and_the_next_still_comes_back(): void
    {
        $a = $this->note('a');
        $this->links($a, [$this->note('b'), $this->note('c'), $this->note('d')]);
        $a->delete();
        [$gone, $revived, $last] = self::takenRows($a);
        DB::table('entity_relationships')->where('record_id', $gone)->delete();                         // archived meanwhile
        DB::table('entity_relationships')->where('record_id', $revived)->update(['deleted' => false]);   // live again, not by restore()

        $this->assertTrue(self::deleted($a)->restore());

        $this->assertFalse(self::rowDeleted($last), 'the row after them comes back');
        $this->assertSame(0, DB::table(DeletionLedger::TABLE)->whereIn('member_id', [$gone, $revived, $last, $a->record_id])->count(),
            'their entries are forgotten');
    }

    #[Test]
    public function test_a_row_whose_end_is_gone_or_deleted_is_forgotten_or_handed_over_and_the_next_still_comes_back(): void
    {
        $a = $this->note('a');
        $this->links($a, [$this->note('b'), $this->note('c'), $this->note('d')]);
        $a->delete();
        [$first, $second, $third] = self::takenRows($a);
        DB::table('notes')->where('record_id', self::otherEnd($first, $a))->delete();                   // gone (archived)
        Note::query()->findOrFail(self::otherEnd($second, $a))->delete();                               // deleted on its own, after

        $this->assertTrue(self::deleted($a)->restore());

        $this->assertSame([true, true, false], [self::rowDeleted($first), self::rowDeleted($second), self::rowDeleted($third)]);
        $this->assertNull(DeletionLedger::takerOf(DB::connection(), DeletionLedger::RELATIONSHIPS, $first), 'an end gone: no deletion holds it');
        $this->assertSame(['notes', self::otherEnd($second, $a)], DeletionLedger::takerOf(DB::connection(), DeletionLedger::RELATIONSHIPS, $second),
            'handed over to the end deleted on its own');
    }

    #[Test]
    public function test_a_force_delete_soft_deletes_the_rows_and_records_nothing(): void
    {
        $a = $this->note('a');
        [$row] = $this->links($a, [$this->note('b')]);

        $this->assertTrue((bool) $a->forceDelete());

        $this->assertNull(DB::table('notes')->where('record_id', $a->record_id)->value('record_id'));
        $this->assertTrue(self::rowDeleted($row));
        $this->assertSame(0, DB::table(DeletionLedger::TABLE)->count());
    }
}
