<?php

namespace NewSolari\Core\Entity\Traits {
    /*
     * An app without the websocket package (most module services): Shareable's unqualified
     * class_exists() resolves to this function first (PHP's fallback for an unqualified function
     * call in a namespace), which answers as the global one does unless a test of this file says
     * the package is absent. PHPUnit loads every test file before running any test, so this is
     * defined before the trait's first call in the process and every later call goes through it.
     */
    if (! \function_exists(__NAMESPACE__.'\class_exists')) {
        function class_exists(string $class, bool $autoload = true): bool
        {
            if (\NewSolari\Core\Tests\Feature\Entity\WebSocketPackage::$absent
                && ltrim($class, '\\') === \NewSolari\WebSocket\Events\ChannelAccessRevoked::class) {
                return false;
            }

            return \class_exists($class, $autoload);
        }
    }
}

namespace NewSolari\Core\Tests\Feature\Entity {
    require_once __DIR__.'/../../Support/CapturesLogs.php';
    require_once __DIR__.'/../../Support/ContractUser.php';

    use Illuminate\Foundation\Testing\RefreshDatabase;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Event;
    use Illuminate\Support\Str;
    use NewSolari\Core\Services\RealtimeConnections;
    use NewSolari\Core\Tests\Support\CapturesLogs;
    use NewSolari\Core\Tests\Support\ContractUser;
    use NewSolari\Identity\Models\IdentityPartition;
    use NewSolari\Identity\Models\IdentityUser;
    use NewSolari\Notes\Models\Note;
    use NewSolari\WebSocket\Events\ChannelAccessRevoked;
    use Tests\TestCase;

    /**
     * Who is told that they lost access to a shared record's realtime channel (MUT8-CORE,
     * 2026-12-08: Shareable's lines no test ran). For a model class that names a channel
     * (getBroadcastChannelInfo(), overridden in a child class):
     *
     *  - deleting the record tells each recipient of a live share, once, that the resource was
     *    deleted; an expired or revoked share's recipient is not told;
     *  - in an app without the websocket package, core tells them itself (RealtimeConnections: the
     *    notice and the end of their connections) for a revoked share and a deleted record, and no
     *    websocket event is dispatched;
     *  - a notice that fails is logged with who, which channel and why, and the revocation stands.
     */
    class ShareRevocationNoticesTest extends TestCase
    {
        use CapturesLogs;
        use RefreshDatabase;

        private const P = 'p-share-notices';

        private const OWNER = 'u-notices-owner';

        private const R1 = 'u-notices-r1';

        private const R2 = 'u-notices-r2';

        private const R3 = 'u-notices-r3';

        private const X = 'u-notices-x';

        protected function setUp(): void
        {
            parent::setUp();

            WebSocketPackage::$absent = false;
            IdentityPartition::create(['record_id' => self::P, 'name' => 'Share notices']);
            foreach ([self::OWNER, self::R1, self::R2, self::R3, self::X] as $id) {
                IdentityUser::create([
                    'record_id' => $id, 'partition_id' => self::P, 'username' => str_replace('-', '_', substr($id, 2)),
                    'email' => $id.'@example.com', 'password_hash' => 'password', 'is_active' => true,
                ]);
            }
            $this->captureLogs();
        }

        protected function tearDown(): void
        {
            WebSocketPackage::$absent = false;
            parent::tearDown();
        }

        public function test_deleting_a_record_with_a_channel_tells_each_live_recipient_once_that_it_was_deleted(): void
        {
            Event::fake([ChannelAccessRevoked::class]);
            $note = $this->announcingNote();
            $note->shareWith($this->user(self::R1), $this->user(self::OWNER));
            $note->shareWith($this->user(self::R2), $this->user(self::OWNER), 'write');
            $expiring = $note->shareWith($this->user(self::R3), $this->user(self::OWNER), 'read', null, now()->addHour());
            $expiring->forceFill(['expires_at' => now()->subMinute()])->save();
            $note->shareWith($this->user(self::X), $this->user(self::OWNER));
            $this->assertTrue($note->unshareWith($this->user(self::X), $this->user(self::OWNER)));

            $note->delete();

            $told = Event::dispatched(ChannelAccessRevoked::class, fn (ChannelAccessRevoked $e): bool => $e->reason === 'resource_deleted')
                ->map(fn (array $args): array => [$args[0]->userId, $args[0]->channelType, $args[0]->resourceId])
                ->sort()->values()->all();
            $this->assertSame([[self::R1, 'note', $note->record_id], [self::R2, 'note', $note->record_id]], $told);
        }

        public function test_without_the_websocket_package_core_tells_the_recipient_itself_and_no_event_is_dispatched(): void
        {
            Event::fake([ChannelAccessRevoked::class]);
            $realtime = new RecordingRealtime;
            $this->app->instance(RealtimeConnections::class, $realtime);
            $note = $this->announcingNote();
            $note->shareWith($this->user(self::R1), $this->user(self::OWNER));
            $note->shareWith($this->user(self::R2), $this->user(self::OWNER));

            WebSocketPackage::$absent = true;
            $this->assertTrue($note->unshareWith($this->user(self::R1), $this->user(self::OWNER)));
            $note->delete();

            $this->assertSame([
                [self::R1, 'note', $note->record_id, 'share_revoked'],
                [self::R2, 'note', $note->record_id, 'resource_deleted'],
            ], $realtime->calls);
            Event::assertNotDispatched(ChannelAccessRevoked::class);
            $this->assertSame([], $this->loggedContexts('warning', 'Channel access revoked: realtime notice/termination failed'));
        }

        public function test_a_notice_that_fails_is_logged_and_the_revocation_stands(): void
        {
            Event::fake([ChannelAccessRevoked::class]);
            $this->app->instance(RealtimeConnections::class, new FailingRealtime);
            $note = $this->announcingNote();
            $share = $note->shareWith($this->user(self::R1), $this->user(self::OWNER));

            WebSocketPackage::$absent = true;
            $this->assertTrue($note->unshareWith($this->user(self::R1), $this->user(self::OWNER)));

            $row = DB::table('record_shares')->where('record_id', $share->record_id)->first();
            $this->assertNotNull($row);
            $this->assertSame([1, self::OWNER], [(int) $row->deleted, $row->deleted_by]);
            $this->assertLoggedOnce('warning', 'Channel access revoked: realtime notice/termination failed', [
                'user_id' => self::R1,
                'channel_type' => 'note',
                'resource_id' => $note->record_id,
                'reason' => 'share_revoked',
                'error' => 'the realtime server is down',
            ]);
            Event::assertNotDispatched(ChannelAccessRevoked::class);
        }

        private function user(string $id): ContractUser
        {
            return new ContractUser($id, self::P);
        }

        private function announcingNote(): AnnouncingNote
        {
            $note = new AnnouncingNote;
            $note->forceFill([
                'record_id' => (string) Str::uuid(), 'partition_id' => self::P, 'created_by' => self::OWNER,
                'title' => 'Announced', 'content' => 'body', 'is_public' => false,
            ])->save();

            return $note;
        }
    }

    /** Whether the app under test has the websocket package (the class_exists() above). */
    final class WebSocketPackage
    {
        public static bool $absent = false;
    }

    /** A note class that announces revocations on a channel of its own (the trait's extension point). */
    class AnnouncingNote extends Note
    {
        protected function getBroadcastChannelInfo(): ?array
        {
            return ['type' => 'note', 'id' => (string) $this->record_id];
        }
    }

    /** Stands in for RealtimeConnections (final): records what it was asked to tell. */
    final class RecordingRealtime
    {
        /** @var list<array{0: string, 1: string, 2: string, 3: string}> */
        public array $calls = [];

        public function channelAccessRevoked(string $userId, string $channelType, string $resourceId, string $reason = 'access_revoked'): void
        {
            $this->calls[] = [$userId, $channelType, $resourceId, $reason];
        }
    }

    /** A RealtimeConnections whose notice fails. */
    final class FailingRealtime
    {
        public function channelAccessRevoked(string $userId, string $channelType, string $resourceId, string $reason = 'access_revoked'): void
        {
            throw new \RuntimeException('the realtime server is down');
        }
    }
}
