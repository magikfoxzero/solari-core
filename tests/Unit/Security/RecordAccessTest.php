<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\Models\RecordShare;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\Core\Validation\ReadableRecord;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Notes\Models\Note;
use NewSolari\Notes\NotesPlugin;
use Tests\TestCase;

/**
 * RecordAccess must decide exactly what MiniAppBase::checkDataAccess($record, $user, 'read')
 * decides, and ReadableRecord must accept exactly the ids RecordAccess says are readable (in the
 * request's partition, not deleted).
 */
class RecordAccessTest extends TestCase
{
    use RefreshDatabase;

    private const P1 = 'part-recacc-0000-0000-000000000001';

    private const P2 = 'part-recacc-0000-0000-000000000002';

    private IdentityUser $owner;

    private IdentityUser $member;

    private IdentityUser $admin;

    private IdentityUser $system;

    private IdentityUser $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::P1, 'name' => 'One']);
        IdentityPartition::create(['record_id' => self::P2, 'name' => 'Two']);
        $this->owner = $this->user('ra_owner', self::P1);
        $this->member = $this->user('ra_member', self::P1);
        $this->admin = $this->user('ra_admin', self::P1);
        $this->system = $this->user('ra_system', self::P1);
        $this->system->setSystemUser(true);
        $this->outsider = $this->user('ra_outsider', self::P2);

        $group = Group::create(['record_id' => (string) Str::uuid(), 'name' => 'Admins', 'partition_id' => self::P1, 'is_active' => true]);
        $permission = Permission::create(['record_id' => (string) Str::uuid(), 'name' => 'partitions.admin', 'permission_type' => 'system', 'entity_type' => 'partitions']);
        $group->assignPermission($permission->record_id);
        $group->addUser($this->admin->record_id);
        $this->admin->load('groups.permissions');
    }

    private function user(string $name, string $partition): IdentityUser
    {
        return IdentityUser::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $partition, 'username' => $name,
            'email' => "{$name}@example.com", 'password_hash' => 'password', 'is_active' => true,
        ]);
    }

    private function note(array $attributes = []): Note
    {
        return Note::create($attributes + [
            'record_id' => (string) Str::uuid(), 'partition_id' => self::P1, 'title' => 'n',
            'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    private function share(Note $note, IdentityUser $with, array $attributes = []): RecordShare
    {
        return RecordShare::create($attributes + [
            'record_id' => (string) Str::uuid(), 'shareable_type' => $note->getMorphClass(), 'shareable_id' => $note->record_id,
            'shared_with_user_id' => $with->record_id, 'permission' => 'read', 'shared_by' => $this->owner->record_id,
            'partition_id' => self::P1, 'created_by' => $this->owner->record_id,
        ]);
    }

    public function test_it_decides_what_checkDataAccess_read_decides(): void
    {
        $plugin = new NotesPlugin;
        $private = $this->note();
        $public = $this->note(['is_public' => true]);
        $shared = $this->note();
        $this->share($shared, $this->member);
        $writeShared = $this->note();
        $this->share($writeShared, $this->member, ['permission' => 'write']);
        $expired = $this->note();
        $this->share($expired, $this->member, ['expires_at' => now()->subDay()]);
        $revoked = $this->note();
        $this->share($revoked, $this->member, ['deleted' => true]);
        $otherPartition = $this->note(['partition_id' => self::P2, 'is_public' => true]);

        $cases = [
            'owner, private' => [$this->owner, $private, true],
            'member, private' => [$this->member, $private, false],
            'member, public' => [$this->member, $public, true],
            'member, read share' => [$this->member, $shared, true],
            'member, write share' => [$this->member, $writeShared, true],
            'member, expired share' => [$this->member, $expired, false],
            'member, revoked share' => [$this->member, $revoked, false],
            'partition admin, private' => [$this->admin, $private, true],
            'system user, private' => [$this->system, $private, true],
            'outsider, private' => [$this->outsider, $private, false],
            'member, public in another partition' => [$this->member, $otherPartition, false],
            'outsider, public in their partition' => [$this->outsider, $otherPartition, true],
        ];
        foreach ($cases as $name => [$user, $note, $expected]) {
            $this->assertSame($expected, $plugin->checkDataAccess($note, $user, 'read'), "checkDataAccess: {$name}");
            $this->assertSame($expected, RecordAccess::canRead($note, $user), "RecordAccess: {$name}");
            $row = DB::table('notes')->where('record_id', $note->record_id)->first();
            $this->assertSame($expected, RecordAccess::canReadRow($row, ['note', 'notes'], $user), "RecordAccess row: {$name}");
        }

        $this->assertFalse(RecordAccess::canRead(null, $this->owner));
        $this->assertFalse(RecordAccess::canRead($private, null));
        // other owner columns (files: uploaded_by)
        $row = ['record_id' => 'f1', 'partition_id' => self::P1, 'created_by' => 'someone', 'uploaded_by' => $this->member->record_id, 'is_public' => 0];
        $this->assertFalse(RecordAccess::canReadRow($row, ['file'], $this->member));
        $this->assertTrue(RecordAccess::canReadRow($row, ['file'], $this->member, ['uploaded_by', 'created_by']));
    }

    private function passes(ReadableRecord $rule, mixed $value): bool
    {
        return Validator::make(['id' => $value], ['id' => [$rule]])->passes();
    }

    public function test_readable_record_accepts_only_readable_ids_in_the_partition(): void
    {
        $private = $this->note();
        $public = $this->note(['is_public' => true]);
        $shared = $this->note();
        $this->share($shared, $this->member);
        $deleted = $this->note(['is_public' => true]);
        DB::table('notes')->where('record_id', $deleted->record_id)->update(['deleted' => true]);
        $elsewhere = $this->note(['partition_id' => self::P2, 'is_public' => true]);

        foreach (['model' => fn ($u, $p) => new ReadableRecord(Note::class, $u, $p),
            'table' => fn ($u, $p) => ReadableRecord::table('notes', $u, $p, ['note', 'notes'])] as $mode => $rule) {
            $this->assertFalse($this->passes($rule($this->member, self::P1), $private->record_id), "{$mode}: private");
            $this->assertTrue($this->passes($rule($this->member, self::P1), $public->record_id), "{$mode}: public");
            $this->assertTrue($this->passes($rule($this->member, self::P1), $shared->record_id), "{$mode}: shared");
            $this->assertTrue($this->passes($rule($this->owner, self::P1), $private->record_id), "{$mode}: own");
            $this->assertTrue($this->passes($rule($this->admin, self::P1), $private->record_id), "{$mode}: admin");
            $this->assertFalse($this->passes($rule($this->member, self::P1), $deleted->record_id), "{$mode}: deleted");
            $this->assertFalse($this->passes($rule($this->system, self::P1), $elsewhere->record_id), "{$mode}: another partition, even for a system user");
            $this->assertTrue($this->passes($rule($this->system, self::P2), $elsewhere->record_id), "{$mode}: system user in that partition");
            $this->assertFalse($this->passes($rule($this->member, self::P1), 'no-such-id'), "{$mode}: missing");
            $this->assertFalse($this->passes($rule($this->member, self::P1), ['x']), "{$mode}: non-string");
            $this->assertFalse($this->passes($rule(null, self::P1), $public->record_id), "{$mode}: no user");
            $this->assertFalse($this->passes($rule($this->member, null), $public->record_id), "{$mode}: no partition");
            $this->assertTrue($this->passes($rule($this->member, self::P1), null), "{$mode}: null is left to nullable/required");
        }

        // where(): an extra condition; readableWhen(): a different readability rule
        $this->assertFalse($this->passes((new ReadableRecord(Note::class, $this->member, self::P1))->where(fn () => false), $public->record_id));
        $this->assertTrue($this->passes((new ReadableRecord(Note::class, $this->member, self::P1))->readableWhen(fn () => true), $private->record_id));
        $this->assertFalse($this->passes((new ReadableRecord(Note::class, $this->member, self::P1))->readableWhen(fn () => true), $deleted->record_id));

        // a table this app does not have cannot be verified
        $messages = Validator::make(['id' => 'x'], ['id' => [ReadableRecord::table('no_such_table', $this->member, self::P1)]])->errors()->all();
        $this->assertStringContainsString('cannot be verified', $messages[0] ?? '');
    }
}
