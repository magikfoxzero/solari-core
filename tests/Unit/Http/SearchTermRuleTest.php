<?php

namespace NewSolari\Core\Tests\Unit\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NewSolari\Core\Constants\ApiConstants;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\BaseController;
use NewSolari\Core\Http\Traits\MiniAppControllerTrait;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * One rule for every search term (BaseController::searchTermFrom() / requiredSearchTermFrom(), the
 * generic MiniAppControllerTrait::searchWithPlugin() and every module's own search route):
 *  - blank (absent, null, or only whitespace) is "no term": a search route answers 400 "Search
 *    term is required" (owner, 2026-12-01: budgets too);
 *  - "0" is a term: the generic search and the routes that copied it tested empty($term), which
 *    is true for "0", so GET .../search?q=0 answered 400 (FINALIZE, 2026-12-01);
 *  - longer than ApiConstants::SEARCH_TERM_MAX_LENGTH characters is a 422 (CRUD's R1: the custom
 *    routes reading their term through searchTermFrom() had no limit; the generic search answered
 *    400): characters, not bytes;
 *  - not a string is a 422 (SearchTermValidationTest).
 */
class SearchTermRuleTest extends TestCase
{
    use RefreshDatabase;

    private function controller(): BaseController
    {
        return new class extends BaseController
        {
            use MiniAppControllerTrait;

            public function search(Request $request): JsonResponse
            {
                $plugin = new class extends MiniAppBase
                {
                    protected $pluginId = 'search-rule-mini-app';

                    protected $pluginName = 'Groups';

                    public function getDataModel(): string
                    {
                        return Group::class;
                    }

                    public function getValidationRules(): array
                    {
                        return [];
                    }

                    /** @param  \Illuminate\Database\Eloquent\Builder<Group>  $query */
                    protected function applySearchFilter($query, string $searchTerm): void
                    {
                        $query->where('name', 'like', '%'.$this->escapeLikePattern($searchTerm).'%');
                    }
                };

                return $this->searchWithPlugin($request, $plugin, 'getDataQuery');
            }

            public function term(Request $request): string|JsonResponse
            {
                return $this->searchTermFrom($request);
            }

            public function requiredTerm(Request $request): string|JsonResponse
            {
                return $this->requiredSearchTermFrom($request);
            }
        };
    }

    private function request(string $query, ?IdentityUser $user = null): Request
    {
        $request = Request::create('/api/x/search?'.$query, 'GET');
        $request->attributes->set('authenticated_user', $user ?? new IdentityUser(['record_id' => 'u-1', 'partition_id' => 'p-1']));

        return $request;
    }

    public static function blanks(): array
    {
        return ['absent' => ['other=1'], 'empty' => ['q='], 'spaces' => ['q=%20%20%20'], 'tab and newline' => ['q=%09%0A']];
    }

    #[Test]
    #[DataProvider('blanks')]
    public function test_a_blank_term_is_no_term(string $query): void
    {
        $controller = $this->controller();
        $this->assertSame('', $controller->term($this->request($query)));

        $response = $controller->requiredTerm($this->request($query));
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Search term is required', $response->getData(true)['result']);
    }

    #[Test]
    public function test_zero_is_a_term(): void
    {
        $controller = $this->controller();
        $this->assertSame('0', $controller->term($this->request('q=0')));
        $this->assertSame('0', $controller->requiredTerm($this->request('q=0')));
        $this->assertSame('0', $controller->requiredTerm($this->request('q=%200%20'))); // trimmed
    }

    #[Test]
    public function test_a_term_longer_than_the_limit_is_a_422_counted_in_characters(): void
    {
        $controller = $this->controller();
        $max = ApiConstants::SEARCH_TERM_MAX_LENGTH;

        $this->assertSame(str_repeat('a', $max), $controller->requiredTerm($this->request('q='.str_repeat('a', $max))));
        // characters: a term of the limit in three-byte characters is one term, not three times too long
        $this->assertSame(str_repeat('語', $max), $controller->term($this->request('q='.rawurlencode(str_repeat('語', $max)))));

        foreach (['term', 'requiredTerm'] as $method) {
            foreach ([str_repeat('a', $max + 1), str_repeat('語', $max + 1)] as $long) {
                $response = $controller->{$method}($this->request('q='.rawurlencode($long)));
                $this->assertInstanceOf(JsonResponse::class, $response, $method);
                $this->assertSame(422, $response->getStatusCode(), $method);
                $this->assertSame("Search term too long (max {$max} characters)", $response->getData(true)['result']);
            }
        }
    }

    #[Test]
    public function test_the_generic_search_finds_zero_and_refuses_blank_and_long_terms(): void
    {
        IdentityPartition::create(['record_id' => 'search-rule-p', 'name' => 'Search rule']);
        $user = IdentityUser::create([
            'record_id' => 'search-rule-u', 'partition_id' => 'search-rule-p', 'username' => 'searchrule',
            'email' => 'searchrule@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->setSystemUser(true);
        Group::create(['record_id' => 'search-rule-g0', 'name' => 'Release 0', 'partition_id' => 'search-rule-p', 'is_active' => true]);
        Group::create(['record_id' => 'search-rule-g1', 'name' => 'Other', 'partition_id' => 'search-rule-p', 'is_active' => true]);
        $controller = $this->controller();

        $found = $controller->search($this->request('q=0', $user));
        $this->assertSame(200, $found->getStatusCode(), (string) $found->getContent());
        $ids = array_column($found->getData(true)['result']['groups'], 'record_id');
        $this->assertSame(['search-rule-g0'], $ids);

        $this->assertSame(400, $controller->search($this->request('q=%20', $user))->getStatusCode());
        $this->assertSame(422, $controller->search($this->request('q='.str_repeat('a', ApiConstants::SEARCH_TERM_MAX_LENGTH + 1), $user))->getStatusCode());
    }
}
