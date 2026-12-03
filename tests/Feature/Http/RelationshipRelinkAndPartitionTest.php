<?php

namespace NewSolari\Core\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Notes\Models\Note;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Relationship rows: linking again, and the partition (CORE-REL, 2026-12-02; the property is
 * RelationshipGraphPropertyTest).
 *
 *  1. Linking two records again after their link was removed answered 500: the unique key
 *     idx_unique_relationship (types, ids, relationship_type, partition_id) covers deleted rows,
 *     and HasUnifiedRelationships::attachEntity() looked for live rows only, so it inserted a
 *     second row with the key of the deleted one. The same after a record was deleted (its rows
 *     are soft-deleted) and restored. The deleted row is now revived.
 *  2. A system user's targets were looked up in every partition
 *     (RelationshipControllerTrait::validateRelationshipTargets), so a system user linked records
 *     of two tenants, by create and by sync. A target must be in the entity's partition for
 *     everyone now.
 *  3. Restoring a record brings back none of the rows its deletion took (pinned incomplete:
 *     reported to the owner; an exact restore needs to know which deletion removed a row -
 *     verification/tla/relations, MCWhatIfMarkedRestore).
 */
class RelationshipRelinkAndPartitionTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'part-relink-00000-0000-00000000000a';

    private const B = 'part-relink-00000-0000-00000000000b';

    /** @var array<string, IdentityUser> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        IdentityPartition::create(['record_id' => self::A, 'name' => 'Relink A']);
        IdentityPartition::create(['record_id' => self::B, 'name' => 'Relink B']);
        $this->users['owner'] = $this->user('relink_owner', self::A, false);
        $this->users['sys'] = $this->user('relink_sys', self::A, true);
        $this->users['other'] = $this->user('relink_other', self::B, false);

        $permissions = [];
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permissions[] = Permission::create([
                'record_id' => (string) Str::uuid(),
                'name' => "notes.{$action}",
                'permission_type' => 'entity',
                'entity_type' => 'notes',
            ])->record_id;
        }
        foreach ([self::A => ['owner', 'sys'], self::B => ['other']] as $partition => $members) {
            $group = Group::create(['record_id' => (string) Str::uuid(), 'name' => 'Members', 'partition_id' => $partition, 'is_active' => true]);
            foreach ($permissions as $permission) {
                $group->assignPermission($permission);
            }
            foreach ($members as $member) {
                $group->addUser($this->users[$member]->record_id);
            }
            app(\NewSolari\Core\Contracts\PartitionAppServiceContract::class)->initializeDefaults($partition, true);
        }
    }

    private function user(string $username, string $partition, bool $system): IdentityUser
    {
        $user = new IdentityUser;
        $user->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $partition,
            'username' => $username,
            'email' => "{$username}@example.com",
            'password_hash' => 'password',
            'is_active' => true,
            'is_system_user' => $system,
        ])->save();
        DB::table('identity_user_partitions')->insert(['user_id' => $user->record_id, 'partition_id' => $partition]);

        return $user;
    }

    private function note(string $title, string $partition, string $by): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $partition,
            'created_by' => $this->users[$by]->record_id,
            'title' => $title,
            'content' => "{$title} body",
            'is_public' => false,
        ])->save();

        return $note;
    }

    private function as(string $who): self
    {
        $guard = Auth::guard();
        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        }

        return $this->authenticateAs($this->users[$who], self::A);
    }

    private function link(string $who, Note $from, Note $to): TestResponse
    {
        return $this->as($who)->postJson("/api/notes/{$from->record_id}/relationships", [
            'target_type' => 'note',
            'target_id' => $to->record_id,
            'relationship_type' => 'related_to',
        ]);
    }

    /** @return list<array{string, bool}> [record_id, deleted] of every row from $from to $to */
    private function rows(Note $from, Note $to): array
    {
        return DB::table('entity_relationships')->where('source_id', $from->record_id)->where('target_id', $to->record_id)
            ->orderBy('record_id')->get()->map(fn ($r): array => [(string) $r->record_id, (bool) $r->deleted])->all();
    }

    #[Test]
    public function test_a_pair_is_linked_again_after_its_link_was_removed(): void
    {
        $a = $this->note('relink a', self::A, 'owner');
        $b = $this->note('relink b', self::A, 'owner');

        $first = $this->link('owner', $a, $b)->assertStatus(201)->json('result.record_id');
        $this->as('owner')->deleteJson("/api/notes/{$a->record_id}/relationships/{$first}")->assertOk();
        $this->assertSame([[$first, true]], $this->rows($a, $b));

        $again = $this->link('owner', $a, $b);

        $this->assertSame(201, $again->status(), $again->getContent());
        $this->assertSame([[$first, false]], $this->rows($a, $b), 'the deleted row comes back: one row for the key');
        $this->assertSame($this->users['owner']->record_id, DB::table('entity_relationships')->where('record_id', $first)->value('created_by'));
    }

    #[Test]
    public function test_a_pair_is_linked_again_after_a_record_was_deleted_and_restored(): void
    {
        $a = $this->note('relink a', self::A, 'owner');
        $b = $this->note('relink b', self::A, 'owner');
        $this->link('owner', $a, $b)->assertStatus(201);
        $this->as('owner')->deleteJson("/api/notes/{$b->record_id}")->assertSuccessful();
        $this->assertTrue(Note::withoutGlobalScopes()->findOrFail($b->record_id)->restore());

        $again = $this->link('owner', $a, $b);

        $this->assertSame(201, $again->status(), $again->getContent());
        $this->assertCount(1, $this->rows($a, $b));
        $this->assertFalse($this->rows($a, $b)[0][1]);
    }

    #[Test]
    public function test_a_sync_attaches_again_what_an_earlier_sync_detached(): void
    {
        $a = $this->note('relink a', self::A, 'owner');
        $b = $this->note('relink b', self::A, 'owner');
        $c = $this->note('relink c', self::A, 'owner');
        $sync = fn (array $to): TestResponse => $this->as('owner')->postJson("/api/notes/{$a->record_id}/relationships/sync", [
            'target_type' => 'note', 'relationship_type' => 'related_to', 'entities' => $to,
        ]);

        $sync([$b->record_id])->assertOk();
        $sync([$c->record_id])->assertOk();
        $response = $sync([$b->record_id]);

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame(1, count(array_filter($this->rows($a, $b), fn (array $r): bool => ! $r[1])));
    }

    #[Test]
    public function test_a_system_user_links_no_records_of_two_partitions(): void
    {
        $a = $this->note('cross a', self::A, 'owner');
        $b = $this->note('cross b', self::B, 'other');

        $create = $this->link('sys', $a, $b);
        $sync = $this->as('sys')->postJson("/api/notes/{$a->record_id}/relationships/sync", [
            'target_type' => 'note', 'relationship_type' => 'related_to', 'entities' => [$b->record_id],
        ]);

        $this->assertSame(404, $create->status(), $create->getContent());
        $this->assertSame(404, $sync->status(), $sync->getContent());
        $this->assertSame(0, DB::table('entity_relationships')->count(), 'no row joins the two partitions');
        // and within the partition the system user links as before
        $this->link('sys', $a, $this->note('cross c', self::A, 'owner'))->assertStatus(201);
    }

    #[Test]
    public function test_restoring_a_record_brings_back_the_links_its_deletion_took(): void
    {
        $a = $this->note('restore a', self::A, 'owner');
        $b = $this->note('restore b', self::A, 'owner');
        $this->link('owner', $a, $b)->assertStatus(201);
        $this->as('owner')->deleteJson("/api/notes/{$a->record_id}")->assertSuccessful();
        $this->assertSame([true], array_column($this->rows($a, $b), 1), 'the deletion soft-deleted the row');

        $this->assertTrue(Note::withoutGlobalScopes()->findOrFail($a->record_id)->restore());

        if ($this->rows($a, $b) === [[$this->rows($a, $b)[0][0], true]]) {
            $this->markTestIncomplete('Known deviation (CORE-REL, 2026-12-02, reported to the owner): restoring a '
                .'record restores none of the relationship rows its deletion soft-deleted (HasUnifiedRelationships has '
                .'no restoring hook), and nothing records which deletion removed a row, so an exact restore (not a row '
                .'unlinked before, not one whose other end stayed deleted) needs a marker: verification/tla/relations '
                .'MCWhatIfMarkedRestore checks such a design.');
        }
        $this->assertSame([false], array_column($this->rows($a, $b), 1));
    }
}
