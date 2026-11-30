<?php

namespace NewSolari\Core\Tests\Feature\Http;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Entity\Models\RecordShare;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * RelationshipControllerTrait checks the record, not just the partition, for every entity type
 * that exposes /api/<type>/{id}/relationships (the gateway routes them all to core).
 *
 * Reproduced 2026-11-29: a read-only user got 403 on a private note but
 * GET /api/notes/{id}/relationships returned that note and the full content of another private
 * note it linked to; a member linked her own note to someone else's private note and then read it
 * through her own note's relationships.
 */
class RelationshipRecordAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PARTITION = 'part-relacc-0000-0000-000000000001';

    private IdentityUser $owner;

    private IdentityUser $reader;

    /**
     * route prefix => [model class, permission prefix, attributes]. The attributes put a
     * per-record marker ("{{M}}") in a field the response would show.
     */
    private function types(): array
    {
        return [
            'notes' => [\NewSolari\Notes\Models\Note::class, 'notes', ['title' => '{{M}}', 'content' => '{{M}} body']],
            'people' => [\NewSolari\People\Models\Person::class, 'people', ['first_name' => '{{M}}', 'last_name' => 'Doe']],
            'places' => [\NewSolari\Places\Models\Place::class, 'places', ['name' => '{{M}}']],
            'events' => [\NewSolari\Events\Models\Event::class, 'events', ['title' => '{{M}}', 'start_date' => '2026-01-01 10:00:00', 'end_date' => '2026-01-01 11:00:00']],
            'entities' => [\NewSolari\Entities\Models\Entity::class, 'entities', ['name' => '{{M}}']],
            'tasks' => [\NewSolari\Tasks\Models\Task::class, 'tasks', ['title' => '{{M}}']],
            'files' => [\NewSolari\Files\Models\File::class, 'files', [
                'original_filename' => '{{M}}.txt', 'storage_path' => 'x/{{M}}.txt', 'storage_disk' => 'local',
                'mime_type' => 'text/plain', 'file_extension' => 'txt', 'file_type' => 'document', 'file_size' => 1,
                'file_hash' => '{{H}}', 'uploaded_by' => '{{OWNER}}',
            ]],
            'folders' => [\NewSolari\Folders\Models\Folder::class, 'folders', ['name' => '{{M}}', 'path' => '/{{M}}']],
            'blocknotes' => [\NewSolari\BlockNotes\Models\BlockNote::class, 'blocknotes', ['title' => '{{M}}', 'content' => '[]', 'current_hash' => '{{H}}']],
            'receipts' => [\NewSolari\Receipts\Models\Receipt::class, 'receipts', ['title' => '{{M}}', 'processing_status' => 'pending']],
            'prompts' => [\NewSolari\Prompts\Models\Prompt::class, 'prompts', ['name' => '{{M}}', 'prompt_text' => '{{M}} text']],
            'hypotheses' => [\NewSolari\Hypotheses\Models\Hypothesis::class, 'hypotheses', ['name' => '{{M}}']],
            'motives' => [\NewSolari\Motives\Models\Motive::class, 'motives', ['name' => '{{M}}']],
            'reference-materials' => [\NewSolari\ReferenceMaterials\Models\ReferenceMaterial::class, 'reference_materials', ['title' => '{{M}}']],
            'inventory-objects' => [\NewSolari\InventoryObjects\Models\InventoryObject::class, 'inventory_objects', ['name' => '{{M}}']],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        IdentityPartition::create(['record_id' => self::PARTITION, 'name' => 'Relationship access']);

        $this->owner = $this->member('relacc_owner');
        $this->reader = $this->member('relacc_reader');

        // Both may read, create, update and delete every type: only record-level access differs.
        $group = Group::create([
            'record_id' => (string) Str::uuid(),
            'name' => 'Members',
            'partition_id' => self::PARTITION,
            'is_active' => true,
        ]);
        foreach ($this->types() as [, $prefix]) {
            foreach (['read', 'create', 'update', 'delete'] as $action) {
                $permission = Permission::create([
                    'record_id' => (string) Str::uuid(),
                    'name' => "{$prefix}.{$action}",
                    'permission_type' => 'entity',
                    'entity_type' => $prefix,
                ]);
                $group->assignPermission($permission->record_id);
            }
        }
        $group->addUser($this->owner->record_id);
        $group->addUser($this->reader->record_id);

        if (class_exists(\NewSolari\Identity\Services\PartitionAppService::class)) {
            app(\NewSolari\Identity\Services\PartitionAppService::class)->initializeDefaults(self::PARTITION, true);
        }
    }

    private function member(string $username): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::PARTITION,
            'username' => $username,
            'email' => "{$username}@example.com",
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        DB::table('identity_user_partitions')->insert(['user_id' => $user->record_id, 'partition_id' => self::PARTITION]);

        return $user;
    }

    private function make(string $type, string $marker, bool $public, ?IdentityUser $by = null): Model
    {
        [$class, , $attributes] = $this->types()[$type];
        $by ??= $this->owner;
        $attributes = array_map(fn ($v) => is_string($v)
            ? str_replace(['{{M}}', '{{H}}', '{{OWNER}}'], [$marker, hash('sha256', $marker), $by->record_id], $v)
            : $v, $attributes);

        $record = new $class;
        $record->forceFill($attributes + [
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::PARTITION,
            'created_by' => $by->record_id,
            'is_public' => $public,
        ]);
        $record->save();

        return $record->fresh();
    }

    private function link(Model $from, Model $to): EntityRelationship
    {
        return $from->attachEntity($to, 'related_to', [], ['created_by' => $this->owner->record_id]);
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, self::PARTITION);
    }

    public function test_a_private_records_relationships_are_not_readable_by_other_members(): void
    {
        foreach (array_keys($this->types()) as $type) {
            $private = $this->make($type, "PRIVATE-SOURCE-{$type}", false);
            $other = $this->make($type, "PRIVATE-LINKED-{$type}", false);
            $this->link($private, $other);

            foreach (["/api/{$type}/{$private->record_id}/relationships", "/api/{$type}/{$private->record_id}/relationships/by-type"] as $url) {
                $response = $this->as($this->reader)->getJson($url);
                $this->assertSame(403, $response->status(), "{$type}: GET {$url} as a member who may not read the record");
                $this->assertStringNotContainsString('PRIVATE-', $response->getContent(), "{$type}: {$url} leaked a private record");

                $this->as($this->owner)->getJson($url)->assertOk();
            }
        }
    }

    public function test_a_linked_record_the_caller_may_not_read_is_returned_as_type_and_id_only(): void
    {
        foreach (array_keys($this->types()) as $type) {
            $public = $this->make($type, "PUBLIC-SOURCE-{$type}", true);
            $private = $this->make($type, "PRIVATE-LINKED-{$type}", false);
            $readable = $this->make($type, "PUBLIC-LINKED-{$type}", true);
            $toPrivate = $this->link($public, $private);
            $toReadable = $this->link($public, $readable);

            $response = $this->as($this->reader)->getJson("/api/{$type}/{$public->record_id}/relationships");
            $response->assertOk();
            $this->assertStringNotContainsString("PRIVATE-LINKED-{$type}", $response->getContent(), "{$type}: list leaked the private linked record");
            $rows = collect($response->json('result.relationships'))->keyBy('record_id');
            $this->assertSame($private->record_id, $rows[$toPrivate->record_id]['target_id'] ?? null, "{$type}: the link itself stays (type + id)");
            $this->assertTrue(array_key_exists('target', $rows[$toPrivate->record_id] ?? []) && $rows[$toPrivate->record_id]['target'] === null,
                "{$type}: private end has no attributes");
            $this->assertSame($readable->record_id, $rows[$toReadable->record_id]['target']['record_id'] ?? null, "{$type}: a readable end is returned in full");

            $byType = $this->as($this->reader)->getJson("/api/{$type}/{$public->record_id}/relationships/by-type");
            $byType->assertOk();
            $this->assertStringNotContainsString("PRIVATE-LINKED-{$type}", $byType->getContent(), "{$type}: by-type leaked the private linked record");

            // the linked record's own listing, as target: the private end there is itself (403)
            $this->as($this->reader)->getJson("/api/{$type}/{$private->record_id}/relationships")->assertStatus(403);

            // the owner sees everything
            $this->assertStringContainsString("PRIVATE-LINKED-{$type}",
                $this->as($this->owner)->getJson("/api/{$type}/{$public->record_id}/relationships")->getContent(), "{$type}: owner");

            // a live share makes the end readable; a revoked one does not
            $share = RecordShare::create([
                'record_id' => (string) Str::uuid(),
                'shareable_type' => $private->getMorphClass(),
                'shareable_id' => $private->record_id,
                'shared_with_user_id' => $this->reader->record_id,
                'permission' => 'read',
                'shared_by' => $this->owner->record_id,
                'partition_id' => self::PARTITION,
                'created_by' => $this->owner->record_id,
            ]);
            $this->assertStringContainsString("PRIVATE-LINKED-{$type}",
                $this->as($this->reader)->getJson("/api/{$type}/{$public->record_id}/relationships")->getContent(), "{$type}: shared end");
            $share->forceFill(['deleted' => true])->save();
            $this->assertStringNotContainsString("PRIVATE-LINKED-{$type}",
                $this->as($this->reader)->getJson("/api/{$type}/{$public->record_id}/relationships")->getContent(), "{$type}: revoked share");
        }
    }

    public function test_a_member_cannot_link_her_record_to_one_she_may_not_read(): void
    {
        foreach (array_keys($this->types()) as $type) {
            $mine = $this->make($type, "READER-OWN-{$type}", false, $this->reader);
            // a type without a morph alias (prompts) cannot be a target: link it to notes
            $targetType = Relation::getMorphedModel($mine->getMorphClass()) ? $type : 'notes';
            $private = $this->make($targetType, "PRIVATE-TARGET-{$type}", false);
            $public = $this->make($targetType, "PUBLIC-TARGET-{$type}", true);
            $body = ['target_type' => $private->getMorphClass(), 'target_id' => $private->record_id, 'relationship_type' => 'related_to'];

            $response = $this->as($this->reader)->postJson("/api/{$type}/{$mine->record_id}/relationships", $body);
            $this->assertSame(404, $response->status(), "{$type}: link to an unreadable record: ".$response->getContent());
            $this->assertStringNotContainsString('PRIVATE-TARGET', $response->getContent());
            $this->assertSame(0, EntityRelationship::where('source_id', $mine->record_id)->count(), "{$type}: nothing stored");

            $response = $this->as($this->reader)->postJson("/api/{$type}/{$mine->record_id}/relationships", ['target_id' => $public->record_id] + $body);
            if ($targetType === 'folders') {
                // adding to a folder needs write access to it, under every alias (the 'folder'
                // alias used here skipped that check: RelationshipWriteAccessTest)
                $this->assertSame(403, $response->status(), "{$type}: add to someone else's public folder: ".$response->getContent());
            } else {
                $this->assertSame(201, $response->status(), "{$type}: link to a public record: ".$response->getContent());
            }

            // nor relationships ON a record she may not read
            $theirs = $this->make($type, "PRIVATE-SOURCE-{$type}", false);
            $response = $this->as($this->reader)->postJson("/api/{$type}/{$theirs->record_id}/relationships", ['target_id' => $public->record_id] + $body);
            $this->assertSame(403, $response->status(), "{$type}: link from an unreadable record");
        }
    }

    public function test_sync_update_and_delete_check_the_records_too(): void
    {
        $type = 'notes';
        $mine = $this->make($type, 'READER-OWN', false, $this->reader);
        $private = $this->make($type, 'PRIVATE-TARGET', false);
        $public = $this->make($type, 'PUBLIC-TARGET', true);

        // sync: every id must be readable
        $sync = fn (array $ids) => $this->as($this->reader)->postJson("/api/notes/{$mine->record_id}/relationships/sync", [
            'target_type' => 'note', 'relationship_type' => 'linked', 'entities' => $ids,
        ]);
        $this->assertSame(404, $sync([$public->record_id, $private->record_id])->status(), 'sync with an unreadable id');
        $this->assertSame(0, EntityRelationship::where('source_id', $mine->record_id)->count());
        $this->assertSame(200, $sync([$public->record_id])->status());
        $this->as($this->reader)->postJson("/api/notes/{$private->record_id}/relationships/sync", [
            'target_type' => 'note', 'relationship_type' => 'linked', 'entities' => [$public->record_id],
        ])->assertStatus(403);

        // update: the response carries the target, so the other end must be readable
        $hidden = $this->link($mine, $private);
        $response = $this->as($this->reader)->putJson("/api/notes/{$mine->record_id}/relationships/{$hidden->record_id}", ['priority' => 2]);
        $this->assertSame(403, $response->status(), $response->getContent());
        $this->assertStringNotContainsString('PRIVATE-TARGET', $response->getContent());

        // delete: allowed on her own record (she can remove a link she cannot follow) ...
        $this->as($this->reader)->deleteJson("/api/notes/{$mine->record_id}/relationships/{$hidden->record_id}")->assertOk();
        // ... but not through a record she may not read
        $theirs = $this->link($private, $public);
        $this->as($this->reader)->deleteJson("/api/notes/{$private->record_id}/relationships/{$theirs->record_id}")->assertStatus(403);
        $this->as($this->reader)->putJson("/api/notes/{$private->record_id}/relationships/{$theirs->record_id}", ['priority' => 2])->assertStatus(403);
    }

    public function test_cross_type_links_hide_each_unreadable_end(): void
    {
        $note = $this->make('notes', 'PUBLIC-NOTE', true);
        $ends = [];
        foreach (array_keys($this->types()) as $type) {
            if ($type === 'notes') {
                continue;
            }
            $ends[$type] = [$this->make($type, "PRIVATE-END-{$type}", false), $this->make($type, "PUBLIC-END-{$type}", true)];
            $this->link($note, $ends[$type][0]);
            $this->link($note, $ends[$type][1]);
        }

        $response = $this->as($this->reader)->getJson("/api/notes/{$note->record_id}/relationships");
        $response->assertOk();
        $body = $response->getContent();
        $targets = collect($response->json('result.relationships'))->pluck('target', 'target_id');
        foreach ($ends as $type => [$private, $public]) {
            $this->assertStringNotContainsString("PRIVATE-END-{$type}", $body, "{$type} end leaked");
            $this->assertTrue($targets->has($private->record_id) && $targets[$private->record_id] === null, "{$type}: private end as type + id");
            $this->assertSame($public->record_id, $targets[$public->record_id]['record_id'] ?? null, "{$type}: public end in full");
        }
    }
}
