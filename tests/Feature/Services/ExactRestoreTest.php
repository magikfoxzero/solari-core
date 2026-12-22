<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The exact restore (the owner's answer W4-10, 2026-12-05: "a restored record gets back the links
 * the delete removed along with it"; CORE-RESTORE, 2026-12-06; coverage/core.md CORE-47): a
 * record's restore brings back exactly what its deletion took - its shares, tag links and
 * relationship rows - and nothing removed before the deletion or separately after it; the archive
 * keeps to it (a row a restorable deletion took is not archived on its own; a record goes to the
 * archive with what its deletion took). Notes are the record (Shareable, HasUnifiedRelationships,
 * HasTags); the children of a cascade are SoftDeleteCascadePropertyTest's, the relationship routes
 * RelationshipGraphPropertyTest's.
 *
 * Before 2026-12-06 nothing was recorded: a restored note got back no share, tag or relationship
 * row (CORE-REL's F3).
 */
class ExactRestoreTest extends TestCase
{
    use RefreshDatabase;

    private const PART = 'part-exact-restore-0000-00000000000a';

    /** @var array<string, IdentityUser> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::PART, 'name' => 'Exact restore']);
        foreach (['owner', 'reader', 'other', 'revoker'] as $name) {
            $user = new IdentityUser;
            $user->forceFill([
                'record_id' => (string) Str::uuid(),
                'partition_id' => self::PART,
                'username' => "exact_{$name}",
                'email' => "exact_{$name}@example.com",
                'password_hash' => 'password',
                'is_active' => true,
                'is_system_user' => false,
            ])->save();
            $this->users[$name] = $user;
        }
    }

    private function note(string $title): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::PART,
            'created_by' => $this->users['owner']->record_id,
            'title' => $title,
            'content' => "{$title} body",
            'is_public' => false,
        ])->save();

        return $note;
    }

    private function deletedNote(Note $note): Note
    {
        return Note::withoutGlobalScopes()->findOrFail($note->record_id);
    }

    private function share(Note $note, string $user, bool $revoked): string
    {
        $id = (string) Str::uuid();
        DB::table('record_shares')->insert([
            'record_id' => $id,
            'shareable_type' => $note->getMorphClass(),
            'shareable_id' => $note->record_id,
            'shared_with_user_id' => $this->users[$user]->record_id,
            'permission' => 'read',
            'shared_by' => $this->users['owner']->record_id,
            'partition_id' => self::PART,
            'created_by' => $this->users['owner']->record_id,
            'deleted' => $revoked,
            'deleted_by' => $revoked ? $this->users['revoker']->record_id : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function tag(string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('tags')->insert(['record_id' => $id, 'name' => $name, 'partition_id' => self::PART,
            'created_by' => $this->users['owner']->record_id, 'deleted' => false, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function link(Note $from, Note $to): string
    {
        return (string) $from->attachEntity($to, 'related_to', [], ['created_by' => $this->users['owner']->record_id])->record_id;
    }

    /** @return array{deleted: bool, deleted_by: string|null} */
    private static function shareRow(string $id): array
    {
        $row = DB::table('record_shares')->where('record_id', $id)->first();

        return ['deleted' => (bool) $row->deleted, 'deleted_by' => $row->deleted_by === null ? null : (string) $row->deleted_by];
    }

    private static function rowDeleted(string $id): bool
    {
        return (bool) DB::table('entity_relationships')->where('record_id', $id)->value('deleted');
    }

    #[Test]
    public function test_a_restore_brings_back_the_shares_its_deletion_took_and_not_a_revoked_one(): void
    {
        $note = $this->note('shared');
        $live = $this->share($note, 'reader', false);
        $revoked = $this->share($note, 'other', true);

        $note->delete();
        $this->assertTrue(self::shareRow($live)['deleted']);
        $this->assertSame(['deleted' => true, 'deleted_by' => $this->users['revoker']->record_id], self::shareRow($revoked),
            'a share revoked before keeps its revoker');

        $this->assertTrue($this->deletedNote($note)->restore());
        $this->assertSame(['deleted' => false, 'deleted_by' => null], self::shareRow($live), 'the share the deletion took is back');
        $this->assertSame(['deleted' => true, 'deleted_by' => $this->users['revoker']->record_id], self::shareRow($revoked),
            'the share revoked before stays revoked');
        $this->assertSame(0, DB::table(DeletionLedger::TABLE)->whereIn('member_id', [$note->record_id, $live, $revoked])->count(),
            'nothing is held after the restore');
    }

    #[Test]
    public function test_a_restore_brings_back_the_tag_links_its_deletion_took_and_not_a_detached_one(): void
    {
        $note = $this->note('tagged');
        [$kept, $dropped] = [$this->tag('kept'), $this->tag('dropped')];
        $note->attachTag($kept, $this->users['owner']->record_id);
        $note->attachTag($dropped, $this->users['owner']->record_id);
        $note->detachTag($dropped, $this->users['owner']->record_id);

        $note->delete();
        $this->assertSame([], $this->deletedNote($note)->tagIds());

        $this->assertTrue($this->deletedNote($note)->restore());
        $this->assertSame([$kept], Note::query()->findOrFail($note->record_id)->tagIds());
    }

    #[Test]
    public function test_a_restore_brings_back_its_rows_in_both_directions_and_not_an_unlinked_one(): void
    {
        [$a, $b, $c, $d] = [$this->note('a'), $this->note('b'), $this->note('c'), $this->note('d')];
        $out = $this->link($a, $b);
        $in = $this->link($c, $a);
        $gone = $this->link($a, $d);
        $a->detachEntity($d, 'related_to', $this->users['owner']->record_id);

        $a->delete();
        $this->assertTrue(self::rowDeleted($out) && self::rowDeleted($in) && self::rowDeleted($gone));

        $this->assertTrue($this->deletedNote($a)->restore());
        $this->assertFalse(self::rowDeleted($out), 'a -> b is back');
        $this->assertFalse(self::rowDeleted($in), 'c -> a is back');
        $this->assertTrue(self::rowDeleted($gone), 'a -> d, unlinked before the deletion, stays unlinked');
    }

    #[Test]
    public function test_a_row_whose_other_end_is_deleted_after_waits_for_it(): void
    {
        [$a, $b] = [$this->note('a'), $this->note('b')];
        $row = $this->link($a, $b);

        $a->delete();
        Note::query()->findOrFail($b->record_id)->delete();
        $this->assertTrue($this->deletedNote($a)->restore());
        $this->assertTrue(self::rowDeleted($row), 'b is deleted: the row is not live');
        $this->assertSame(['notes', $b->record_id], DeletionLedger::takerOf(DB::connection(), 'entity_relationships', $row),
            'the row now waits for b');

        $this->assertTrue($this->deletedNote($b)->restore());
        $this->assertFalse(self::rowDeleted($row), 'back with b');
    }

    #[Test]
    public function test_a_row_whose_other_end_was_deleted_first_comes_back_with_the_last_restore(): void
    {
        [$a, $b] = [$this->note('a'), $this->note('b')];
        $row = $this->link($a, $b);

        $b->delete();
        Note::query()->findOrFail($a->record_id)->delete();
        // the row is b's deletion's: a's restore leaves it, b's brings it back
        $this->assertTrue($this->deletedNote($a)->restore());
        $this->assertTrue(self::rowDeleted($row));
        $this->assertTrue($this->deletedNote($b)->restore());
        $this->assertFalse(self::rowDeleted($row));
    }

    #[Test]
    public function test_a_row_whose_other_end_is_gone_stays_deleted(): void
    {
        [$a, $b] = [$this->note('a'), $this->note('b')];
        $row = $this->link($a, $b);

        $a->delete();
        Note::query()->findOrFail($b->record_id)->delete();
        DB::table('notes')->where('record_id', $b->record_id)->delete();   // b archived (gone for good)

        $this->assertTrue($this->deletedNote($a)->restore());
        $this->assertTrue(self::rowDeleted($row), 'no live row to a record that is gone');
        $this->assertNull(DeletionLedger::takerOf(DB::connection(), 'entity_relationships', $row), 'no deletion holds it now');
    }

    #[Test]
    public function test_a_second_deletion_takes_only_what_is_live_then(): void
    {
        [$a, $b, $c] = [$this->note('a'), $this->note('b'), $this->note('c')];
        $ab = $this->link($a, $b);
        $ac = $this->link($a, $c);

        $a->delete();
        $this->assertTrue($this->deletedNote($a)->restore());
        $a = Note::query()->findOrFail($a->record_id);
        $a->detachEntity($c, 'related_to', $this->users['owner']->record_id);
        $a->delete();
        $this->assertTrue($this->deletedNote($a)->restore());

        $this->assertFalse(self::rowDeleted($ab));
        $this->assertTrue(self::rowDeleted($ac), 'unlinked between the two deletions: not the second one\'s');
    }

    #[Test]
    public function test_the_archive_moves_a_deletion_out_with_what_it_took(): void
    {
        [$a, $b] = [$this->note('a'), $this->note('b')];
        $row = $this->link($a, $b);
        $share = $this->share($a, 'reader', false);
        $a->delete();

        $this->configureArchive(['notes' => true, 'entity_relationships' => true, 'record_shares' => true]);
        $service = app(ArchiveService::class);
        // the row and the share are held by a's deletion while a can be restored
        $this->assertSame(0, $service->archiveTable('entity_relationships', self::PART, true)->archived);
        $this->assertSame(0, $service->archiveTable('record_shares', self::PART, true)->archived);
        $this->assertTrue(self::rowDeleted($row), 'still in its table, deleted');

        // a goes with them, in one transaction
        $result = $service->archiveTable('notes', self::PART, true);
        $this->assertSame(3, $result->archived, $result->message);
        $this->assertNull(DB::table('entity_relationships')->where('record_id', $row)->first());
        $this->assertSame(1, DB::table('entity_relationships_archive')->where('original_record_id', $row)->count());
        $this->assertSame(1, DB::table('record_shares_archive')->where('original_record_id', $share)->count());
        $this->assertSame(0, DB::table(DeletionLedger::TABLE)->whereIn('member_id', [$a->record_id, $row, $share])->count(),
            'the archived rows\' entries are gone');
        $this->assertNotNull(DB::table('notes')->where('record_id', $b->record_id)->first(), 'b stays');
    }

    #[Test]
    public function test_a_row_a_restorable_deletion_took_is_not_archived_on_its_own(): void
    {
        [$a, $b] = [$this->note('a'), $this->note('b')];
        $row = $this->link($a, $b);
        $a->delete();

        // notes are not archived: a stays restorable, so its row stays in its table
        $this->configureArchive(['notes' => false, 'entity_relationships' => true]);
        $result = app(ArchiveService::class)->archiveTable('entity_relationships', self::PART, true);
        $this->assertSame([0, 1], [$result->archived, $result->skipped], $result->message);

        $this->assertTrue($this->deletedNote($a)->restore());
        $this->assertFalse(self::rowDeleted($row), 'the restore still brings it back');
    }

    #[Test]
    public function test_an_unlinked_row_is_archived_on_its_own(): void
    {
        [$a, $b] = [$this->note('a'), $this->note('b')];
        $row = $this->link($a, $b);
        $a->detachEntity($b, 'related_to', $this->users['owner']->record_id);

        $this->configureArchive(['entity_relationships' => true]);
        $result = app(ArchiveService::class)->archiveTable('entity_relationships', self::PART, true);
        $this->assertSame(1, $result->archived, $result->message);
        $this->assertSame(1, DB::table('entity_relationships_archive')->where('original_record_id', $row)->count());
    }

    #[Test]
    public function test_a_purged_record_holds_nothing_back(): void
    {
        [$a, $b] = [$this->note('a'), $this->note('b')];
        $row = $this->link($a, $b);
        $a->delete();

        $this->configureArchive(['notes' => true, 'entity_relationships' => true]);
        $service = app(ArchiveService::class);
        $this->assertTrue($service->gdprPurge('notes', $a->record_id)->success);
        $this->assertSame(0, DB::table(DeletionLedger::TABLE)->whereIn('member_id', [$a->record_id, $row])->count(),
            'no entry of the purged record, nor of what its deletion took');

        // and the link its deletion took went with it: a purged record's links do (W8A CORE-GDPR b, C-GDPR
        // 2026-12-22; until then the link stayed, to be archived on its own once no deletion held it)
        $this->assertSame(0, DB::table('entity_relationships')->where('record_id', $row)->count());
        $this->assertSame(0, $service->archiveTable('entity_relationships', self::PART, true)->archived);
    }

    /** @param array<string, bool> $tables table => enabled (no cascade, nothing scrubbed) */
    private function configureArchive(array $tables): void
    {
        $config = [];
        foreach ($tables as $table => $enabled) {
            $config[$table] = ['priority' => 2, 'enabled' => $enabled, 'cascade' => []];
        }
        config(['archive.tables' => $config, 'archive.chunk_delay_ms' => 0, 'archive.logging.enabled' => false]);
    }

    #[Test]
    public function test_relationship_rows_are_model_rows_restored_through_their_model(): void
    {
        // the ledger restores a member through the model that deleted it: EntityRelationship
        [$a, $b] = [$this->note('a'), $this->note('b')];
        $row = $this->link($a, $b);
        $a->delete();
        $entry = DB::table(DeletionLedger::TABLE)->where('member_id', $row)->first();
        $this->assertSame([EntityRelationship::class, 'notes', $a->record_id],
            [$entry->member_class, $entry->taken_by_table, $entry->taken_by_id]);
    }
}
