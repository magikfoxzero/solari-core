<?php

namespace NewSolari\Core\Tests\Unit\Entity;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use NewSolari\Core\Entity\Scopes\PartitionScope;
use ReflectionMethod;
use Tests\TestCase;

/**
 * PartitionScope read the partition headers itself (preferring X-Partition-ID, then through
 * PartitionContext::current()), so on any request no middleware had validated a partition for
 * (every unauthenticated route) the caller's header chose the partition every query ran in.
 * Now the scope takes only a validated partition (the attribute an authenticating middleware
 * set), a Context partition, or the authenticated user's: never a header, alone, repeated,
 * conflicting or otherwise. Anonymous requests: AnonymousPartitionHeaderTest.
 */
class PartitionScopeHeadersTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    /**
     * @param  array<string, string|list<string>>  $headers
     * @param  array<string, mixed>  $attributes
     */
    private function resolve(array $headers, array $attributes = []): ?string
    {
        Context::forget('partition_id');
        $request = Request::create('/api/x', 'GET');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        foreach ($attributes as $name => $value) {
            $request->attributes->set($name, $value);
        }
        $this->app->instance('request', $request);

        $method = new ReflectionMethod(PartitionScope::class, 'resolvePartitionId');
        $method->setAccessible(true);

        return $method->invoke(new PartitionScope);
    }

    public function test_no_partition_header_is_a_source(): void
    {
        $this->assertNull($this->resolve(['X-Partition-ID' => 'p-1']));
        $this->assertNull($this->resolve(['X-Partition' => 'p-2']));
        $this->assertNull($this->resolve(['X-Partition-ID' => 'p-1', 'X-Partition' => 'p-1']));
        $this->assertNull($this->resolve(['X-Partition-ID' => 'p-1', 'X-Partition' => 'p-2']));
        $this->assertNull($this->resolve(['X-Partition-ID' => ['p-1', 'p-2']]));
    }

    public function test_the_validated_attribute_is_the_partition_whatever_the_headers(): void
    {
        $this->assertSame('validated', $this->resolve(['X-Partition-ID' => 'raw'], ['partition_id' => 'validated']));
        $this->assertSame('validated', $this->resolve([], ['partition_id' => 'validated']));
    }

    public function test_an_empty_or_non_string_attribute_is_no_partition(): void
    {
        $this->assertNull($this->resolve(['X-Partition-ID' => 'raw'], ['partition_id' => '']));
        $this->assertNull($this->resolve(['X-Partition-ID' => 'raw'], ['partition_id' => ['p-1']]));
    }

    /**
     * A middleware that authenticates but sets no partition attribute (the identity service's
     * own auth.api, on /api/auth/* and /api/passkeys/*): the user's partition, not the header.
     * The header came first, so a regular user of A sending X-Partition-ID: B was scoped to B.
     */
    public function test_an_authenticated_user_without_a_validated_partition_works_in_their_own(): void
    {
        $partition = \NewSolari\Identity\Models\IdentityPartition::create(['record_id' => 'partition-hdr-home', 'name' => 'Home']);
        $user = \NewSolari\Identity\Models\IdentityUser::create([
            'record_id' => 'user-hdr-regular',
            'partition_id' => $partition->record_id,
            'username' => 'hdrregular',
            'email' => 'hdrregular@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        \Illuminate\Support\Facades\Auth::setUser($user);

        $this->assertSame('partition-hdr-home', $this->resolve(['X-Partition-ID' => 'partition-foreign']));
    }

    public function test_a_context_partition_comes_first(): void
    {
        $request = Request::create('/api/x', 'GET');
        $request->attributes->set('partition_id', 'validated');
        $this->app->instance('request', $request);
        Context::add('partition_id', 'from-job');

        try {
            $method = new ReflectionMethod(PartitionScope::class, 'resolvePartitionId');
            $method->setAccessible(true);
            $this->assertSame('from-job', $method->invoke(new PartitionScope));
        } finally {
            Context::forget('partition_id');
        }
    }
}
