<?php

namespace NewSolari\Core\Support;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Constants\ApiConstants;

/**
 * `per_page` and `page` of a list request, validated and read typed.
 *
 * They went to paginate() as given or through a cast: `?per_page=abc` was a TypeError in the
 * paginator (a 500 past the actions' catch (\Exception)), `(int)` made it 0 or 1, and
 * `?per_page[]=1` was 1. Now a value that is not a positive integer is a 422 (ValidationException,
 * which the actions' standard rethrow clause passes to the handler). A page size above $max is
 * served as $max, as every list did before (clients that ask for more get the largest page, not
 * an error).
 *
 * A positive integer is a JSON integer or its text (`?per_page=20`). Laravel's integer rule also
 * passes what filter_var() casts: a JSON `true` was read as 1 and `5.0` / `1e3` as 5 / 1000
 * (WholeNumberInputPropertyTest, 2026-11-30); those are refused here. The rules bail at the first
 * failure: min: hands text that is_numeric() accepts to Brick\Math, which refuses some of it
 * ("\f5" from a caller without the TrimStrings middleware) with a NumberFormatException, a 500.
 *
 * Replaces MiniAppControllerTrait's index and search reads and identity's IdentityController::
 * index, and (2026-11-30) the per-module copies, each with its own rules (`integer` alone, or
 * `integer|min:1` without bail, or no validation and a cast): prompts' Services\Pagination,
 * youtube-transcripts' perPage(), notification-center's getHistory() checks, investigations'
 * and support's perPage(), entities' pagination(), bottles' listLimit() and communityListPage(),
 * and the by-hand per_page / page / limit reads of blocknotes, bottles (bottles, admin bottles,
 * themes, moderation queues, past MOTDs, leaderboard, prompts, admin users, engagement scores),
 * budgets, chat, entities, event-planning (plans, pattern preview and generation), identity
 * (partitions, partition users, permissions, groups, group users), inventory-objects,
 * investigations (export limit), invoices, news, people and private-messages. Each endpoint keeps
 * its own default and maximum; a `limit` is a page size under another name ($name).
 */
final class Pagination
{
    /**
     * @param  string  $name  the field: per_page, or an endpoint's own name for its page size (limit)
     *
     * @throws ValidationException a 422 when the field is present and not a positive integer
     */
    public static function perPage(Request $request, int $default = ApiConstants::PAGINATION_DEFAULT, int $max = ApiConstants::PAGINATION_MAX, string $name = 'per_page'): int
    {
        $request->validate([$name => self::positiveInteger()]);

        return min($request->filled($name) ? $request->integer($name) : $default, $max);
    }

    /**
     * @throws ValidationException a 422 when page is present and not a positive integer
     */
    public static function page(Request $request): int
    {
        $request->validate(['page' => [...self::positiveInteger(), 'max:'.ApiConstants::PAGINATION_MAX_PAGE]]);

        return $request->filled('page') ? $request->integer('page') : 1;
    }

    /**
     * Rules for an optional positive integer: a JSON integer or its text, nothing filter_var() casts.
     *
     * @return list<string|Closure>
     */
    private static function positiveInteger(): array
    {
        return [
            'bail',
            'nullable',
            static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_bool($value) || is_float($value)) {
                    $fail('The :attribute field must be an integer.');
                }
            },
            'integer',
            'min:1',
        ];
    }
}
