<?php

namespace NewSolari\Core\Tests\Feature\Http;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\BlockNotes\BlockNotePlugin;
use NewSolari\BlockNotes\Models\BlockNote;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Entity\Models\RecordShare;
use NewSolari\Core\Plugin\MetaAppBase;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\Folders\Models\Folder;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Notes\Models\Note;
use Tests\TestCase;

/**
 * Relationship writes and per-model access rules (review of 2026-11-29, all reproduced on the
 * stack):
 *
 *  1. An old blocknote version (is_current = false) is readable by its owner and admins only
 *     (BlockNotePlugin::checkDataAccess), but RelationshipControllerTrait used the generic rules:
 *     every edit makes a new block and the relationships and the old is_public stay on the old
 *     one, so after a note was made private its old public version was returned in full by
 *     GET /api/<x>/{X}/relationships and GET /api/blocknotes/{old}/relationships, and anyone
 *     could link to it.
 *  3. Creating, updating, deleting and syncing a record's relationships needed only read access
 *     to it: a reader of a public or read-shared note attached to it, deleted the owner's links
 *     and sync-detached them, and create_inverse wrote onto the target too.
 *  4. The folder write rule compared target_type with the literal 'folders'; the 'folder' alias
 *     bypassed it.
 */
class RelationshipWriteAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PARTITION = 'part-relwr-0000-0000-000000000001';

    private IdentityUser $owner;

    private IdentityUser $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        IdentityPartition::create(['record_id' => self::PARTITION, 'name' => 'Relationship writes']);

        $this->owner = $this->member('relwr_owner');
        $this->reader = $this->member('relwr_reader');

        // Both hold every permission of these types: only record-level access differs.
        $group = Group::create([
            'record_id' => (string) Str::uuid(),
            'name' => 'Members',
            'partition_id' => self::PARTITION,
            'is_active' => true,
        ]);
        foreach (['notes', 'folders', 'blocknotes'] as $prefix) {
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

    private function note(string $marker, bool $public, ?IdentityUser $by = null): Note
    {
        $by ??= $this->owner;
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::PARTITION,
            'created_by' => $by->record_id,
            'title' => $marker,
            'content' => "{$marker} body",
            'is_public' => $public,
        ])->save();

        return $note->fresh();
    }

    private function folder(string $marker, bool $public): Folder
    {
        $folder = new Folder;
        $folder->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::PARTITION,
            'created_by' => $this->owner->record_id,
            'name' => $marker,
            'path' => "/{$marker}",
            'is_public' => $public,
        ])->save();

        return $folder->fresh();
    }

    private function share(Model $record, IdentityUser $with, string $permission): RecordShare
    {
        return RecordShare::create([
            'record_id' => (string) Str::uuid(),
            'shareable_type' => $record->getMorphClass(),
            'shareable_id' => $record->getKey(),
            'shared_with_user_id' => $with->record_id,
            'permission' => $permission,
            'shared_by' => $this->owner->record_id,
            'partition_id' => self::PARTITION,
            'created_by' => $this->owner->record_id,
        ]);
    }

    private function link(Model $from, Model $to): EntityRelationship
    {
        return $from->attachEntity($to, 'related_to', [], ['created_by' => $this->owner->record_id]);
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, self::PARTITION);
    }

    /**
     * A public blocknote that the owner then made private through the API: returns
     * [old public version, current private version]. The old block keeps is_public = true.
     */
    private function blocknoteMadePrivate(string $marker): array
    {
        $plugin = new BlockNotePlugin;
        $genesis = $plugin->createGenesisBlock(['title' => 'Genesis', 'content' => 'genesis', 'chain_type' => 'user'], $this->owner);
        $block = $plugin->createBlockInChain([
            'title' => $marker, 'content' => "{$marker}-public-draft", 'chain_type' => 'user', 'is_public' => true,
        ], $this->owner, $genesis);

        $response = $this->as($this->owner)->putJson("/api/blocknotes/{$block->record_id}", ['content' => 'now private', 'is_public' => false]);
        $response->assertStatus(200);

        $old = $block->fresh();
        $this->assertFalse($old->is_current);
        $this->assertTrue($old->is_public, 'the old block keeps is_public = true');

        return [$old, BlockNote::findOrFail($response->json('result.blocknote.record_id'))];
    }

    // ------------------------------------------------------------------ 1. per-model rule

    public function test_an_old_blocknote_version_is_not_readable_through_relationships(): void
    {
        [$old] = $this->blocknoteMadePrivate('ZEBRA-OLD');
        $note = $this->note('PUBLIC-NOTE', true);
        $toOld = $this->link($note, $old); // relationships stay on the block they were made on

        foreach (["/api/notes/{$note->record_id}/relationships", "/api/notes/{$note->record_id}/relationships/by-type"] as $url) {
            $response = $this->as($this->reader)->getJson($url);
            $response->assertOk();
            $this->assertStringNotContainsString('ZEBRA-OLD', $response->getContent(), "{$url} returned the old public version");
        }
        $rows = collect($this->as($this->reader)->getJson("/api/notes/{$note->record_id}/relationships")->json('result.relationships'))->keyBy('record_id');
        $this->assertSame($old->record_id, $rows[$toOld->record_id]['target_id'] ?? null, 'the link itself stays (type + id)');
        $this->assertTrue(array_key_exists('target', $rows[$toOld->record_id] ?? []) && $rows[$toOld->record_id]['target'] === null,
            'the old version is redacted');

        // the old version's own relationships
        foreach (["/api/blocknotes/{$old->record_id}/relationships", "/api/blocknotes/{$old->record_id}/relationships/by-type"] as $url) {
            $response = $this->as($this->reader)->getJson($url);
            $this->assertSame(403, $response->status(), "{$url}: ".$response->getContent());
            $this->assertStringNotContainsString('ZEBRA-OLD', $response->getContent());
        }

        // nor can anyone link to it
        $mine = $this->note('READER-OWN', false, $this->reader);
        $response = $this->as($this->reader)->postJson("/api/notes/{$mine->record_id}/relationships", [
            'target_type' => 'blocknote', 'target_id' => $old->record_id, 'relationship_type' => 'related_to',
        ]);
        $this->assertSame(404, $response->status(), 'link to an old version: '.$response->getContent());
        $this->assertSame(0, EntityRelationship::where('source_id', $mine->record_id)->count());

        // the owner still sees it everywhere
        $this->assertStringContainsString('ZEBRA-OLD', $this->as($this->owner)->getJson("/api/notes/{$note->record_id}/relationships")->getContent());
        $this->as($this->owner)->getJson("/api/blocknotes/{$old->record_id}/relationships")->assertOk();
    }

    public function test_record_access_applies_the_models_own_rule(): void
    {
        [$old, $current] = $this->blocknoteMadePrivate('ZEBRA-RA');

        $this->assertFalse(RecordAccess::canRead($old, $this->reader), 'old public version, other member');
        $this->assertTrue(RecordAccess::canRead($old, $this->owner), 'old version, owner');
        $this->assertFalse(RecordAccess::canRead($current, $this->reader), 'current private version');

        // the same answer as the plugin gives
        $plugin = new BlockNotePlugin;
        foreach ([$this->owner, $this->reader] as $user) {
            foreach (['read', 'update'] as $action) {
                $this->assertSame(
                    $plugin->checkDataAccess($old, $user, $action),
                    $action === 'read' ? RecordAccess::canRead($old, $user) : RecordAccess::canUpdate($old, $user),
                    "{$action} as {$user->username}",
                );
            }
        }
    }

    public function test_meta_apps_linked_entity_fallback_applies_the_models_own_rule(): void
    {
        [$old] = $this->blocknoteMadePrivate('ZEBRA-META');
        Cache::flush();

        // no entity_type_registry row: canUserAccessLinkedEntity falls back to the generic rules
        $metaApp = new class extends MetaAppBase
        {
            protected $pluginId = 'relwr-meta-app';

            public function getContainerModel(): string
            {
                return Note::class;
            }

            public function getValidationRules(): array
            {
                return [];
            }

            public function getLinkableEntityTypes(): array
            {
                return ['blocknote'];
            }

            public function getTimelineDateFields(): array
            {
                return [];
            }

            public function getEntityVisualConfig(): array
            {
                return [];
            }

            public function getIntegrationRoutes(): array
            {
                return [];
            }

            protected function initializeIntegrationLogic() {}
        };

        $this->assertFalse($metaApp->canUserAccessLinkedEntity('blocknote', $old->record_id, $this->reader), 'old public version, other member');
        $this->assertTrue($metaApp->canUserAccessLinkedEntity('blocknote', $old->record_id, $this->owner), 'owner');
    }

    // ------------------------------------------------------------------ 3. writes need edit access

    public function test_a_reader_of_a_public_note_cannot_change_its_relationships(): void
    {
        $public = $this->note('PUBLIC-SOURCE', true);
        $other = $this->note('OWNER-OTHER', true);
        $ownersLink = $this->link($public, $other);
        $mine = $this->note('READER-OWN', true, $this->reader);
        $base = "/api/notes/{$public->record_id}/relationships";

        $this->as($this->reader)->getJson("/api/notes/{$public->record_id}")->assertOk(); // she may read it
        $this->assertSame(403, $this->as($this->reader)->putJson("/api/notes/{$public->record_id}", ['title' => 'x'])->status(), 'and not edit it');

        $response = $this->as($this->reader)->postJson($base, ['target_type' => 'note', 'target_id' => $mine->record_id, 'relationship_type' => 'related_to']);
        $this->assertSame(403, $response->status(), 'attach to a note she may only read: '.$response->getContent());
        $this->assertSame(0, EntityRelationship::where('target_id', $mine->record_id)->orWhere('source_id', $mine->record_id)->count(), 'nothing stored');

        $this->assertSame(403, $this->as($this->reader)->putJson("{$base}/{$ownersLink->record_id}", ['priority' => 5])->status(), 'update the owner\'s link');
        $this->assertSame(403, $this->as($this->reader)->deleteJson("{$base}/{$ownersLink->record_id}")->status(), 'delete the owner\'s link');
        $this->assertSame(403, $this->as($this->reader)->postJson("{$base}/sync", [
            'target_type' => 'note', 'relationship_type' => 'related_to', 'entities' => [$mine->record_id],
        ])->status(), 'sync (detaches the owner\'s links)');

        $fresh = EntityRelationship::find($ownersLink->record_id);
        $this->assertNotNull($fresh, 'the owner\'s link is still there');
        $this->assertSame(0, (int) $fresh->priority);

        // the owner can do all of it
        $this->as($this->owner)->putJson("{$base}/{$ownersLink->record_id}", ['priority' => 5])->assertOk();
        $this->as($this->owner)->deleteJson("{$base}/{$ownersLink->record_id}")->assertOk();
    }

    /**
     * 'priority' => 'nullable|integer' lets null through, and the update stored it: NULL into the
     * NOT NULL priority column, an integrity-constraint error answered as a 500. Null is the
     * column's default (0), as on create.
     */
    public function test_updating_a_relationship_with_a_null_priority_resets_it_to_the_default(): void
    {
        $source = $this->note('PRIORITY-SOURCE', true);
        $target = $this->note('PRIORITY-TARGET', true);
        $link = $this->link($source, $target);
        $url = "/api/notes/{$source->record_id}/relationships/{$link->record_id}";

        $this->as($this->owner)->putJson($url, ['priority' => 5])->assertOk();
        $this->assertSame(5, (int) EntityRelationship::findOrFail($link->record_id)->priority);

        $response = $this->as($this->owner)->putJson($url, ['priority' => null]);
        $this->assertSame(200, $response->status(), $response->getContent() ?: '');
        $this->assertSame(0, (int) EntityRelationship::findOrFail($link->record_id)->priority);
    }

    public function test_a_read_share_does_not_allow_relationship_writes_and_a_write_share_does(): void
    {
        $shared = $this->note('SHARED-SOURCE', false);
        $private = $this->note('PRIVATE-LINKED', false); // she sees this end redacted only
        $ownersLink = $this->link($shared, $private);
        $mine = $this->note('READER-OWN', true, $this->reader);
        $base = "/api/notes/{$shared->record_id}/relationships";
        $share = $this->share($shared, $this->reader, 'read');

        $this->as($this->reader)->getJson($base)->assertOk();
        $this->assertSame(403, $this->as($this->reader)->postJson($base, ['target_type' => 'note', 'target_id' => $mine->record_id, 'relationship_type' => 'related_to'])->status(), 'attach');
        $this->assertSame(403, $this->as($this->reader)->deleteJson("{$base}/{$ownersLink->record_id}")->status(), 'delete a link to a record she may not read');
        $this->assertSame(403, $this->as($this->reader)->postJson("{$base}/sync", ['target_type' => 'note', 'relationship_type' => 'related_to', 'entities' => [$mine->record_id]])->status(), 'sync');
        $this->assertNotNull(EntityRelationship::find($ownersLink->record_id));

        $share->forceFill(['permission' => 'write'])->save();
        $this->assertSame(201, $this->as($this->reader)->postJson($base, ['target_type' => 'note', 'target_id' => $mine->record_id, 'relationship_type' => 'related_to'])->status(), 'attach with a write share');
        $this->as($this->reader)->deleteJson("{$base}/{$ownersLink->record_id}")->assertOk();
    }

    public function test_create_inverse_needs_edit_access_to_the_target_too(): void
    {
        $mine = $this->note('READER-OWN', false, $this->reader);
        $theirs = $this->note('OWNER-PUBLIC', true);
        $body = ['target_type' => 'note', 'target_id' => $theirs->record_id, 'relationship_type' => 'related_to'];
        $url = "/api/notes/{$mine->record_id}/relationships";

        $response = $this->as($this->reader)->postJson($url, $body + ['create_inverse' => true]);
        $this->assertSame(403, $response->status(), 'create_inverse onto a note she may only read: '.$response->getContent());
        $this->assertSame(0, EntityRelationship::where('source_id', $mine->record_id)->count());

        // linking her own note to a record she may read is fine
        $this->assertSame(201, $this->as($this->reader)->postJson($url, $body)->status());

        // and with edit access to the target, create_inverse too
        $this->share($theirs, $this->reader, 'write');
        $this->assertSame(201, $this->as($this->reader)->postJson($url, $body + ['create_inverse' => true])->status());
    }

    // ------------------------------------------------------------------ 4. every folder alias

    public function test_the_folder_write_rule_applies_to_every_folder_alias(): void
    {
        $folder = $this->folder('OWNERS-PUBLIC-FOLDER', true); // readable, not writable, for the reader
        $mine = $this->note('READER-OWN', true, $this->reader);
        $url = "/api/notes/{$mine->record_id}/relationships";

        foreach (['folders', 'folder'] as $alias) {
            $response = $this->as($this->reader)->postJson($url, ['target_type' => $alias, 'target_id' => $folder->record_id, 'relationship_type' => 'contained_in']);
            $this->assertSame(403, $response->status(), "add to someone else's folder as '{$alias}': ".$response->getContent());

            $response = $this->as($this->reader)->postJson("{$url}/sync", ['target_type' => $alias, 'relationship_type' => 'contained_in', 'entities' => [$folder->record_id]]);
            $this->assertSame(403, $response->status(), "sync into someone else's folder as '{$alias}': ".$response->getContent());
        }
        $this->assertSame(0, EntityRelationship::where('source_id', $mine->record_id)->count(), 'nothing stored');

        // her own folder, under either alias
        $own = new Folder;
        $own->forceFill([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::PARTITION, 'created_by' => $this->reader->record_id,
            'name' => 'READER-FOLDER', 'path' => '/READER-FOLDER', 'is_public' => false,
        ])->save();
        $this->assertSame(201, $this->as($this->reader)->postJson($url, ['target_type' => 'folder', 'target_id' => $own->record_id, 'relationship_type' => 'contained_in'])->status());
    }
}
