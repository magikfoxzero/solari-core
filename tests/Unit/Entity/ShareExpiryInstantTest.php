<?php

namespace NewSolari\Core\Tests\Unit\Entity;

require_once __DIR__.'/../../Support/ContractUser.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Entity\Models\RecordShare;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * A share ends at its expiry instant, for the share itself as for every query that reads shares
 * (MUT8-CORE, 2026-12-08). The queries - RecordShare::active(), Shareable::userHasShareAccess(),
 * RecordAccess, MiniAppBase's and MetaAppBase's visibility scopes - keep a share only while
 * `expires_at > now()`; RecordShare::isExpired() said `expires_at < now()`, so at the instant itself
 * the share was expired to every query and live to canUserAccess() (what a preloaded share answers:
 * BlockNote::userHasShareAccess()). Its doc comment promised consistency with active().
 */
class ShareExpiryInstantTest extends TestCase
{
    use RefreshDatabase;

    private const AT = '2026-12-08 10:00:00';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_share_is_expired_from_its_expiry_instant_on_as_every_share_query_reads_it(): void
    {
        IdentityPartition::create(['record_id' => 'p-a', 'name' => 'Share expiry']);
        foreach (['u-share-1', 'u-owner'] as $id) { // record_shares' user columns are keys
            IdentityUser::create([
                'record_id' => $id, 'partition_id' => 'p-a', 'username' => str_replace('-', '_', $id).'_expiry',
                'email' => $id.'@example.com', 'password_hash' => 'password', 'is_active' => true,
            ]);
        }
        $recipient = new ContractUser('u-share-1', 'p-a');
        DB::table('record_shares')->insert([
            'record_id' => 'rs-instant-1',
            'shareable_type' => 'notes',
            'shareable_id' => 'note-1',
            'shared_with_user_id' => 'u-share-1',
            'permission' => 'write',
            'shared_by' => 'u-owner',
            'expires_at' => self::AT,
            'partition_id' => 'p-a',
            'created_by' => 'u-owner',
            'deleted' => false,
            'created_at' => '2026-12-01 09:00:00',
            'updated_at' => '2026-12-01 09:00:00',
        ]);
        $share = RecordShare::query()->withoutGlobalScopes()->whereKey('rs-instant-1')->firstOrFail();

        // a second before: live, to the share and to the query
        Carbon::setTestNow(self::AT);
        Carbon::setTestNow(Carbon::now()->subSecond());
        $this->assertFalse($share->isExpired());
        $this->assertTrue($share->canUserAccess($recipient, 'view'));
        $this->assertTrue($share->canUserAccess($recipient, 'update'));
        $this->assertTrue(RecordShare::query()->withoutGlobalScopes()->active()->whereKey('rs-instant-1')->exists());

        // at its expiry instant: expired, to the query and to the share alike
        Carbon::setTestNow(self::AT);
        $this->assertFalse(RecordShare::query()->withoutGlobalScopes()->active()->whereKey('rs-instant-1')->exists(), 'the query: expired');
        $this->assertTrue($share->isExpired(), 'the share: expired, as the query reads it');
        $this->assertFalse($share->canUserAccess($recipient, 'view'));
        $this->assertFalse($share->canUserAccess($recipient, 'update'));
    }

    /**
     * Shareable::userHasShareAccess() takes the first share its query finds, so the query itself must
     * leave expired ones out: an expired share of the record never hides a live one (MUT8-CORE,
     * 2026-12-12; the final complete run's survivor 57e8305f). Two rows for one record and user exist
     * only in two partitions (the unique key holds the partition; shareWith() writes the record's
     * own), so the second is written raw here, the expired one where every order reads it first
     * (partition, key and insertion order alike).
     */
    public function test_an_expired_share_of_the_record_never_hides_a_live_one(): void
    {
        foreach (['p-a', 'p-b'] as $partition) {
            IdentityPartition::create(['record_id' => $partition, 'name' => 'Share expiry '.$partition]);
        }
        foreach (['u-share-1', 'u-owner'] as $id) {
            IdentityUser::create([
                'record_id' => $id, 'partition_id' => 'p-a', 'username' => str_replace('-', '_', $id).'_hidden',
                'email' => $id.'@example.com', 'password_hash' => 'password', 'is_active' => true,
            ]);
        }
        $record = new ShareExpiryProbe;
        $record->record_id = 'note-1';
        foreach ([['rs-a-expired', 'p-a', 'write', '2026-12-01 10:00:00'], ['rs-b-live', 'p-b', 'read', null]] as [$id, $partition, $permission, $expires]) {
            DB::table('record_shares')->insert([
                'record_id' => $id, 'shareable_type' => $record->getShareableType(), 'shareable_id' => 'note-1',
                'shared_with_user_id' => 'u-share-1', 'permission' => $permission, 'shared_by' => 'u-owner',
                'expires_at' => $expires, 'partition_id' => $partition, 'created_by' => 'u-owner', 'deleted' => false,
                'created_at' => '2026-11-30 09:00:00', 'updated_at' => '2026-11-30 09:00:00',
            ]);
        }
        Carbon::setTestNow(self::AT);
        $recipient = new ContractUser('u-share-1', 'p-a');

        $this->assertTrue($record->userHasShareAccess($recipient, 'view'), 'the live read share is found past the expired one');
        $this->assertFalse($record->userHasShareAccess($recipient, 'update'), 'the expired write share lends nothing');
        $this->assertFalse($record->userHasShareAccess(new ContractUser('u-owner', 'p-a'), 'view'), 'only the recipient');
    }
}

/** A shareable record that is never stored: userHasShareAccess() reads only its key and its type. */
final class ShareExpiryProbe extends \Illuminate\Database\Eloquent\Model
{
    use \NewSolari\Core\Entity\Traits\Shareable;

    protected $table = 'share_expiry_probes';

    protected $primaryKey = 'record_id';

    protected $keyType = 'string';

    public $incrementing = false;
}
