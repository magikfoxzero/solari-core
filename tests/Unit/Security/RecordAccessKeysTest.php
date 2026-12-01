<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;
use Tests\TestCase;

/**
 * Which record a share is for: record_shares.shareable_id holds the record's key as text, so a
 * record (or raw row) keyed by a string or an int is matched by that key's text, and a key of any
 * other kind (none, a float, a boolean) identifies no record - not even through a stray share row
 * whose shareable_id is empty or happens to read the same. And morphAliases() lists the morph-map
 * aliases of a model, as the strings shareable_type holds, once each.
 */
class RecordAccessKeysTest extends TestCase
{
    use RefreshDatabase;

    private const P1 = 'part-rakeys-0000-0000-000000000001';

    private IdentityUser $owner;

    private IdentityUser $member;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::P1, 'name' => 'Keys']);
        $this->owner = $this->user('rak_owner');
        $this->member = $this->user('rak_member');
    }

    private function user(string $name): IdentityUser
    {
        return IdentityUser::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::P1, 'username' => $name,
            'email' => "{$name}@example.com", 'password_hash' => 'password', 'is_active' => true,
        ]);
    }

    /** A live read share of ($type, $id) with the member. */
    private function shareWithMember(string $type, string $id): void
    {
        DB::table('record_shares')->insert([
            'record_id' => (string) Str::uuid(), 'shareable_type' => $type, 'shareable_id' => $id,
            'shared_with_user_id' => $this->member->record_id, 'permission' => 'read', 'shared_by' => $this->owner->record_id,
            'partition_id' => self::P1, 'created_by' => $this->owner->record_id, 'deleted' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A private record of the owner's in P1, keyed by $key, of a model with no share rule of its own. */
    private function record(mixed $key): RecordAccessKeyedModel
    {
        return (new RecordAccessKeyedModel)->forceFill([
            'id' => $key, 'partition_id' => self::P1, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    private function row(mixed $key): array
    {
        return ['record_id' => $key, 'partition_id' => self::P1, 'created_by' => $this->owner->record_id, 'is_public' => 0];
    }

    public function test_a_record_keyed_by_an_int_is_shared_under_its_key_text(): void
    {
        $this->shareWithMember(RecordAccessKeyedModel::class, '42');

        $this->assertTrue(RecordAccess::canRead($this->record(42), $this->member));
        $this->assertTrue(RecordAccess::canRead($this->record('42'), $this->member));
        $this->assertFalse(RecordAccess::canRead($this->record(43), $this->member));
    }

    public function test_a_record_key_of_another_kind_identifies_no_record(): void
    {
        $this->shareWithMember(RecordAccessKeyedModel::class, '42');
        $this->shareWithMember(RecordAccessKeyedModel::class, '1');
        $this->shareWithMember(RecordAccessKeyedModel::class, ''); // a stray row: no record has an empty key

        foreach (['a float' => 42.0, 'true' => true, 'none' => null] as $case => $key) {
            $this->assertFalse(RecordAccess::canRead($this->record($key), $this->member), $case);
        }
        $this->assertTrue(RecordAccess::canRead($this->record(42), $this->member), 'the control');
    }

    public function test_a_raw_row_keyed_by_an_int_is_shared_under_its_key_text(): void
    {
        $this->shareWithMember('note', '42');

        $this->assertTrue(RecordAccess::canReadRow($this->row(42), ['note', 'notes'], $this->member));
        $this->assertTrue(RecordAccess::canReadRow((object) $this->row(42), ['note'], $this->member));
        $this->assertFalse(RecordAccess::canReadRow($this->row(43), ['note'], $this->member));
    }

    public function test_a_raw_row_key_of_another_kind_identifies_no_row(): void
    {
        $this->shareWithMember('note', '42');
        $this->shareWithMember('note', '1');
        $this->shareWithMember('note', '');

        foreach (['a float' => 42.0, 'true' => true, 'none' => null] as $case => $key) {
            $this->assertFalse(RecordAccess::canReadRow($this->row($key), ['note'], $this->member), $case);
        }
    }

    public function test_morph_aliases_are_the_models_aliases_as_strings_once_each(): void
    {
        $aliases = RecordAccess::morphAliases(new Note);

        $this->assertContains('note', $aliases);
        $this->assertContains('notes', $aliases);
        $this->assertSame(array_values(array_unique($aliases)), $aliases, 'a list, each alias once');
        foreach ($aliases as $alias) {
            $this->assertIsString($alias);
            $this->assertStringNotContainsString('\\', $alias, 'aliases, not the class');
        }
    }

    public function test_a_numeric_morph_alias_is_listed_as_text(): void
    {
        $saved = Relation::morphMap();
        try {
            Relation::morphMap([77 => RecordAccessKeyedModel::class]);

            $this->assertSame(['77'], RecordAccess::morphAliases(new RecordAccessKeyedModel));
        } finally {
            Relation::morphMap($saved, false);
        }
    }
}

/** A model with no share rule of its own (no userHasShareAccess): RecordAccess reads record_shares. */
final class RecordAccessKeyedModel extends Model
{
    protected $table = 'record_access_keyed';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];
}
