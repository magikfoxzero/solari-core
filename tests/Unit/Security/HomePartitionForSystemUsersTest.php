<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Security\HomePartitionForSystemUsers;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * `partition.home`: a system user works in their home partition on the routes of the modules whose
 * data is the user's own (bottles, notifications, friends, private messages); nobody else's
 * request partition changes, and the partition is never the client's.
 */
class HomePartitionForSystemUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_system_user_working_elsewhere_works_in_their_home_partition(): void
    {
        $this->partition('home-a');
        $request = $this->requestFor($this->user('home-a', true), 'other-b');

        $this->assertSame('home-a', $this->partitionSeenBy($request));
    }

    /**
     * The home partition is looked up, as AuthenticationMiddleware looks up a selected one: a
     * soft-deleted home partition is never worked in - 404 'Partition not found', the app's answer
     * for a partition that is gone (bottles' PartitionGoneTest). It was set without a lookup.
     */
    public function test_a_system_user_whose_home_partition_is_soft_deleted_is_refused(): void
    {
        $this->partition('home-a');
        // a raw update: through the model the soft delete cascades to the partition's users
        DB::table('identity_partitions')->where('record_id', 'home-a')->update(['deleted' => true]);

        $this->assertRefused($this->requestFor($this->user('home-a', true), 'other-b'));
    }

    public function test_a_system_user_whose_home_partition_is_missing_is_refused(): void
    {
        $this->assertRefused($this->requestFor($this->user('home-gone', true), 'other-b'));
    }

    /** Deactivated is not deleted: open to system users, as everywhere (they manage partitions). */
    public function test_a_system_user_whose_home_partition_is_deactivated_still_works_in_it(): void
    {
        $this->partition('home-a', active: false);

        $this->assertSame('home-a', $this->partitionSeenBy($this->requestFor($this->user('home-a', true), 'other-b')));
    }

    private function partition(string $id, bool $active = true): void
    {
        IdentityPartition::create(['record_id' => $id, 'name' => 'Home '.$id, 'is_active' => $active]);
    }

    private function assertRefused(Request $request): void
    {
        $ran = false;
        $response = (new HomePartitionForSystemUsers)->handle($request, function () use (&$ran): Response {
            $ran = true;

            return new Response('');
        });

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Partition not found', json_decode((string) $response->getContent(), true)['result'] ?? null);
        $this->assertFalse($ran, 'the request ran in a partition that is not there');
    }

    public function test_a_regular_users_request_partition_is_left_as_it_is(): void
    {
        // AuthenticationMiddleware never lets it differ from the home partition; the middleware
        // does not touch it either way
        $request = $this->requestFor($this->user('home-a', false), 'home-a');

        $this->assertSame('home-a', $this->partitionSeenBy($request));
    }

    public function test_without_an_authenticated_user_nothing_is_set(): void
    {
        $request = Request::create('/api/bottles', 'GET', server: ['HTTP_X_PARTITION_ID' => 'client-choice']);

        $this->assertNull($this->partitionSeenBy($request), 'a header never becomes the partition');
    }

    private function user(string $home, bool $system): IdentityUser
    {
        $user = new IdentityUser;
        $user->forceFill(['record_id' => 'hp-user', 'partition_id' => $home, 'is_system_user' => $system, 'is_active' => true]);

        return $user;
    }

    private function requestFor(IdentityUser $user, string $validated): Request
    {
        $request = Request::create('/api/bottles', 'GET', server: ['HTTP_X_PARTITION_ID' => $validated]);
        $request->attributes->set('authenticated_user', $user);
        $request->attributes->set(PartitionContext::ATTRIBUTE, $validated);

        return $request;
    }

    private function partitionSeenBy(Request $request): ?string
    {
        $seen = null;
        (new HomePartitionForSystemUsers)->handle($request, function (Request $r) use (&$seen): Response {
            $seen = PartitionContext::validated($r);

            return new Response('');
        });

        return $seen;
    }
}
