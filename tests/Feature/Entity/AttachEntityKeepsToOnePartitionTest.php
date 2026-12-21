<?php

namespace NewSolari\Core\Tests\Feature\Entity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * HasUnifiedRelationships::attachEntity()'s own partition check (multi-tenancy isolation, CORE-20): a
 * target model of another partition than the record's is refused with an InvalidArgumentException and
 * nothing is stored; a target of the same partition, a target model with no partition, and a target of the
 * same partition named by id are linked. A target named by id gets no check of its own: its callers check
 * it (RelationshipControllerTrait's validateRelationshipTargets(), ReferenceMaterialsPlugin's tags of the
 * material's partition). The routes refuse a cross-partition target before attachEntity()
 * (RelationshipRelinkAndPartitionTest), so the model check is reached only by code that calls
 * attachEntity() with a model; until 2026-12-21 (W8A CORE-MUT) no test reached it (BACKLOG "LOW,
 * follow-up (REVIEW-SCORE view 1"). Every link stored here joins two records of one partition
 * (REVIEW-COREMUT MEDIUM-1, 2026-12-21).
 */
class AttachEntityKeepsToOnePartitionTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'part-attach-00000-0000-00000000000a';

    private const B = 'part-attach-00000-0000-00000000000b';

    private string $by = '';

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::A, 'name' => 'Attach A']);
        IdentityPartition::create(['record_id' => self::B, 'name' => 'Attach B']);
        $user = new IdentityUser;
        $user->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::A,
            'username' => 'attach_owner',
            'email' => 'attach_owner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
            'is_system_user' => false,
        ])->save();
        $this->by = $user->record_id;
    }

    private function note(string $title, ?string $partition, bool $save = true): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $partition,
            'created_by' => $this->by,
            'title' => $title,
            'content' => "{$title} body",
            'is_public' => false,
        ]);
        if ($save) {
            $note->save();
        }

        return $note;
    }

    #[Test]
    public function test_a_target_of_another_partition_is_refused_and_nothing_is_stored(): void
    {
        $source = $this->note('attach source', self::A);
        $other = $this->note('attach other', self::B);

        try {
            $source->attachEntity($other, 'related_to', [], ['created_by' => $this->by]);
            $this->fail('a target of another partition was linked');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Cannot create relationship with entity from different partition', $e->getMessage());
        }
        $this->assertSame(0, DB::table('entity_relationships')->count());
    }

    #[Test]
    public function test_a_target_of_the_same_partition_is_linked_in_it(): void
    {
        $source = $this->note('attach source', self::A);
        $same = $this->note('attach same', self::A);

        $row = $source->attachEntity($same, 'related_to', [], ['created_by' => $this->by]);

        $this->assertSame([self::A, $same->record_id], [$row->partition_id, $row->target_id]);
        $this->assertSame(1, DB::table('entity_relationships')->where('partition_id', self::A)->count());
    }

    /** A target model whose partition_id is not set is not compared (only a set partition can differ). */
    #[Test]
    public function test_a_target_model_without_a_partition_is_linked(): void
    {
        $source = $this->note('attach source', self::A);
        $unpartitioned = $this->note('attach unpartitioned', null, save: false);

        $row = $source->attachEntity($unpartitioned, 'related_to', [], ['created_by' => $this->by]);

        $this->assertSame([self::A, $unpartitioned->record_id], [$row->partition_id, $row->target_id]);
    }

    /**
     * A target named by id has no model to compare, so the model check is not reached (reading a partition
     * off the id would fail): the target of the record's own partition is stored as named. attachEntity()
     * gives such a target no partition check of its own; its callers check it first (the routes:
     * RelationshipControllerTrait's validateRelationshipTargets(); reference materials' tags: their
     * partition's live tags only).
     */
    #[Test]
    public function test_a_target_named_by_id_is_linked_without_the_model_check(): void
    {
        $source = $this->note('attach source', self::A);
        $same = $this->note('attach same', self::A);

        $row = $source->attachEntity($same->record_id, 'related_to', [], ['created_by' => $this->by, 'target_type' => 'note']);

        $this->assertInstanceOf(EntityRelationship::class, $row);
        $this->assertSame([self::A, $same->record_id], [$row->partition_id, $row->target_id]);
    }
}
