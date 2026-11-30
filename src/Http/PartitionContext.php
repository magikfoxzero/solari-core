<?php

namespace NewSolari\Core\Http;

use Illuminate\Http\Request;

/**
 * The one partition a request works in.
 *
 * A client names its partition in a header: X-Partition-ID (the SPA, the mobile app, the
 * services) or X-Partition (older API clients). AuthenticationMiddleware used to validate
 * X-Partition first while controllers read X-Partition-ID, so a user who sent their own
 * partition in one and another tenant's in the other passed the access check and wrote into
 * the other tenant (reproduced 2026-11-29 on invoices and event-planning). Now:
 *
 *  - fromHeaders() returns the single partition the headers name and throws when they name
 *    more than one (both headers, or one header repeated, with different values);
 *  - AuthenticationMiddleware refuses such a request (400), validates the partition and stores
 *    it as the request attribute 'partition_id';
 *  - current() is what controllers, form requests and middleware read: that attribute, and —
 *    only where no authentication middleware set one (service-token and public routes, system
 *    users who chose no partition) — the unambiguous header value, which is NOT validated.
 *
 * Header names are case-insensitive, so 'x-partition' is the same header as 'X-Partition'.
 */
final class PartitionContext
{
    /** Request headers that select a partition. */
    public const HEADERS = ['X-Partition-ID', 'X-Partition'];

    /** The request attribute AuthenticationMiddleware stores the validated partition in. */
    public const ATTRIBUTE = 'partition_id';

    /**
     * Every distinct non-empty value the partition headers carry. An empty header is ignored:
     * the websocket hooks send X-Partition-ID: '' before they know the partition.
     *
     * @return list<string>
     */
    public static function headerValues(Request $request): array
    {
        $values = [];
        foreach (self::HEADERS as $header) {
            foreach ($request->headers->all($header) as $value) {
                if (is_string($value) && $value !== '' && ! in_array($value, $values, true)) {
                    $values[] = $value;
                }
            }
        }

        return $values;
    }

    /**
     * The partition the headers name, or null when they name none.
     *
     * @throws PartitionConflictException when they name more than one
     */
    public static function fromHeaders(Request $request): ?string
    {
        $values = self::headerValues($request);
        if (count($values) > 1) {
            throw new PartitionConflictException($values);
        }

        return $values[0] ?? null;
    }

    /**
     * The partition an authenticating middleware established for this request (the attribute:
     * AuthenticationMiddleware after checking the user's access, the websocket token's partition,
     * VerifyServiceToken for its trusted caller), or null. Never a raw header: this is what
     * PartitionScope filters by.
     */
    public static function validated(Request $request): ?string
    {
        $validated = $request->attributes->get(self::ATTRIBUTE);

        return is_string($validated) && $validated !== '' ? $validated : null;
    }

    /**
     * The partition the request works in: the validated attribute, else the headers' single
     * value (unvalidated — see the class comment), else null. Null too when the headers
     * disagree: a request AuthenticationMiddleware let through never does.
     */
    public static function current(Request $request): ?string
    {
        $validated = $request->attributes->get(self::ATTRIBUTE);
        if (is_string($validated) && $validated !== '') {
            return $validated;
        }

        $values = self::headerValues($request);

        return count($values) === 1 ? $values[0] : null;
    }
}
