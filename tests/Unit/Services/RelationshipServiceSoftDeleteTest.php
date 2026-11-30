<?php

namespace NewSolari\Core\Tests\Unit\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Services\RelationshipService;
use NewSolari\Identity\Models\IdentityPartition;
use Tests\TestCase;

/**
 * RelationshipService::delete() and getStatistics() still used EntityRelationshipHistory, the
 * archive model removed in 2025-12 when relationships became soft-deleted rows ("Replace archive
 * tables with soft delete pattern"): delete() soft-deleted the row and then died with a TypeError
 * on its declared return type, and getStatistics() died on the missing class (PHPStan level 0,
 * 2026-11-29). Both now work on the soft-delete column.
 */
class RelationshipServiceSoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    private const P1 = 'part-relsvc-0000-0000-000000000001';

    private const P2 = 'part-relsvc-0000-0000-000000000002';

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::P1, 'name' => 'Relationship service 1']);
        IdentityPartition::create(['record_id' => self::P2, 'name' => 'Relationship service 2']);
    }

    private function relationship(string $partition, string $type = 'linked'): string
    {
        $id = (string) Str::uuid();
        DB::table('entity_relationships')->insert([
            'record_id' => $id,
            'source_type' => 'note',
            'source_id' => (string) Str::uuid(),
            'target_type' => 'note',
            'target_id' => (string) Str::uuid(),
            'relationship_type' => $type,
            'partition_id' => $partition,
            'deleted' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_delete_soft_deletes_the_row_and_returns_true(): void
    {
        $id = $this->relationship(self::P1);

        $result = app(RelationshipService::class)->delete($id, ['partition_id' => self::P1, 'deleted_by' => 'tester']);

        $this->assertTrue($result);
        $this->assertDatabaseHas('entity_relationships', ['record_id' => $id, 'deleted' => true]);
        $this->assertNull(EntityRelationship::where('record_id', $id)->first(), 'the default scope hides it');
    }

    public function test_get_statistics_counts_live_and_soft_deleted_relationships_per_partition(): void
    {
        $service = app(RelationshipService::class);
        $this->relationship(self::P1, 'linked');
        $this->relationship(self::P1, 'parent');
        $gone = $this->relationship(self::P1, 'linked');
        $this->relationship(self::P2, 'linked');
        $service->delete($gone, ['deleted_by' => 'tester']);

        $p1 = $service->getStatistics(self::P1);
        $this->assertSame(2, $p1['total_relationships']);
        $this->assertSame(1, $p1['total_deleted']);
        $this->assertEquals(['linked' => 1, 'parent' => 1], $p1['by_type']);

        $all = $service->getStatistics();
        $this->assertSame(3, $all['total_relationships']);
        $this->assertSame(1, $all['total_deleted']);
    }
}
