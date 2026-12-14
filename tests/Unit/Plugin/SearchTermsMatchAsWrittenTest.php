<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

require_once __DIR__.'/../../Support/ContractUser.php';
require_once __DIR__.'/../../Support/ListProbe.php';

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Core\Tests\Support\ListProbe;
use NewSolari\Core\Tests\Support\ListProbeItem;
use NewSolari\Core\Tests\Support\ListProbePlugin;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * A search term matches as written, on SQLite as on MySQL (MUT8-CORE, 2026-12-12). Every
 * mini-app's search escapes the term with escapeLikePattern() (\ % and _ behind a backslash) and
 * hands it to a LIKE where clause; MySQL's LIKE reads the backslash as its escape, SQLite's LIKE
 * has no escape character unless the clause names one, so on SQLite a term with %, _ or \ in it
 * found nothing at all ('50%' searched for "50\" followed by anything). The search here is
 * written the way the modules write theirs (ModuleLikeSearchProbe: name or tagline LIKE
 * '%term%'), through MiniAppBase::getDataQuery(); then a NOT LIKE and Laravel's whereLike().
 */
class SearchTermsMatchAsWrittenTest extends TestCase
{
    use RefreshDatabase;

    private const NAMES = ['50% off', '500 off', 'a_b', 'axb', 'C:\\temp', 'C:temp', 'plain'];

    protected function setUp(): void
    {
        parent::setUp();
        ListProbe::createTable();
        IdentityPartition::create(['record_id' => 'p-a', 'name' => 'Search terms']);
        IdentityUser::create([
            'record_id' => 'u-member', 'partition_id' => 'p-a', 'username' => 'u_member_search',
            'email' => 'u-member@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->app->instance('request', Request::create('/api/list-probes'));
        foreach (self::NAMES as $name) {
            DB::table(ListProbe::TABLE)->insert([
                'record_id' => (string) Str::uuid(), 'partition_id' => 'p-a', 'name' => $name, 'is_public' => false,
                'created_by' => 'u-member', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_percent_underscore_and_backslash_in_a_search_term_match_only_themselves(): void
    {
        $plugin = new ModuleLikeSearchProbe;
        $member = new ContractUser('u-member', 'p-a');
        $cases = [
            ['50%', ['50% off']],
            ['%', ['50% off']],
            ['a_b', ['a_b']],
            ['_', ['a_b']],
            ['\\', ['C:\\temp']],
            ['C:\\t', ['C:\\temp']],
            ['off', ['50% off', '500 off']],
            ['plain', ['plain']],
        ];
        foreach ($cases as [$term, $expected]) {
            $this->assertSame($expected, $this->names($plugin->getDataQuery($member, ['search' => $term])), "search for '{$term}'");
        }
    }

    public function test_a_not_like_and_where_like_read_the_escaped_term_as_written_too(): void
    {
        $pattern = '%'.(new ModuleLikeSearchProbe)->likePattern('%').'%';

        $this->assertSame(['500 off', 'C:\\temp', 'C:temp', 'a_b', 'axb', 'plain'], $this->names(ListProbeItem::query()->where('name', 'not like', $pattern)));
        $this->assertSame(['50% off'], $this->names(ListProbeItem::query()->whereLike('name', $pattern)));
        $this->assertSame(['500 off', 'C:\\temp', 'C:temp', 'a_b', 'axb', 'plain'], $this->names(ListProbeItem::query()->whereNotLike('name', $pattern)));
    }

    /**
     * @param  Builder<ListProbeItem>  $query
     * @return list<string>
     */
    private function names(Builder $query): array
    {
        $names = array_map(static fn (mixed $name): string => (string) $name, $query->pluck('list_probe_items.name')->all());
        sort($names);

        return $names;
    }
}

/** ListProbePlugin with the search every module writes: the escaped term inside '%...%', name or tagline. */
final class ModuleLikeSearchProbe extends ListProbePlugin
{
    protected function applySearchFilter($query, string $searchTerm): void
    {
        $escaped = $this->escapeLikePattern($searchTerm);
        $query->where(function ($q) use ($escaped) {
            $q->where('list_probe_items.name', 'LIKE', '%'.$escaped.'%')
                ->orWhere('list_probe_items.tagline', 'LIKE', '%'.$escaped.'%');
        });
    }
}
