<?php

namespace NewSolari\Core\Support;

/**
 * Where a value being narrowed came from, which decides what a wrong shape means: whose error it
 * is and what HTTP status answers it (MalformedDataException). Used by Json and ArrayShape.
 */
enum DataOrigin: string
{
    /** Sent by the client (a request body or parameter): its error, 422. */
    case Input = 'input';

    /** Returned by another service or an external API: a bad gateway, 502. */
    case Upstream = 'upstream';

    /** Our own data (a JSON column, a file we wrote, configuration): a server error, 500. */
    case Internal = 'internal';

    public function status(): int
    {
        return match ($this) {
            self::Input => 422,
            self::Upstream => 502,
            self::Internal => 500,
        };
    }
}
