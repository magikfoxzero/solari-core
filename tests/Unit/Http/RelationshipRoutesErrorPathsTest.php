<?php

namespace NewSolari\Core\Tests\Unit\Http;

require_once __DIR__.'/../../Support/CapturesLogs.php';

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Http\BaseController;
use NewSolari\Core\Http\Traits\RelationshipControllerTrait;
use NewSolari\Core\Tests\Support\CapturesLogs;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/**
 * How every relationship route answers when something fails while it runs (MUT8-CORE, 2026-12-08:
 * RelationshipControllerTrait's mutation survivors were its catch blocks). A record that is not
 * there is a 404 "Entity not found", whether the lookup answers null or throws
 * ModelNotFoundException; a refusal raised inside (an HTTP exception, a prepared response, an
 * authentication or authorization failure, a validation refusal) is passed on to the exception
 * handler unchanged, not turned into a 500 (create alone answers a validation refusal itself: a 422
 * naming its first message); anything else - an \Error too - is the action's own 500, logged at
 * error level with the record, the relationship or target named, and the error.
 */
class RelationshipRoutesErrorPathsTest extends TestCase
{
    use CapturesLogs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureLogs();
    }

    /**
     * action => [method, arguments after the request, the 500's message, the log context it carries]
     *
     * @return array<string, array{0: string, 1: list<string>, 2: string, 3: array<string, mixed>}>
     */
    public static function actions(): array
    {
        return [
            'list' => ['listRelationships', ['ent-1'], 'Failed to retrieve relationships', ['entity_id' => 'ent-1']],
            'list by type' => ['listRelationshipsByType', ['ent-1'], 'Failed to retrieve relationships by type', ['entity_id' => 'ent-1']],
            'create' => ['createRelationship', ['ent-1'], 'Failed to create relationship', [
                'entity_id' => 'ent-1', 'target_type' => 'notes', 'target_id' => 'tgt-1', 'relationship_type' => 'related',
            ]],
            'update' => ['updateRelationship', ['ent-1', 'rel-1'], 'Failed to update relationship', ['entity_id' => 'ent-1', 'relationship_id' => 'rel-1']],
            'delete' => ['deleteRelationship', ['ent-1', 'rel-1'], 'Failed to delete relationship', ['entity_id' => 'ent-1', 'relationship_id' => 'rel-1']],
            'sync' => ['syncRelationships', ['ent-1'], 'Failed to sync relationships', ['entity_id' => 'ent-1']],
        ];
    }

    /** @param  list<string>  $args */
    #[DataProvider('actions', validateArgumentCount: false)]
    public function test_a_record_the_lookup_does_not_find_is_a_404(string $method, array $args): void
    {
        foreach ([null, new ModelNotFoundException('No query results')] as $lookup) {
            $response = $this->answer($method, $args, $lookup);

            $this->assertSame(404, $response->getStatusCode());
            $this->assertSame(['value' => false, 'result' => 'Entity not found', 'code' => 404], $response->getData(true));
        }
        $this->assertSame([], $this->loggedMessages('error'));
    }

    /** @param  list<string>  $args */
    #[DataProvider('actions', validateArgumentCount: false)]
    public function test_a_refusal_raised_inside_is_passed_on_unchanged(string $method, array $args): void
    {
        $refusals = [
            new AccessDeniedHttpException('a module refused'),
            new HttpResponseException(new JsonResponse(['teapot' => true], 418)),
            new AuthenticationException('signed out'),
            new AuthorizationException('not yours'),
        ];
        if ($method !== 'createRelationship') {
            $refusals[] = ValidationException::withMessages(['metadata' => ['No metadata here']]);
        }
        foreach ($refusals as $refusal) {
            try {
                $this->answer($method, $args, $refusal);
                $this->fail(get_class($refusal).' was answered by the action itself');
            } catch (\Throwable $passedOn) {
                $this->assertSame($refusal, $passedOn);
            }
        }
        $this->assertSame([], $this->loggedMessages('error'));
    }

    public function test_create_answers_a_validation_refusal_itself_with_its_first_message(): void
    {
        $response = $this->answer('createRelationship', ['ent-1'], ValidationException::withMessages([
            'metadata' => ['No metadata here', 'second'],
            'priority' => ['third'],
        ]));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['value' => false, 'result' => 'Validation failed: No metadata here', 'code' => 422], $response->getData(true));

        $response = $this->answer('createRelationship', ['ent-1'], ValidationException::withMessages(['metadata' => []]));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Validation failed', $response->getData(true)['result'], 'no message: none appended');
        $this->assertSame([], $this->loggedMessages('error'));
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, mixed>  $context
     */
    #[DataProvider('actions')]
    public function test_any_other_failure_is_the_actions_500_and_is_logged(string $method, array $args, string $message, array $context): void
    {
        foreach ([new \RuntimeException('the database went away'), new \Error('Class "x" not found')] as $failure) {
            $this->forgetCapturedLogs();

            $response = $this->answer($method, $args, $failure);

            $this->assertSame(500, $response->getStatusCode());
            $this->assertSame(['value' => false, 'result' => $message, 'code' => 500], $response->getData(true));
            $this->assertLoggedOnce('error', $message, $context + ['error' => $failure->getMessage()]);
        }
    }

    /** @param  list<string>  $args */
    private function answer(string $method, array $args, ?\Throwable $lookup): JsonResponse
    {
        $controller = new class($lookup) extends BaseController
        {
            use RelationshipControllerTrait;

            public function __construct(private ?\Throwable $lookup) {}

            protected function findEntity(string $id): ?Model
            {
                if ($this->lookup !== null) {
                    throw $this->lookup;
                }

                return null;
            }
        };

        $request = Request::create('/api/notes/ent-1/relationships', 'POST', [
            'target_type' => 'notes',
            'target_id' => 'tgt-1',
            'relationship_type' => 'related',
        ]);

        $response = $controller->{$method}($request, ...$args);
        $this->assertInstanceOf(JsonResponse::class, $response);

        return $response;
    }
}
