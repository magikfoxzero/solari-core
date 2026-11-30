<?php

namespace NewSolari\Core\Tests\Unit\Support;

use Illuminate\Support\Facades\Cache;
use NewSolari\Core\Support\UserRateLimit;
use Tests\TestCase;

/**
 * Per-user budget for paid AI requests (files process-ai / uploads with AI, receipts, chat
 * /claude). Counted with an atomic increment before the comparison; the parallel-request race
 * itself is reproduced in the chat suite (RateLimitedCommandTraitTest).
 */
class UserRateLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function user(string $id): object
    {
        return new class($id)
        {
            public function __construct(public string $record_id) {}

            public function getAuthIdentifier(): string
            {
                return $this->record_id;
            }
        };
    }

    public function test_allows_max_attempts_then_reports_seconds_until_the_window_resets(): void
    {
        $alice = $this->user('alice');
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull(UserRateLimit::hit('ai', $alice, 5, 60), "attempt {$i}");
        }

        $retryAfter = UserRateLimit::hit('ai', $alice, 5, 60);

        $this->assertIsInt($retryAfter);
        $this->assertGreaterThanOrEqual(1, $retryAfter);
        $this->assertLessThanOrEqual(60, $retryAfter);
    }

    public function test_budgets_are_per_user_and_per_name(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $this->assertNull(UserRateLimit::hit('files-ai', $alice, 1));
        $this->assertNotNull(UserRateLimit::hit('files-ai', $alice, 1));

        $this->assertNull(UserRateLimit::hit('files-ai', $bob, 1), 'another user');
        $this->assertNull(UserRateLimit::hit('receipts-ai', $alice, 1), 'another budget');
    }

    public function test_remaining_counts_down_to_zero(): void
    {
        $this->assertSame(3, UserRateLimit::remaining('k', 3));
        UserRateLimit::hitKey('k', 3);
        UserRateLimit::hitKey('k', 3);
        $this->assertSame(1, UserRateLimit::remaining('k', 3));
        UserRateLimit::hitKey('k', 3);
        UserRateLimit::hitKey('k', 3); // refused, still counted
        $this->assertSame(0, UserRateLimit::remaining('k', 3));
    }

    public function test_users_without_an_identifier_share_one_budget(): void
    {
        $anonymous = new \stdClass;
        $this->assertSame('unidentified', UserRateLimit::userKey($anonymous));
        $this->assertSame('u-1', UserRateLimit::userKey($this->user('u-1')));
    }
}
