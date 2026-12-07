<?php

namespace NewSolari\Core\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Notes\Models\Note;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Removing one relationship soft-deletes its row (CORE-6, coverage/core.md CORE-55). The case of
 * tests/Unit/Services/RelationshipServiceSoftDeleteTest, moved onto the code that removes a
 * relationship now: that test called RelationshipService::delete(), and the service, which no
 * route, command, job, module or SPA call used, went with the type registry (C-99..C-102). The
 * route DELETE /api/<x>/{id}/relationships/{rel} (RelationshipControllerTrait::deleteRelationship)
 * keeps the row with deleted = true; the default scope hides it, the entity's list leaves it out,
 * and the entity's other links stay. (Its other case, RelationshipService::getStatistics(), has no
 * successor: nothing asked for per-partition relationship counts.)
 */
class RelationshipSoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'part-relsoft-0000-0000-00000000000a';

    private IdentityUser $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        IdentityPartition::create(['record_id' => self::A, 'name' => 'Relationship soft delete']);

        $this->owner = new IdentityUser;
        $this->owner->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::A,
            'username' => 'relsoft_owner',
            'email' => 'relsoft_owner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
            'is_system_user' => false,
        ])->save();
        DB::table('identity_user_partitions')->insert(['user_id' => $this->owner->record_id, 'partition_id' => self::A]);

        $group = Group::create(['record_id' => (string) Str::uuid(), 'name' => 'Members', 'partition_id' => self::A, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $group->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(),
                'name' => "notes.{$action}",
                'permission_type' => 'entity',
                'entity_type' => 'notes',
            ])->record_id);
        }
        $group->addUser($this->owner->record_id);
        app(\NewSolari\Core\Contracts\PartitionAppServiceContract::class)->initializeDefaults(self::A, true);
    }

    private function note(string $title): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::A,
            'created_by' => $this->owner->record_id,
            'title' => $title,
            'content' => "{$title} body",
            'is_public' => false,
        ])->save();

        return $note;
    }

    private function asOwner(): self
    {
        $guard = Auth::guard();
        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        }

        return $this->authenticateAs($this->owner, self::A);
    }

    #[Test]
    public function test_removing_a_relationship_soft_deletes_its_row_and_hides_it(): void
    {
        $a = $this->note('soft a');
        $b = $this->note('soft b');
        $c = $this->note('soft c');
        $url = "/api/notes/{$a->record_id}/relationships";

        $gone = $this->asOwner()->postJson($url, ['target_type' => 'note', 'target_id' => $b->record_id, 'relationship_type' => 'related_to'])
            ->assertStatus(201)->json('result.record_id');
        $kept = $this->asOwner()->postJson($url, ['target_type' => 'note', 'target_id' => $c->record_id, 'relationship_type' => 'related_to'])
            ->assertStatus(201)->json('result.record_id');
        $this->assertIsString($gone);
        $this->assertIsString($kept);

        $this->asOwner()->deleteJson("{$url}/{$gone}")->assertOk()->assertJsonPath('value', true);

        $this->assertDatabaseHas('entity_relationships', ['record_id' => $gone, 'deleted' => true]);
        $this->assertDatabaseHas('entity_relationships', ['record_id' => $kept, 'deleted' => false]);
        $this->assertNull(EntityRelationship::where('record_id', $gone)->first(), 'the default scope hides it');
        $this->assertNotNull(EntityRelationship::where('record_id', $kept)->first());

        $listed = $this->asOwner()->getJson($url)->assertOk()->json('result.relationships');
        $this->assertIsArray($listed);
        $this->assertSame([$kept], array_values(array_map(fn (array $r): string => (string) $r['record_id'], $listed)), 'the list leaves it out');
    }
}
