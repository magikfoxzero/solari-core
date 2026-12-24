<?php

namespace NewSolari\Core\Tests\Feature\Entity;

require_once __DIR__.'/../../Support/CapturesLogs.php';
require_once __DIR__.'/../../Support/ContractUser.php';

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\Models\RecordShare;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;
use Tests\TestCase;

/**
 * What sharing refuses, and what the share queries answer (MUT8-CORE, 2026-12-08: the lines of
 * Shareable and RecordShare no test ran):
 *
 *  - a record is not shared with the sharer, with a user of another partition, or by a user who
 *    may not share it (neither owner, its partition's admin nor a system user); nothing is stored;
 *  - a share is revoked only by someone who may share the record; revoking what is not shared
 *    (never, or no longer) answers false;
 *  - the users a record is shared with are the recipients of its live shares whose accounts
 *    exist (not deleted), as a list;
 *  - a share belongs to its partition; forEntity() is one record's shares (its type and id);
 *    withPermission('write') the write shares, withPermission('read') read and write ones;
 *  - a deletion whose shares cannot be read is logged and goes on (the record is deleted, its
 *    shares are left as they were).
 */
class ShareRefusalsAndQueriesTest extends TestCase
{
    use CapturesLogs;
    use RefreshDatabase;

    private const P = 'p-share-refusals';

    private const OWNER = 'u-refusals-owner';

    private const R1 = 'u-refusals-r1';

    private const R2 = 'u-refusals-r2';

    private const R3 = 'u-refusals-r3';

    private const R4 = 'u-refusals-r4';

    private const X = 'u-refusals-x';

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => self::P, 'name' => 'Share refusals']);
        foreach ([self::OWNER, self::R1, self::R2, self::R3, self::R4, self::X] as $id) {
            IdentityUser::create([
                'record_id' => $id, 'partition_id' => self::P, 'username' => str_replace('-', '_', substr($id, 2)),
                'email' => $id.'@example.com', 'password_hash' => 'password', 'is_active' => true,
            ]);
        }
        $this->captureLogs();
    }

    public function test_a_record_is_not_shared_with_the_sharer_outside_its_partition_or_by_who_may_not_share_it(): void
    {
        $note = $this->note();
        $cases = [
            'with yourself' => [$this->user(self::OWNER), $this->user(self::OWNER), 'Cannot share a record with yourself'],
            'with a user of another partition' => [new ContractUser(self::R1, 'p-elsewhere'), $this->user(self::OWNER), 'Cannot share with users outside your partition'],
            'by a member who does not own it' => [$this->user(self::R1), $this->user(self::R2), 'You do not have permission to share this record'],
        ];

        foreach ($cases as $case => [$recipient, $sharer, $message]) {
            try {
                $note->shareWith($recipient, $sharer);
                $this->fail("$case: shared");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage(), $case);
            }
        }
        $this->assertSame(0, DB::table('record_shares')->count());
    }

    public function test_a_share_is_revoked_only_by_who_may_share_and_revoking_what_is_not_shared_answers_false(): void
    {
        $note = $this->note();
        $share = $note->shareWith($this->user(self::R1), $this->user(self::OWNER));

        try {
            $note->unshareWith($this->user(self::R1), $this->user(self::R2));
            $this->fail('a member who does not own it revoked a share');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('You do not have permission to revoke shares on this record', $e->getMessage());
        }
        $this->assertSame([0, null], $this->revocation($share->record_id));

        $this->assertFalse($note->unshareWith($this->user(self::R2), $this->user(self::OWNER)), 'never shared with them');
        $this->assertTrue($note->unshareWith($this->user(self::R1), $this->user(self::OWNER)));
        $this->assertFalse($note->unshareWith($this->user(self::R1), $this->user(self::OWNER)), 'no longer shared with them');
        $this->assertSame([1, self::OWNER], $this->revocation($share->record_id));
    }

    public function test_the_users_a_record_is_shared_with_are_its_live_recipients_whose_accounts_exist(): void
    {
        $note = $this->note();
        $owner = $this->user(self::OWNER);
        // R3's account is deleted after it was shared with them; R2's share expired; X's was revoked
        $note->shareWith($this->user(self::R3), $owner);
        $note->shareWith($this->user(self::R1), $owner);
        $expiring = $note->shareWith($this->user(self::R2), $owner, 'read', null, now()->addHour());
        $note->shareWith($this->user(self::R4), $owner, 'write');
        $note->shareWith($this->user(self::X), $owner);
        $expiring->forceFill(['expires_at' => now()->subMinute()])->save();
        $note->unshareWith($this->user(self::X), $owner);
        DB::table('identity_users')->where('record_id', self::R3)->update(['deleted' => true]);

        $users = $note->getSharedWithUsers();

        $this->assertSame([0, 1], $users->keys()->all(), 'a list');
        $ids = [];
        foreach ($users as $user) {
            $this->assertInstanceOf(IdentityUser::class, $user);
            $ids[] = $user->getKey();
        }
        sort($ids);
        $this->assertSame([self::R1, self::R4], $ids);
    }

    public function test_a_share_belongs_to_its_partition_and_is_found_by_its_record_and_by_permission(): void
    {
        $a = $this->note();
        $b = $this->note();
        $owner = $this->user(self::OWNER);
        $read = $a->shareWith($this->user(self::R1), $owner)->record_id;
        $write = $a->shareWith($this->user(self::R2), $owner, 'write')->record_id;
        $elsewhere = $b->shareWith($this->user(self::R1), $owner, 'write')->record_id;
        // a row of A's id under another morph alias of Note (older data) is not one of A's shares
        $aliases = array_values(array_diff(RecordAccess::morphAliases($a), [$a->getMorphClass()]));
        $this->assertNotSame([], $aliases, 'Note has another morph alias');
        $underAlias = $this->rawShare($a, $aliases[0], self::X, 'write');

        $share = RecordShare::findOrFail($read);
        $this->assertSame(self::P, $share->partition()->firstOrFail()->getKey());

        $ofA = fn (): Builder => RecordShare::forEntity($a->getMorphClass(), $a->record_id);
        $this->assertSame($this->sorted([$read, $write]), $this->ids($ofA()));
        $this->assertSame([$write], $this->ids($ofA()->withPermission('write')));
        $this->assertSame($this->sorted([$read, $write]), $this->ids($ofA()->withPermission('read')));
        $this->assertSame($this->sorted([$write, $elsewhere, $underAlias]), $this->ids(RecordShare::withPermission('write')));
        $this->assertSame($this->sorted([$read, $write, $elsewhere, $underAlias]), $this->ids(RecordShare::withPermission('read')));
    }

    /** Not logged and passed over: a deadlock there has rolled back the transaction the rest would run in. */
    public function test_a_deletion_whose_shares_cannot_be_read_fails_and_stores_nothing(): void
    {
        $note = $this->note();
        $share = $note->shareWith($this->user(self::R1), $this->user(self::OWNER));
        // the deletion's read of the record's shares fails (and only that query)
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($note): void {
            if (preg_match('/^select [`"]?record_id[`"]? from [`"]?record_shares[`"]? /i', $sql) === 1 && in_array($note->record_id, $bindings, true)) {
                throw new \RuntimeException('record_shares cannot be read');
            }
        });

        try {
            $note->delete();
            $this->fail('the deletion went on');
        } catch (\RuntimeException $e) {
            $this->assertSame('record_shares cannot be read', $e->getMessage());
        }

        $this->assertFalse((bool) DB::table('notes')->where('record_id', $note->record_id)->value('deleted'), 'the record stays');
        $this->assertSame([0, null], $this->revocation($share->record_id), 'and its share');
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

    private function rawShare(Note $note, string $type, string $with, string $permission): string
    {
        $id = (string) Str::uuid();
        DB::table('record_shares')->insert([
            'record_id' => $id, 'shareable_type' => $type, 'shareable_id' => $note->record_id, 'shared_with_user_id' => $with,
            'permission' => $permission, 'shared_by' => self::OWNER, 'partition_id' => self::P, 'created_by' => self::OWNER,
            'deleted' => false, 'deleted_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * @param  Builder<RecordShare>  $query
     * @return list<string>
     */
    private function ids(Builder $query): array
    {
        $ids = [];
        foreach ($query->pluck('record_id') as $id) {
            $ids[] = (string) $id;
        }

        return $this->sorted($ids);
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /** @return array{0: int, 1: mixed} deleted (0/1), deleted_by */
    private function revocation(string $shareId): array
    {
        $row = DB::table('record_shares')->where('record_id', $shareId)->first();
        $this->assertNotNull($row);

        return [(int) $row->deleted, $row->deleted_by];
    }
}
