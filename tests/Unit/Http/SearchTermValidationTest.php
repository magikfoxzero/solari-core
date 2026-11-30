<?php

namespace NewSolari\Core\Tests\Unit\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\BaseController;
use NewSolari\Core\Http\Traits\MiniAppControllerTrait;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * A search term that is not a string (?q[]=x, ?q[a]=b) reached strlen() /
 * applySearchFilter(string) as an array: a TypeError, so every mini-app search answered 500.
 * It is a client error: 422.
 */
class SearchTermValidationTest extends TestCase
{
    use RefreshDatabase; // the search loads the user's permissions before it reads q

    private function controller(): BaseController
    {
        return new class extends BaseController
        {
            use MiniAppControllerTrait;

            public function search(Request $request): JsonResponse
            {
                $plugin = new class extends MiniAppBase
                {
                    protected $pluginId = 'test-mini-app';

                    protected $pluginName = 'Tests';

                    public function getDataModel(): string
                    {
                        return IdentityUser::class;
                    }

                    public function getValidationRules(): array
                    {
                        return [];
                    }

                    public function getDataQuery(IdentityUserContract $user, array $filters = [], ?string $partitionId = null): never
                    {
                        throw new \LogicException('a non-string q must be refused before the query');
                    }
                };

                return $this->searchWithPlugin($request, $plugin, 'getDataQuery');
            }

            public function term(Request $request): string|JsonResponse
            {
                return $this->searchTermFrom($request);
            }
        };
    }

    private function request(string $query): Request
    {
        $request = Request::create('/api/x/search?'.$query, 'GET');
        $request->attributes->set('authenticated_user', new IdentityUser(['record_id' => 'u-1', 'partition_id' => 'p-1']));

        return $request;
    }

    public function test_mini_app_search_rejects_a_non_string_q_with_422(): void
    {
        foreach (['q[]=x', 'q[a]=b', 'q[]=x&q[]=y'] as $query) {
            $response = $this->controller()->search($this->request($query));
            $this->assertSame(422, $response->getStatusCode(), $query);
            $this->assertFalse($response->getData(true)['value'], $query);
        }
    }

    public function test_search_term_helper(): void
    {
        $controller = $this->controller();
        $this->assertSame('abc', $controller->term($this->request('q=abc')));
        $this->assertSame('', $controller->term($this->request('other=1')));
        $response = $controller->term($this->request('q[]=x'));
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(422, $response->getStatusCode());
    }
}
