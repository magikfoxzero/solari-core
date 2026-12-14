<?php

namespace NewSolari\Core\Tests\Feature\Entity;

require_once __DIR__.'/../../Support/CapturesLogs.php';
require_once __DIR__.'/../../Support/ContractUser.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\Models\RecordShare;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;
use NewSolari\WebSocket\Events\ChannelAccessRevoked;
use Tests\TestCase;

/**
 * A record share's own rules and Shareable's (MUT8-CORE, 2026-12-08: their mutation survivors):
 *
 *  - a share with an expiry in the past is expired (active() leaves it out, it grants nothing); one
 *    without an expiry never expires; a deleted share grants nothing; a write share grants update;
 *  - sharing again updates the recipient's row: its creator stays, the new sharer is its updater
 *    and sharer; a live row under another alias of the model is revoked by the sharer, a revoked
 *    one keeps its revoker;
 *  - a system user may share any record, whatever their home partition; its owner and its
 *    partition's admins only while they work in the record's partition;
 *  - deleting a shared record without a signed-in user (the console) revokes its shares as the
 *    record's owner and logs it;
 *  - a model class may announce revocations through its own channel (getBroadcastChannelInfo(),
 *    overridden in a child class); one that names none (the trait's default) announces nothing;
 *  - shares() is the record's rows.
 */
class ShareRulesTest extends TestCase
{
    use CapturesLogs;
    use RefreshDatabase;

    private const P = 'p-share-rules';

    private const OWNER = 'u-share-owner';

    private const ADMIN = 'u-share-admin';

    private const R1 = 'u-share-r1';

    private const R2 = 'u-share-r2';

    private const X = 'u-share-x';

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => self::P, 'name' => 'Share rules']);
        foreach ([self::OWNER, self::ADMIN, self::R1, self::R2, self::X] as $id) {
            IdentityUser::create([
                'record_id' => $id, 'partition_id' => self::P, 'username' => str_replace('-', '_', substr($id, 2)),
                'email' => $id.'@example.com', 'password_hash' => 'password', 'is_active' => true,
            ]);
        }
        $this->captureLogs();
    }

    public function test_an_expired_or_deleted_share_grants_nothing_and_a_write_share_grants_update(): void
    {
        $share = $this->note()->shareWith($this->user(self::R1), $this->user(self::OWNER), 'write', null, now()->addHour());

        $this->assertFalse($share->isExpired());
        $this->assertTrue($share->hasWritePermission());
        $this->assertTrue($share->canUserAccess($this->user(self::R1), 'update'));
        $this->assertSame([$share->record_id], RecordShare::active()->pluck('record_id')->all());

        $share->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->assertTrue($share->isExpired());
        $this->assertFalse($share->canUserAccess($this->user(self::R1), 'view'));
        $this->assertSame([], RecordShare::active()->pluck('record_id')->all());

        $share->forceFill(['expires_at' => null])->save();
        $this->assertFalse($share->isExpired(), 'no expiry');
        $this->assertTrue($share->canUserAccess($this->user(self::R1), 'view'));
        $share->deleted = true;
        $this->assertFalse($share->canUserAccess($this->user(self::R1), 'view'), 'deleted');
    }

    public function test_sharing_again_updates_the_row_and_revokes_live_rows_under_another_alias(): void
    {
        $note = $this->note();
        $others = array_values(array_diff(RecordAccess::morphAliases($note), [$note->getMorphClass()]));
        $this->assertNotSame([], $others, 'Note has another morph alias');
        $live = $this->rawShare($note, $others[0], self::R1, false, null);
        $revoked = $this->rawShare($note, $others[0], self::R2, true, self::X);

        $first = $note->shareWith($this->user(self::R1), $this->user(self::OWNER));
        $note->shareWith($this->user(self::R2), $this->user(self::OWNER));

        $this->assertSame([1, self::OWNER], $this->revocation($live), 'a live row under another alias: revoked by the sharer');
        $this->assertSame([1, self::X], $this->revocation($revoked), 'a revoked one keeps its revoker');

        $again = $note->shareWith($this->user(self::R1), new ContractUser(self::ADMIN, self::P, adminOf: [self::P]), 'write');
        $row = RecordShare::withoutGlobalScopes()->findOrFail($first->record_id);
        $this->assertSame($first->record_id, $again->record_id, 'the same row');
        $this->assertSame([self::OWNER, self::ADMIN, self::ADMIN, 'write', false], [$row->created_by, $row->updated_by, $row->shared_by, $row->permission, (bool) $row->deleted]);
        $this->assertSame(2, $note->shares()->where('shareable_type', $note->getMorphClass())->count(), 'shares(): the record\'s rows');
    }

    public function test_a_system_user_may_share_whatever_their_home_partition(): void
    {
        $this->assertTrue($this->note()->canUserShare(new ContractUser('u-share-sys', 'p-elsewhere', system: true)));
        $this->assertFalse($this->note()->canUserShare(new ContractUser(self::X, 'p-elsewhere')));
    }

    public function test_the_owner_or_an_admin_of_the_records_partition_working_in_another_partition_may_not_share_it(): void
    {
        $note = $this->note();
        $this->assertTrue($note->canUserShare($this->user(self::OWNER)), 'the owner, in the record\'s partition');
        $this->assertTrue($note->canUserShare(new ContractUser(self::ADMIN, self::P, adminOf: [self::P])), 'its admin, there');

        $this->assertFalse($note->canUserShare(new ContractUser(self::OWNER, 'p-elsewhere')), 'the owner, working elsewhere');
        $this->assertFalse($note->canUserShare(new ContractUser(self::ADMIN, 'p-elsewhere', adminOf: [self::P])), 'its admin, working elsewhere');
    }

    public function test_deleting_a_shared_record_without_a_signed_in_user_revokes_its_shares_as_its_owner_and_logs_it(): void
    {
        $note = $this->note();
        $share = $note->shareWith($this->user(self::R1), $this->user(self::OWNER));

        $note->delete();

        $this->assertSame([1, self::OWNER], $this->revocation($share->record_id));
        $this->assertSame(
            [['model_type' => Note::class, 'model_id' => $note->record_id, 'deleted_by' => self::OWNER]],
            $this->loggedContexts('info', 'Shareable: Deleting shares in CLI context'),
        );
    }

    public function test_a_child_model_class_announces_revocations_through_its_own_channel(): void
    {
        Event::fake([ChannelAccessRevoked::class]);
        // a model that names no channel (the trait's default) announces nothing
        $plain = $this->note();
        $plain->shareWith($this->user(self::R1), $this->user(self::OWNER));
        $this->assertTrue($plain->unshareWith($this->user(self::R1), $this->user(self::OWNER)));
        Event::assertNotDispatched(ChannelAccessRevoked::class);

        $note = new BroadcastingNote;
        $note->forceFill([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::P, 'created_by' => self::OWNER,
            'title' => 'Announced', 'content' => 'body', 'is_public' => false,
        ])->save();
        $note->shareWith($this->user(self::R1), $this->user(self::OWNER));

        $this->assertTrue($note->unshareWith($this->user(self::R1), $this->user(self::OWNER)));

        Event::assertDispatched(ChannelAccessRevoked::class, fn (ChannelAccessRevoked $e): bool => $e->userId === self::R1
            && $e->channelType === 'note' && $e->resourceId === $note->record_id);
    }

    private function user(string $id): ContractUser
    {
        return new ContractUser($id, self::P);
    }

    private function note(): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::P, 'created_by' => self::OWNER,
            'title' => 'Shared', 'content' => 'body', 'is_public' => false,
        ])->save();

        return $note;
    }

    private function rawShare(Note $note, string $type, string $with, bool $deleted, ?string $deletedBy): string
    {
        $id = (string) Str::uuid();
        DB::table('record_shares')->insert([
            'record_id' => $id, 'shareable_type' => $type, 'shareable_id' => $note->record_id, 'shared_with_user_id' => $with,
            'permission' => 'read', 'shared_by' => self::OWNER, 'partition_id' => self::P, 'created_by' => self::OWNER,
            'deleted' => $deleted, 'deleted_by' => $deletedBy, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** @return array{0: int, 1: mixed} deleted (0/1), deleted_by */
    private function revocation(string $shareId): array
    {
        $row = DB::table('record_shares')->where('record_id', $shareId)->first();
        $this->assertNotNull($row);

        return [(int) $row->deleted, $row->deleted_by];
    }
}

/** A note class that announces revocations on a channel of its own (the trait's extension point). */
class BroadcastingNote extends Note
{
    protected function getBroadcastChannelInfo(): ?array
    {
        return ['type' => 'note', 'id' => (string) $this->record_id];
    }
}
