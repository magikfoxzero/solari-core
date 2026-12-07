<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Notes\Models\Note;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * HasTags::syncTags() compares tag ids without letter case, as MySQL's collation finds them, and
 * links a tag by its stored id (D-11; CORE-6, coverage/core.md CORE-57). It compared them exactly
 * (array_diff both ways), so a kept tag named in another case was "new" and "removed" at once:
 *
 *  - on MySQL the attach found the live link (the collation) and the detach then soft-deleted it:
 *    the tag the caller kept was unlinked;
 *  - on SQLite the attach wrote a second link, to an id no tag has (the tag's own id differs in
 *    case), and the detach unlinked the real one: the note's tags read back empty.
 *
 * A tag id named twice in two cases is one tag; a new tag named in another case is linked by its
 * stored id (the id of the tags row), on both databases. syncTags() has no caller in the
 * application today (reference materials compare the same way in their own replaceTags()).
 */
class SyncTagsLetterCaseTest extends TestCase
{
    use RefreshDatabase;

    private const PARTITION = 'part-synctags-00-0000-00000000000a';

    private string $owner;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('identity_partitions')->insert(['record_id' => self::PARTITION, 'name' => 'Sync tags', 'created_at' => now(), 'updated_at' => now()]);
        $this->owner = (string) Str::uuid();
        DB::table('identity_users')->insert([
            'record_id' => $this->owner, 'partition_id' => self::PARTITION, 'username' => 'synctags-owner',
            'email' => 'synctags-owner@example.test', 'password_hash' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function note(): Note
    {
        return Note::query()->withoutGlobalScopes()->create([
            'partition_id' => self::PARTITION,
            'title' => 'Tagged',
            'content' => 'text',
            'created_by' => $this->owner,
        ]);
    }

    /** A tag of the partition, its id in lower case (as Str::uuid() makes them). */
    private function tag(string $name): string
    {
        $id = strtolower((string) Str::uuid());
        DB::table('tags')->insert([
            'record_id' => $id, 'name' => $name, 'partition_id' => self::PARTITION, 'created_by' => $this->owner,
            'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** @return list<array{string, bool}> [target_id, deleted] of the note's tag links, by target_id */
    private function links(Note $note): array
    {
        return DB::table('entity_relationships')->where('source_id', $note->record_id)->where('relationship_type', 'tagged_with')
            ->orderBy('target_id')->get()->map(fn ($r): array => [(string) $r->target_id, (bool) $r->deleted])->all();
    }

    #[Test]
    public function test_a_kept_tag_named_in_another_case_stays_linked(): void
    {
        $note = $this->note();
        $alpha = $this->tag('alpha');
        $note->syncTags([$alpha], $this->owner);
        $link = DB::table('entity_relationships')->where('source_id', $note->record_id)->value('record_id');

        $note->syncTags([strtoupper($alpha)], $this->owner);

        $this->assertSame([[$alpha, false]], $this->links($note), 'the one link, live, to the stored id');
        $this->assertSame($link, DB::table('entity_relationships')->where('source_id', $note->record_id)->value('record_id'), 'the same row');
        $this->assertSame([$alpha], $note->tagIds());
        $this->assertSame(['alpha'], $note->getTagModels()->pluck('name')->all());
    }

    #[Test]
    public function test_a_new_tag_named_in_another_case_is_linked_by_its_stored_id(): void
    {
        $note = $this->note();
        $alpha = $this->tag('alpha');
        $beta = $this->tag('beta');
        $note->syncTags([$alpha], $this->owner);

        $note->syncTags([$alpha, strtoupper($beta)], $this->owner);

        $expected = [[$alpha, false], [$beta, false]];
        usort($expected, fn (array $x, array $y): int => strcmp($x[0], $y[0]));
        $this->assertSame($expected, $this->links($note));
        $names = $note->getTagModels()->pluck('name')->all();
        sort($names);
        $this->assertSame(['alpha', 'beta'], $names);
    }

    #[Test]
    public function test_one_tag_named_twice_in_two_cases_is_one_link_and_a_removed_tag_goes(): void
    {
        $note = $this->note();
        $alpha = $this->tag('alpha');
        $beta = $this->tag('beta');
        $note->syncTags([$alpha, $beta], $this->owner);

        $note->syncTags([strtoupper($alpha), $alpha], $this->owner);

        $this->assertSame([$alpha], $note->tagIds());
        $live = array_values(array_filter($this->links($note), fn (array $link): bool => ! $link[1]));
        $this->assertSame([[$alpha, false]], $live);
        $this->assertContains([$beta, true], $this->links($note), 'beta unlinked (its row soft-deleted)');
    }
}
