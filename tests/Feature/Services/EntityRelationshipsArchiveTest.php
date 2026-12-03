<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Services\ArchiveService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A deleted relationship row without a creator is archived (FIXUP-4, 2026-12-02; ArchiveTablesFitTest's
 * KNOWN entry, found by FIXUP-2). entity_relationships.created_by is nullable (its foreign key to
 * identity_users nulls it when the user goes) but create_core_tables made the archive's column NOT
 * NULL: every such row failed to archive (counted failed, left in its table). The migration
 * 2026_12_02_000100_entity_relationships_archive_created_by_nullable makes it nullable.
 */
class EntityRelationshipsArchiveTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_a_deleted_relationship_without_a_creator_is_archived(): void
    {
        config(['archive.enabled' => true, 'archive.chunk_delay_ms' => 0, 'archive.logging.enabled' => false]);
        $now = now()->format('Y-m-d H:i:s');
        DB::table('identity_partitions')->insert(['record_id' => 'partition-rel-archive', 'name' => 'Relationship archive',
            'is_active' => true, 'deleted' => false, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('entity_relationships')->insert([
            'record_id' => 'rel-archive-no-creator', 'source_type' => 'note', 'source_id' => 'note-a',
            'target_type' => 'task', 'target_id' => 'task-b', 'relationship_type' => 'related',
            'partition_id' => 'partition-rel-archive', 'created_by' => null, 'updated_by' => null,
            'deleted' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $result = app(ArchiveService::class)->archiveTable('entity_relationships', null, true);

        $this->assertSame([1, 0], [$result->archived, $result->failed], $result->message);
        $this->assertSame(0, DB::table('entity_relationships')->count());
        $archived = DB::table('entity_relationships_archive')->where('original_record_id', 'rel-archive-no-creator')->first();
        $this->assertNotNull($archived, 'the row is in the archive');
        $this->assertNull($archived->created_by);
        $this->assertSame('partition-rel-archive', $archived->partition_id);
    }
}
