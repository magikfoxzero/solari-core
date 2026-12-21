<?php

namespace NewSolari\Core\Tests\Unit\Http;

require_once __DIR__.'/../../Support/CapturesLogs.php';
require_once __DIR__.'/../../Support/ContractUser.php';

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Contracts\PartitionAppServiceContract;
use NewSolari\Core\Deletion\RecentlyDeleted;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Http\RecentlyDeletedController;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Core\Tests\Support\ContractUser;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/**
 * How "Recently deleted"'s two routes answer when there is nothing to work in, or when something
 * fails while they run (MUT8-CORE, 2026-12-08: RecentlyDeletedController's catch blocks and its
 * no-partition answers had no test). A caller with no working partition lists nothing and restores
 * nothing (the same 404 as a record that does not exist), without asking any module; a refusal raised
 * inside (an HTTP exception, a prepared response, an authentication, authorization or validation
 * failure: a module's own refusal of a restore, as a folder whose name was taken since) is passed on
 * to the exception handler unchanged; any other failure is the route's own 500 with a fixed message,
 * logged at error level with who, where and what failed.
 */
class RecentlyDeletedRouteFailuresTest extends TestCase
{
    use CapturesLogs;

    /** what the partition app service was asked (its first question fails when a failure is set) */
    private int $asked = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        $this->captureLogs();
        // the restore runs in WriteLock::transaction(EntityRelationship::class, ...): on SQLite its first
        // statement is a no-op write to core's entity_relationships, which every migrated database has;
        // this test's database is not migrated (SQLite sweep, 2026-12-19; on MySQL the lock is no statement)
        $relationships = new EntityRelationship;
        if ($relationships->getConnection()->getDriverName() === 'sqlite' && ! Schema::hasTable($relationships->getTable())) {
            Schema::create($relationships->getTable(), fn (Blueprint $t) => $t->string($relationships->getKeyName())->primary());
        }
    }

    public function test_a_caller_with_no_working_partition_lists_nothing_without_asking_a_module(): void
    {
        $this->appsFailWith(new \RuntimeException('no module may be asked'));

        $response = $this->controller()->index($this->requestBy(new ContractUser('u-1', null)));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            ['value' => true, 'result' => ['items' => [], 'truncated' => false, 'limit' => RecentlyDeleted::LIMIT], 'code' => 200],
            $response->getData(true)
        );
        $this->assertSame(0, $this->asked);
    }

    public function test_a_caller_with_no_working_partition_restores_nothing(): void
    {
        $this->appsFailWith(new \RuntimeException('no module may be asked'));

        $response = $this->controller()->restore($this->requestBy(new ContractUser('u-1', '')), 'tags', 'rec-1');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['value' => false, 'result' => RecentlyDeleted::NOT_FOUND, 'code' => 404], $response->getData(true));
        $this->assertSame(0, $this->asked);
    }

    public function test_a_list_that_fails_is_the_routes_500_and_is_logged(): void
    {
        $this->appsFailWith(new \RuntimeException('the database went away'));

        $response = $this->controller()->index($this->requestBy(new ContractUser('u-1', 'p-a')));

        $this->assertSame(1, $this->asked, 'a module was asked, and that failed');
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(['value' => false, 'result' => 'Failed to list the deleted records', 'code' => 500], $response->getData(true));
        $this->assertLoggedOnce('error', 'Failed to list the deleted records', [
            'user_id' => 'u-1',
            'partition_id' => 'p-a',
            'exception' => \RuntimeException::class,
            'error' => 'the database went away',
        ]);
    }

    public function test_a_restore_that_fails_is_the_routes_500_and_is_logged(): void
    {
        $this->appsFailWith(new \RuntimeException('the database went away'));

        $response = $this->controller()->restore($this->requestBy(new ContractUser('u-1', 'p-a')), 'tags', 'rec-1');

        $this->assertSame(1, $this->asked, 'the module was asked, and that failed');
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(['value' => false, 'result' => 'Failed to restore the record', 'code' => 500], $response->getData(true));
        $this->assertLoggedOnce('error', 'Failed to restore the record', [
            'type' => 'tags',
            'record_id' => 'rec-1',
            'user_id' => 'u-1',
            'exception' => \RuntimeException::class,
            'error' => 'the database went away',
        ]);
    }

    public function test_a_refusal_raised_inside_either_route_is_passed_on_unchanged(): void
    {
        $refusals = [
            new AccessDeniedHttpException('a module refused'),
            new HttpResponseException(new JsonResponse(['taken' => true], 409)),
            new AuthenticationException('signed out'),
            new AuthorizationException('not yours'),
            ValidationException::withMessages(['name' => ['That name is taken']]),
        ];
        foreach (['index', 'restore'] as $route) {
            foreach ($refusals as $refusal) {
                $this->appsFailWith($refusal);
                try {
                    $route === 'index'
                        ? $this->controller()->index($this->requestBy(new ContractUser('u-1', 'p-a')))
                        : $this->controller()->restore($this->requestBy(new ContractUser('u-1', 'p-a')), 'tags', 'rec-1');
                    $this->fail(get_class($refusal)." was answered by {$route} itself");
                } catch (\Throwable $passedOn) {
                    $this->assertSame($refusal, $passedOn, $route);
                }
            }
        }
        $this->assertSame([], $this->loggedMessages('error'));
    }

    private function controller(): RecentlyDeletedController
    {
        return new RecentlyDeletedController;
    }

    private function requestBy(ContractUser $user): Request
    {
        $request = Request::create('/api/recently-deleted', 'GET');
        $request->attributes->set('authenticated_user', $user);

        return $request;
    }

    /** The partition app service: its every question fails with $failure (and is counted). */
    private function appsFailWith(\Throwable $failure): void
    {
        $this->asked = 0;
        $test = $this;
        $this->app->instance(PartitionAppServiceContract::class, new class($failure, $test) implements PartitionAppServiceContract
        {
            public function __construct(private \Throwable $failure, private RecentlyDeletedRouteFailuresTest $test) {}

            public function isEnabled(string $partitionId, string $pluginId): bool
            {
                $this->test->noteAsked();
                throw $this->failure;
            }

            public function isAdminOnly(string $partitionId, string $pluginId): bool
            {
                $this->test->noteAsked();
                throw $this->failure;
            }

            public function shouldExcludeMetaApp(string $partitionId, string $pluginId): bool
            {
                $this->test->noteAsked();
                throw $this->failure;
            }
        });
    }

    public function noteAsked(): void
    {
        $this->asked++;
    }
}
