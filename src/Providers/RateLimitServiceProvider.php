<?php

namespace NewSolari\Core\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use NewSolari\Core\Contracts\IdentityUserContract;

/**
 * The named rate limiters of a module service, from its `ratelimits` config (the app's
 * config/ratelimits.php merged over core's package defaults by CoreServiceProvider): one limiter
 * per top-level entry, named by its key, allowing `max_attempts` per `decay_minutes` (60 per 1
 * minute for an entry without them, such as the nested groups `auth` or `write`), counted per
 * signed-in user (its record id), otherwise per client address. The `throttle:<name>` middleware
 * applies them (core's AtomicThrottleRequests).
 *
 * This replaces the nine copies of App\Providers\RateLimitServiceProvider that bottles, chat,
 * files, inventory-objects, places, prompts, push-notifications, receipts and support each
 * carried: eight identical, plus files' typed copy of the 2026-11-29 contract pass. Every
 * difference between those apps' limiters was already in their config/ratelimits.php, so there is
 * no per-app code. An app lists this provider in its bootstrap/app.php where the copy was, in the
 * same position: core does not register it for every app, because the 27 apps that had no copy
 * register no limiter from config (core and identity define theirs in AppServiceProvider), and
 * adding one there would change which names they resolve. The limits and keys every app resolves
 * were the same before and after the change (verification/static/bin/named_limiters.py --compare).
 */
final class RateLimitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        foreach (self::definitions(Config::array('ratelimits', [])) as $name => [$maxAttempts, $decayMinutes]) {
            RateLimiter::for($name, static fn (Request $request): Limit => Limit::perMinutes($decayMinutes, $maxAttempts)->by(self::key($request)));
        }
    }

    /**
     * The limiters a `ratelimits` config defines: each top-level entry that is an array, by name.
     * An entry's max_attempts and decay_minutes are integers in every config (`(int) env(...)`);
     * any other value is a configuration error and fails here, at boot, naming the entry and key
     * (`ratelimits.upload: Array value for key [max_attempts] must be an integer, string found.`),
     * where the copies passed it on to Limit::perMinutes() (a TypeError at the first request
     * through that limiter).
     *
     * @param  array<array-key, mixed>  $config
     * @return array<string, array{int, int}> limiter name => [max attempts, decay minutes]
     *
     * @throws InvalidArgumentException when an entry's max_attempts or decay_minutes is not an integer
     */
    public static function definitions(array $config): array
    {
        $limiters = [];
        foreach ($config as $name => $entry) {
            if (! is_string($name) || ! is_array($entry)) {
                continue; // not a limiter: no app's config has such an entry
            }
            try {
                $limiters[$name] = [
                    Arr::integer($entry, 'max_attempts', 60),
                    Arr::integer($entry, 'decay_minutes', 1),
                ];
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("ratelimits.$name: ".$e->getMessage(), 0, $e);
            }
        }

        return $limiters;
    }

    /**
     * Who a request is counted against: the signed-in user's record id (the session user, else
     * the one AuthenticationMiddleware attached), otherwise the client address.
     */
    public static function key(Request $request): string
    {
        $user = $request->user() ?? $request->attributes->get('authenticated_user');

        return $user instanceof IdentityUserContract ? $user->getRecordId() : ($request->ip() ?? '');
    }
}
