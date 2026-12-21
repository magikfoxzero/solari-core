<?php

namespace NewSolari\Core\Tests\Feature\Entity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What HasUnifiedRelationships::attachEntity() takes from its inputs before it stores a link (CORE-20):
 * a target named by id needs a non-empty target_type; the signed-in user is the creator, the
 * created_by option only when no one is signed in, and with neither the link is refused; the record's
 * own partition is the link's, the partition_id option only for a record without one; and a second
 * attach of the same pair (either direction) updates the one row: the subtype, metadata, priority and
 * primary flag it names, keeping the stored ones it leaves out. Until 2026-12-21 (W8A CORE-MUT) these
 * outcomes went unchecked (the routes always pass a target_type and created_by: BACKLOG "LOW,
 * follow-up (REVIEW-SCORE view 1"). Every link stored here joins two records of one partition
 * (REVIEW-COREMUT MEDIUM-1, 2026-12-21).
 */
class AttachEntityResolvesItsInputsTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'part-attin-0000-0000-00000000000a';

    private const B = 'part-attin-0000-0000-00000000000b';

    private IdentityUser $owner;

    private IdentityUser $other;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::A, 'name' => 'Attach inputs A']);
        IdentityPartition::create(['record_id' => self::B, 'name' => 'Attach inputs B']);
        $this->owner = $this->user('attin_owner');
        $this->other = $this->user('attin_other');
    }

    private function user(string $name): IdentityUser
    {
        $user = new IdentityUser;
        $user->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::A,
            'username' => $name,
            'email' => "{$name}@example.com",
            'password_hash' => 'password',
            'is_active' => true,
            'is_system_user' => false,
        ])->save();

        return $user;
    }

    private function note(string $title, ?string $partition, bool $save = true): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $partition,
            'created_by' => $this->owner->record_id,
            'title' => $title,
            'content' => "{$title} body",
            'is_public' => false,
        ]);
        if ($save) {
            $note->save();
        }

        return $note;
    }

    /** @param  array<string, mixed>  $options */
    private function refused(Note $source, string|Note $target, array $options, string $message): void
    {
        try {
            $source->attachEntity($target, 'related_to', [], $options);
            $this->fail("linked, though it should be refused with: {$message}");
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame(0, DB::table('entity_relationships')->count(), 'a refused link stores nothing');
    }

    #[Test]
    public function test_a_target_named_by_id_without_a_type_is_refused(): void
    {
        $source = $this->note('attach source', self::A);
        $target = $this->note('attach target', self::A);
        $message = 'target_type must be provided when entity is an ID';

        $this->refused($source, $target->record_id, ['created_by' => $this->owner->record_id], $message);
        $this->refused($source, $target->record_id, ['created_by' => $this->owner->record_id, 'target_type' => ''], $message);
    }

    #[Test]
    public function test_the_signed_in_user_is_the_creator_over_the_option(): void
    {
        $source = $this->note('attach source', self::A);
        $target = $this->note('attach target', self::A);
        $this->actingAs($this->owner);

        $row = $source->attachEntity($target, 'related_to', [], ['created_by' => $this->other->record_id]);

        $this->assertSame($this->owner->record_id, $row->created_by);
        $this->assertSame($this->owner->record_id, DB::table('entity_relationships')->where('record_id', $row->record_id)->value('created_by'));
    }

    #[Test]
    public function test_with_no_one_signed_in_and_no_creator_named_the_link_is_refused(): void
    {
        $source = $this->note('attach source', self::A);
        $target = $this->note('attach target', self::A);

        $this->refused($source, $target, [], 'created_by is required but could not be determined from Auth::id() or options');
    }

    #[Test]
    public function test_the_records_own_partition_is_the_links_over_the_option(): void
    {
        // each link joins two records of one partition: $target is A's, as $source is; $targetB is B's, the
        // partition the option names for the record without one
        $source = $this->note('attach source', self::A);
        $target = $this->note('attach target', self::A);
        $targetB = $this->note('attach target in B', self::B);
        $unpartitioned = $this->note('attach unpartitioned source', null, save: false);

        $own = $source->attachEntity($target->record_id, 'related_to', [], [
            'created_by' => $this->owner->record_id, 'target_type' => 'note', 'partition_id' => self::B,
        ]);
        $named = $unpartitioned->attachEntity($targetB->record_id, 'related_to', [], [
            'created_by' => $this->owner->record_id, 'target_type' => 'note', 'partition_id' => self::B,
        ]);

        $this->assertSame(self::A, $own->partition_id, 'a record with a partition links in it, whatever the option says');
        $this->assertSame(self::B, $named->partition_id, 'a record without one links in the partition the option names');
    }

    #[Test]
    public function test_a_second_attach_of_the_pair_updates_the_one_row_and_keeps_what_it_leaves_out(): void
    {
        $a = $this->note('attach a', self::A);
        $b = $this->note('attach b', self::A);
        $first = $a->attachEntity($b, 'related_to', ['k' => 1], [
            'created_by' => $this->owner->record_id, 'relationship_subtype' => 's1', 'priority' => 1, 'is_primary' => true,
        ]);

        // the reverse direction finds the same row (a link is one bidirectional row) and takes what it names
        $second = $b->attachEntity($a, 'related_to', ['k' => 2], [
            'created_by' => $this->other->record_id, 'relationship_subtype' => 's2', 'priority' => 5, 'is_primary' => false,
        ]);
        $this->assertSame($first->record_id, $second->record_id);
        $this->assertSame(1, DB::table('entity_relationships')->count());
        $this->assertSame(['s2', ['k' => 2], 5, false, $this->other->record_id],
            [$second->relationship_subtype, $second->metadata, $second->priority, $second->is_primary, $second->updated_by]);

        // naming nothing keeps what is stored (empty metadata included)
        $third = $a->attachEntity($b, 'related_to', [], ['created_by' => $this->owner->record_id]);
        $this->assertSame($first->record_id, $third->record_id);
        $this->assertSame(1, DB::table('entity_relationships')->count());
        $this->assertSame(['s2', ['k' => 2], 5, false, $this->owner->record_id],
            [$third->relationship_subtype, $third->metadata, $third->priority, $third->is_primary, $third->updated_by]);
    }
}
