<?php

namespace NewSolari\Core\Tests\Unit\Http;

use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\BackedEnumCaseNotFoundException;
use Illuminate\Support\Facades\Route;
use NewSolari\Core\Http\ApiExceptionRenderer;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

enum ApiExceptionRendererTestKind: string
{
    case Note = 'note';
}

/**
 * An HTTP exception the framework's handler made out of another exception keeps that one's text
 * (Handler::prepareException()): a route's enum parameter with an unknown case is a 404 whose text names
 * the enum class ("Case [x] not found on Backed Enum [App\...]"). That is exception text, not a message
 * our code wrote: the 404 says its status text instead (ApiExceptionRenderer::httpMessage(), ERRMSG,
 * 2026-12-01), as for a ModelNotFoundException (UserFacingErrorMessageTest). An HTTP exception made from
 * any other exception keeps its own message.
 */
class ApiExceptionRendererConvertedExceptionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('api')->get('api/test-errmsg-enum/{kind}', fn (ApiExceptionRendererTestKind $kind) => response()->json(['kind' => $kind->value]));
    }

    public function test_an_unknown_enum_case_in_a_route_is_a_404_that_names_no_class(): void
    {
        $this->getJson('/api/test-errmsg-enum/note')->assertOk()->assertJson(['kind' => 'note']);

        $response = $this->getJson('/api/test-errmsg-enum/nothing');

        $response->assertStatus(404);
        $this->assertSame(
            ['value' => false, 'result' => 'Not Found', 'code' => 404, 'message' => 'Not Found'],
            $response->json(),
        );
        $this->assertStringNotContainsString('ApiExceptionRendererTestKind', (string) $response->getContent());
    }

    public function test_the_renderer_answers_the_status_text_for_a_404_made_from_an_enum_case(): void
    {
        $converted = new NotFoundHttpException('Case [nothing] not found on Backed Enum [App\\Kind].',
            new BackedEnumCaseNotFoundException(ApiExceptionRendererTestKind::class, 'nothing'));

        $this->assertSame('Not Found', $this->renderedResult($converted));
    }

    public function test_an_http_exception_made_from_any_other_exception_keeps_its_message(): void
    {
        $this->assertSame('No such note', $this->renderedResult(new NotFoundHttpException('No such note', new \RuntimeException('inner'))));
        $this->assertSame('No such note', $this->renderedResult(new NotFoundHttpException('No such note')));
    }

    private function renderedResult(\Throwable $e): mixed
    {
        $response = ApiExceptionRenderer::render($e, Request::create('/api/notes/n-1', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']));
        $this->assertNotNull($response);

        return $response->getData(true)['result'] ?? null;
    }
}
