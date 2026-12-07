<?php

namespace NewSolari\Core\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Folders\Models\Folder;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Notes\Models\Note;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A relationship row names each end by its record's morph class (D-12; CORE-6, coverage/core.md
 * CORE-56): a target_type sent as another alias of the class (the morph map's plurals, 'folders',
 * 'notes', ... which the SPA sends from a folder's page) is stored as the class's morph class, by
 * the create and the sync routes (attachEntity() and syncEntities()), as the source end always was
 * (HasUnifiedRelationships::getEntityType()). Until then the alias was stored as sent, so:
 *
 *  - a folder linked as 'folders' was not counted in its item_count (FolderItemCounts counts the
 *    morph class, 'folder');
 *  - the folder filter of a mini-app list (?folder_id=, MiniAppBase::getDataQuery()) matched an
 *    item's end only under the plugin's plural name ('notes'; the singular came from the entity
 *    type registry, which nothing fills): a note linked to a folder from the note's side (the row's
 *    source_type is the morph class 'note') was not in its folder's list. The filter now matches
 *    every alias of the plugin's model.
 */
class RelationshipMorphAliasTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'part-relalias-000-0000-00000000000a';

    private IdentityUser $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'ratelimits.global.max_attempts' => 1000000,
            'ratelimits.global.max_attempts_limit' => 1000000,
            'ratelimits.write.standard' => ['max_attempts' => 1000000, 'decay_minutes' => 1],
        ]);
        IdentityPartition::create(['record_id' => self::A, 'name' => 'Relationship aliases A']);
        $user = new IdentityUser;
        $user->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::A,
            'username' => 'relalias_owner',
            'email' => 'relalias_owner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
            'is_system_user' => false,
        ])->save();
        DB::table('identity_user_partitions')->insert(['user_id' => $user->record_id, 'partition_id' => self::A]);
        $this->owner = $user;

        $group = Group::create(['record_id' => (string) Str::uuid(), 'name' => 'Members', 'partition_id' => self::A, 'is_active' => true]);
        foreach (['notes', 'folders'] as $type) {
            foreach (['read', 'create', 'update', 'delete'] as $action) {
                $group->assignPermission(Permission::create([
                    'record_id' => (string) Str::uuid(),
                    'name' => "{$type}.{$action}",
                    'permission_type' => 'entity',
                    'entity_type' => $type,
                ])->record_id);
            }
        }
        $group->addUser($user->record_id);
        app(\NewSolari\Core\Contracts\PartitionAppServiceContract::class)->initializeDefaults(self::A, true);
    }

    private function as(): self
    {
        $guard = Auth::guard();
        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        }

        return $this->authenticateAs($this->owner, self::A);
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

    private function folder(string $name): Folder
    {
        $folder = new Folder;
        $folder->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::A,
            'created_by' => $this->owner->record_id,
            'name' => $name,
            'path' => '/'.$name,
            'is_public' => false,
        ])->save();

        return $folder;
    }

    /** @return list<array{string, string}> [source_type, target_type] of every live row naming $id */
    private function ends(string $id): array
    {
        return DB::table('entity_relationships')->where('deleted', false)
            ->where(fn ($q) => $q->where('source_id', $id)->orWhere('target_id', $id))
            ->orderBy('created_at')->orderBy('record_id')->get()
            ->map(fn ($r): array => [(string) $r->source_type, (string) $r->target_type])->all();
    }

    private function itemCount(Folder $folder): int
    {
        return Folder::withoutGlobalScopes()->findOrFail($folder->record_id)->item_count;
    }

    #[Test]
    public function test_a_folder_linked_by_its_plural_alias_is_stored_by_its_morph_class_and_counted(): void
    {
        $folder = $this->folder('alias-create');
        $note = $this->note('alias create');

        $this->as()->postJson("/api/notes/{$note->record_id}/relationships", [
            'target_type' => 'folders', 'target_id' => $folder->record_id, 'relationship_type' => 'contained_in',
        ])->assertStatus(201)->assertJsonPath('result.target_type', 'folder');

        $this->assertSame([['note', 'folder']], $this->ends($folder->record_id));
        $this->assertSame(1, $this->itemCount($folder));
    }

    #[Test]
    public function test_a_sync_stores_the_morph_class_and_keeps_a_link_it_already_has(): void
    {
        $folder = $this->folder('alias-sync');
        $other = $this->folder('alias-sync-other');
        $note = $this->note('alias sync');

        $this->as()->postJson("/api/notes/{$note->record_id}/relationships/sync", [
            'target_type' => 'folders', 'entities' => [$folder->record_id], 'relationship_type' => 'contained_in',
        ])->assertStatus(200)->assertJsonPath('result.attached_count', 1);
        $this->assertSame([['note', 'folder']], $this->ends($folder->record_id));

        // the same list again, by the other alias, then another folder: the existing link is kept, not
        // detached and attached again
        $this->as()->postJson("/api/notes/{$note->record_id}/relationships/sync", [
            'target_type' => 'folder', 'entities' => [$folder->record_id], 'relationship_type' => 'contained_in',
        ])->assertStatus(200)->assertJsonPath('result.attached_count', 0)->assertJsonPath('result.detached_count', 0);
        $this->as()->postJson("/api/notes/{$note->record_id}/relationships/sync", [
            'target_type' => 'folders', 'entities' => [$folder->record_id, $other->record_id], 'relationship_type' => 'contained_in',
        ])->assertStatus(200)->assertJsonPath('result.attached_count', 1)->assertJsonPath('result.detached_count', 0);

        $this->assertSame([['note', 'folder']], $this->ends($folder->record_id));
        $this->assertSame([['note', 'folder']], $this->ends($other->record_id));
        $this->assertSame([1, 1], [$this->itemCount($folder), $this->itemCount($other)]);
    }

    #[Test]
    public function test_a_folders_list_filter_finds_its_items_linked_from_either_side_by_either_alias(): void
    {
        $folder = $this->folder('alias-filter');
        $fromNote = $this->note('linked from the note');
        $fromFolder = $this->note('linked from the folder');
        $byPlural = $this->note('linked from the note by the plural');
        $outside = $this->note('not in the folder');

        $this->as()->postJson("/api/notes/{$fromNote->record_id}/relationships", [
            'target_type' => 'folder', 'target_id' => $folder->record_id, 'relationship_type' => 'contained_in',
        ])->assertStatus(201);
        // as the SPA's folder page sends it (FolderFilterDropdown: the item's plural type)
        $this->as()->postJson("/api/folders/{$folder->record_id}/relationships", [
            'target_type' => 'notes', 'target_id' => $fromFolder->record_id, 'relationship_type' => 'contains',
        ])->assertStatus(201)->assertJsonPath('result.target_type', 'note');
        $this->as()->postJson("/api/notes/{$byPlural->record_id}/relationships", [
            'target_type' => 'folders', 'target_id' => $folder->record_id, 'relationship_type' => 'contained_in',
        ])->assertStatus(201);

        $this->assertSame([$fromFolder->title, $fromNote->title, $byPlural->title], $this->titles('?folder_id='.$folder->record_id),
            'the folder\'s notes, and no other');
        $this->assertContains($outside->title, $this->titles(''), 'the list without the filter');
        $this->assertSame(3, $this->itemCount($folder));
    }

    /** @return list<string> the titles in GET /api/notes{$query}'s answer, sorted, each once */
    private function titles(string $query): array
    {
        $json = (array) $this->as()->getJson('/api/notes'.$query)->assertOk()->json();
        $titles = [];
        array_walk_recursive($json, function (mixed $value, int|string $key) use (&$titles): void {
            if ($key === 'title' && is_string($value)) {
                $titles[$value] = $value;
            }
        });
        sort($titles);

        return array_values($titles);
    }
}
