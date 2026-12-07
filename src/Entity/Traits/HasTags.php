<?php

namespace NewSolari\Core\Entity\Traits;

use NewSolari\Core\Entity\Models\EntityRelationship;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Provides tag functionality via the unified entity_relationships pivot table.
 *
 * Uses relationship_type 'tagged_with' to link any entity to Tag records.
 * Requires the model to also use HasUnifiedRelationships trait.
 *
 * The tags() method returns an Eloquent HasMany relation (compatible with
 * with(), withCount(), load()) scoped to tag relationships. Use getTagModels()
 * to get the actual Tag model instances.
 */
trait HasTags
{
    /**
     * Get the tag relationships (EntityRelationship records) for this entity.
     * Returns a proper Eloquent Relation for use with with(), withCount(), load().
     *
     * @return HasMany<EntityRelationship, $this>
     */
    public function tags(): HasMany
    {
        return $this->hasMany(EntityRelationship::class, 'source_id', 'record_id')
            ->where('source_type', $this->getMorphClass())
            ->where('relationship_type', 'tagged_with')
            ->where('target_type', 'tag')
            ->where('deleted', false);
    }

    /**
     * The tags of this entity: Tag models where this service installs the tags package (the
     * 'tag' morph alias resolves), else the tags table's rows (objects with the same columns:
     * record_id, name, ...), live ones only.
     *
     * It loaded the 'target' morphTo unconditionally, and in a service without the tags package
     * the 'tag' alias names no class: `Class "tag" not found` (an Error) wherever a note's tags
     * were read outside the notes-with-tags services (2026-11-29).
     *
     * @return Collection<int, \Illuminate\Database\Eloquent\Model>|Collection<int, \stdClass>
     */
    public function getTagModels(): Collection
    {
        $tagClass = \Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel('tag');
        if ($tagClass !== null && class_exists($tagClass)) {
            return $this->tags()
                ->with('target')
                ->get()
                ->map(fn (EntityRelationship $relationship): ?\Illuminate\Database\Eloquent\Model => $relationship->target)
                ->filter()
                ->values();
        }

        $ids = $this->tagIds();
        if ($ids === []) {
            return new Collection();
        }

        return \Illuminate\Support\Facades\DB::table('tags')
            ->whereIn('record_id', $ids)
            ->where('deleted', false)
            ->get()
            ->values();
    }

    /**
     * Get tag IDs associated with this entity.
     *
     * @return list<string>
     */
    public function tagIds(): array
    {
        // target_id is a string column: pluck()'s values are typed mixed, the filter only says so
        return array_values($this->tags()->pluck('target_id')->filter(fn ($id): bool => is_string($id))->all());
    }

    /**
     * Attach a tag to this entity.
     */
    public function attachTag(string $tagId, ?string $createdBy = null): EntityRelationship
    {
        return $this->attachEntity(
            $tagId,
            'tagged_with',
            [],
            [
                'target_type' => 'tag',
                'created_by' => $createdBy ?? Auth::id(),
            ]
        );
    }

    /**
     * Detach a tag from this entity.
     */
    public function detachTag(string $tagId, ?string $deletedBy = null): int
    {
        return $this->detachEntity($tagId, 'tagged_with', $deletedBy);
    }

    /**
     * Sync tags — attach missing, detach removed.
     *
     * Tag ids compare without letter case (as MySQL's collation finds them, and as reference
     * materials' replaceTags() compares them), and a new tag is linked by its stored id (D-11,
     * 2026-12-06; SyncTagsLetterCaseTest). The ids were compared exactly (array_diff both
     * ways), so a kept tag named in another case was new and removed at once: on MySQL the attach
     * found the live link and the detach then unlinked it (the kept tag was dropped); on SQLite
     * the attach linked an id no tag has and the detach unlinked the real one.
     *
     * @param  list<string>  $tagIds
     */
    public function syncTags(array $tagIds, ?string $userId = null): void
    {
        if ($userId === null) {
            $authId = Auth::id(); // the guard's identifier: record_id, a string, for IdentityUser
            $userId = $authId === null ? null : (string) $authId;
        }
        $current = [];
        foreach ($this->tagIds() as $id) {
            $current[strtolower($id)] = $id;
        }
        $wanted = []; // one entry per tag, however many cases name it
        foreach ($tagIds as $id) {
            $wanted[strtolower($id)] ??= $id;
        }

        // Attach new tags, by the id the tags table holds
        $toAttach = array_diff_key($wanted, $current);
        $stored = $this->storedTagIds(array_map(fn (int|string $key): string => (string) $key, array_keys($toAttach)));
        foreach ($toAttach as $key => $tagId) {
            $this->attachTag($stored[$key] ?? $tagId, $userId);
        }

        // Detach removed tags (their links' own ids)
        foreach (array_diff_key($current, $wanted) as $tagId) {
            $this->detachTag($tagId, $userId);
        }
    }

    /**
     * The tags table's ids of the tags named by these lower-case ids, keyed by the lower-case id:
     * this entity's partition's tags, where this service has the table (else none; a tag not found
     * is linked by the id as given, as attachTag() links it).
     *
     * @param  list<string>  $lowerIds
     * @return array<string, string>
     */
    private function storedTagIds(array $lowerIds): array
    {
        if ($lowerIds === [] || ! Schema::hasTable('tags')) {
            return [];
        }
        $stored = [];
        foreach (array_chunk($lowerIds, 500) as $chunk) {
            $query = DB::table('tags')->whereIn(DB::raw('LOWER(record_id)'), $chunk);
            $partition = $this->getAttribute('partition_id');
            if (is_string($partition) && $partition !== '') {
                $query->where('partition_id', $partition);
            }
            foreach ($query->pluck('record_id') as $id) {
                if (is_string($id)) {
                    $stored[strtolower($id)] = $id;
                }
            }
        }

        return $stored;
    }

    /**
     * Check if this entity has a specific tag.
     */
    public function hasTag(string $tagId): bool
    {
        return $this->tags()->where('target_id', $tagId)->exists();
    }
}
