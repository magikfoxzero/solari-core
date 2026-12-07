<?php

namespace NewSolari\Core\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Notes\Models\Note;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Relationship ("link") types are free text (the owner's answer of 2026-12-06 to C-99..C-102: the
 * types stay free text and the unused type registry goes; CORE-6, coverage/core.md CORE-55).
 *
 *  1. One rule wherever a type enters (EntityRelationship::TYPE_RULE: a string that is not blank,
 *     at most 64 characters - the column's size): the create route (POST .../relationships), the
 *     sync route (POST .../relationships/sync) and HasUnifiedRelationships::attachEntity() accept and
 *     refuse exactly the same values, and an accepted value is stored as given. Until then the
 *     routes took 'required|string|max:64' and attachEntity() took anything: a blank type was
 *     stored, and a 65-character one was stored on SQLite and was a database error (not a
 *     refusal) on MySQL. The values are the SPA's own types, the edges of the rule, and generated
 *     strings (letters, digits, spaces inside, 2-, 3- and 4-byte characters, lengths 0 to 70),
 *     each judged against a reference of the rule.
 *  2. The registry, its table and its services are gone (the table held no rows): nothing looks a
 *     type up, so no type is refused for being unknown and none needs metadata.
 *  3. create_inverse writes nothing more (attachEntity() writes one bidirectional row), and who may
 *     ask for it is unchanged: edit access to the target, as RelationshipWriteAccessTest holds. A
 *     reader of the target links to it without the flag, and is refused with it.
 *
 * The routes' value is the request's after the framework's input middleware (surrounding blanks
 * trimmed, a blank value null, markup removed by the sanitiser), as for every field: the values
 * here have no surrounding blanks and no markup, so the middleware passes them unchanged, and a
 * blank one is refused on both sides.
 */
class RelationshipTypeRuleTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'part-reltype-0000-0000-00000000000a';

    /** The types the SPA sends (its modules' defaultRelationship values and link forms). */
    private const SPA_TYPES = ['contains', 'contained_in', 'related_to', 'tagged_with', 'attachment', 'supports',
        'driven_by', 'located_at', 'references', 'works_for', 'knows', 'employed_by', 'participant'];

    /** @var array<string, IdentityUser> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // only the rule is under test: no limiter may refuse a request
        config([
            'ratelimits.global.max_attempts' => 1000000,
            'ratelimits.global.max_attempts_limit' => 1000000,
            'ratelimits.write.standard' => ['max_attempts' => 1000000, 'decay_minutes' => 1],
            'ratelimits.write.strict' => ['max_attempts' => 1000000, 'decay_minutes' => 1],
        ]);
        IdentityPartition::create(['record_id' => self::A, 'name' => 'Relationship types A']);
        $this->users['owner'] = $this->user('reltype_owner', self::A);
        $this->users['author'] = $this->user('reltype_author', self::A);

        $permissions = [];
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permissions[] = Permission::create([
                'record_id' => (string) Str::uuid(),
                'name' => "notes.{$action}",
                'permission_type' => 'entity',
                'entity_type' => 'notes',
            ])->record_id;
        }
        $group = Group::create(['record_id' => (string) Str::uuid(), 'name' => 'Members', 'partition_id' => self::A, 'is_active' => true]);
        foreach ($permissions as $permission) {
            $group->assignPermission($permission);
        }
        foreach ($this->users as $user) {
            $group->addUser($user->record_id);
        }
        app(\NewSolari\Core\Contracts\PartitionAppServiceContract::class)->initializeDefaults(self::A, true);
    }

    private function user(string $username, string $partition): IdentityUser
    {
        $user = new IdentityUser;
        $user->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $partition,
            'username' => $username,
            'email' => "{$username}@example.com",
            'password_hash' => 'password',
            'is_active' => true,
            'is_system_user' => false,
        ])->save();
        DB::table('identity_user_partitions')->insert(['user_id' => $user->record_id, 'partition_id' => $partition]);

        return $user;
    }

    private function note(string $title, string $by, bool $public = false): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::A,
            'created_by' => $this->users[$by]->record_id,
            'title' => $title,
            'content' => "{$title} body",
            'is_public' => $public,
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

    /** The rule, written independently: a string with a non-blank character, at most 64 characters. */
    private static function accepted(string $type): bool
    {
        return trim($type) !== '' && mb_strlen($type) <= 64;
    }

    /** @return list<string> the values judged: the SPA's types, the rule's edges, generated strings */
    private static function values(): array
    {
        $values = [...self::SPA_TYPES, '0', 'a', 'Works For', 'kennt_über', '関係', '😀',
            '', ' ', '   ', "\t",
            str_repeat('a', 63), str_repeat('a', 64), str_repeat('a', 65), str_repeat('a', 200),
            str_repeat('é', 64), str_repeat('é', 65), str_repeat('関', 64), str_repeat('関', 65),
            str_repeat('😀', 64), str_repeat('😀', 65), 'x'.str_repeat(' ', 62).'y', 'x'.str_repeat(' ', 63).'y'];

        $alphabet = ['a', 'b', 'Z', '0', '9', '_', '-', '.', ' ', 'é', 'ß', '関', '😀'];
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937(20261207));
        for ($i = 0; $i < 40; $i++) {
            $length = $rng->getInt(0, 70);
            $value = '';
            for ($j = 0; $j < $length; $j++) {
                $value .= $alphabet[$rng->getInt(0, count($alphabet) - 1)];
            }
            // no surrounding blanks: the routes' input middleware would trim them
            if ($value !== '' && trim($value) !== $value) {
                $value = 'x'.trim($value).'x';
            }
            $values[] = $value;
        }

        return array_values(array_unique($values));
    }

    #[Test]
    public function test_the_routes_and_attach_entity_accept_and_refuse_the_same_types(): void
    {
        $source = $this->note('rule source', 'owner');
        $seen = ['accepted' => 0, 'refused' => 0, 'multibyte at the limit' => 0];

        foreach (self::values() as $i => $type) {
            $expected = self::accepted($type);
            $label = json_encode($type, JSON_UNESCAPED_UNICODE).' ('.mb_strlen($type).' characters)';
            // targets of their own for each value: a sync detaches the source's other rows of its
            // type, and MySQL's collation compares types without case
            $created = $this->note("rule created {$i}", 'owner');
            $synced = $this->note("rule synced {$i}", 'owner');
            $attached = $this->note("rule attached {$i}", 'owner');
            $syncSource = $this->note("rule sync source {$i}", 'owner');

            $create = $this->as('owner')->postJson("/api/notes/{$source->record_id}/relationships", [
                'target_type' => 'note', 'target_id' => $created->record_id, 'relationship_type' => $type,
            ]);
            $this->assertSame($expected ? 201 : 422, $create->status(), "create route, {$label}: ".$create->getContent());

            $sync = $this->as('owner')->postJson("/api/notes/{$syncSource->record_id}/relationships/sync", [
                'target_type' => 'note', 'entities' => [$synced->record_id], 'relationship_type' => $type,
            ]);
            $this->assertSame($expected ? 200 : 422, $sync->status(), "sync route, {$label}: ".$sync->getContent());

            $refusedByAttach = null;
            try {
                $source->attachEntity($attached->record_id, $type, [], [
                    'target_type' => 'note', 'created_by' => $this->users['owner']->record_id,
                ]);
            } catch (ValidationException $e) {
                $refusedByAttach = $e;
            }
            $this->assertSame(! $expected, $refusedByAttach !== null, "attachEntity(), {$label}");

            foreach ([[$source, $created], [$syncSource, $synced], [$source, $attached]] as [$from, $target]) {
                $rows = DB::table('entity_relationships')->where('source_id', $from->record_id)
                    ->where('target_id', $target->record_id)->pluck('relationship_type')->all();
                $this->assertSame($expected ? [$type] : [], $rows, "stored as given, once: {$label}, target {$target->title}");
            }

            $seen[$expected ? 'accepted' : 'refused']++;
            if ($expected && mb_strlen($type) === 64 && strlen($type) > 64) {
                $seen['multibyte at the limit']++;
            }
        }
        foreach ($seen as $what => $count) {
            $this->assertGreaterThan(0, $count, "coverage: no value was {$what}");
        }
    }

    #[Test]
    public function test_the_spa_types_pass_on_every_route(): void
    {
        $source = $this->note('spa source', 'owner');
        foreach (self::SPA_TYPES as $type) {
            $target = $this->note("spa target {$type}", 'owner');
            $this->as('owner')->postJson("/api/notes/{$source->record_id}/relationships", [
                'target_type' => 'note', 'target_id' => $target->record_id, 'relationship_type' => $type, 'create_inverse' => true,
            ])->assertStatus(201)->assertJsonPath('result.relationship_type', $type);
        }
    }

    #[Test]
    public function test_create_inverse_writes_no_inverse_and_still_needs_edit_access_to_the_target(): void
    {
        $mine = $this->note('my note', 'owner');
        $public = $this->note('the author\'s public note', 'author', true);
        $url = "/api/notes/{$mine->record_id}/relationships";

        $response = $this->as('owner')->postJson($url, [
            'target_type' => 'note', 'target_id' => $public->record_id, 'relationship_type' => 'related_to', 'create_inverse' => false,
        ]);
        $this->assertSame(201, $response->status(), 'a reader of the target links to it: '.$response->getContent());
        $this->assertNull($response->json('result.type_definition'), 'no type definition is answered');

        $response = $this->as('owner')->postJson($url, [
            'target_type' => 'note', 'target_id' => $public->record_id, 'relationship_type' => 'cites', 'create_inverse' => true,
        ]);
        $this->assertSame(403, $response->status(), 'create_inverse onto a note she may only read: '.$response->getContent());

        // with edit access to the target (her own note), the flag is accepted and writes one row only
        $own = $this->note('my other note', 'owner');
        $this->as('owner')->postJson($url, [
            'target_type' => 'note', 'target_id' => $own->record_id, 'relationship_type' => 'cites', 'create_inverse' => true,
        ])->assertStatus(201);

        $this->assertSame(1, DB::table('entity_relationships')->where('source_id', $mine->record_id)->where('target_id', $public->record_id)->count());
        $this->assertSame(1, DB::table('entity_relationships')->where('source_id', $mine->record_id)->where('target_id', $own->record_id)->count());
        $this->assertSame(0, DB::table('entity_relationships')->whereIn('source_id', [$public->record_id, $own->record_id])->count(), 'no inverse row');
    }

    #[Test]
    public function test_the_type_registry_is_gone(): void
    {
        $this->assertFalse(Schema::hasTable('relationship_type_registry'));
        // the classes' files (not class_exists(): an optimized classmap built before still names
        // them, and the autoloader would include a missing file)
        $src = dirname((string) (new \ReflectionClass(\NewSolari\Core\CoreServiceProvider::class))->getFileName());
        foreach (['Services/RelationshipService.php', 'Services/RelationshipTypeRegistryService.php',
            'Entity/Models/RelationshipTypeRegistry.php', '../config/relationships.php'] as $file) {
            $this->assertFileDoesNotExist("{$src}/{$file}");
        }
        $this->assertFalse(app()->bound('NewSolari\\Core\\Services\\RelationshipService'));
        $this->assertFalse(app()->bound('NewSolari\\Core\\Services\\RelationshipTypeRegistryService'));
        $this->assertFalse(method_exists(\NewSolari\Core\Entity\Models\EntityRelationship::class, 'createInverse'));
        $this->assertFalse(method_exists(\NewSolari\Core\Entity\Models\EntityRelationship::class, 'hasInverse'));
        $this->assertFalse(method_exists(\NewSolari\Core\Entity\Models\EntityRelationship::class, 'typeDefinition'));
    }
}
