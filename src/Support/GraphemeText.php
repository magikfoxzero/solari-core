<?php

namespace NewSolari\Core\Support;

/**
 * Text cut at grapheme clusters: the rule for the texts that use this class (OQ-11, batch D; core.md CORE-107). It is
 * push trimming's (PUSH-05), which reads it from here too.
 *
 * Where: only between two extended grapheme clusters (Unicode UAX #29, by ICU's character break iterator, root
 * locale), so never inside a UTF-8 sequence, nor between a letter and its combining marks, the two halves of a
 * flag, the parts of an emoji ZWJ sequence, the jamo of a Hangul syllable or CR LF. (PCRE's \X is not used:
 * PCRE2 10.42, in the image, splits a regional indicator from a following mark and joins consecutive emoji.)
 *
 * How long: cut()'s limit counts CODE POINTS of the whole result, the ellipsis included, because that is what a
 * VARCHAR(n) on utf8mb4 and Laravel's `max:n` (mb_strlen) count: a result of cut($text, n) fits both, and takes at
 * most 4n bytes. SQLite enforces no length, so there the limit is this class's alone. A limit in clusters would not
 * do: one cluster can hold any number of code points.
 *
 * The result is the greatest prefix of whole clusters that fits with the ellipsis; when not even the ellipsis fits,
 * the greatest that fits without it. A cluster longer than the room left is dropped whole, so a text that starts
 * with one longer than the limit (a letter with hundreds of marks) becomes the ellipsis, or '' without one.
 *
 * Invalid UTF-8 is read as U+FFFD, as the JSON encoder substitutes it: the result is always valid UTF-8, also for a
 * text that is not cut. Only the head of a long text is read (as many code points as the limit needs), so the cost
 * depends on the limit, not on the text's length.
 *
 * Without intl a text that must be cut raises (class IntlBreakIterator not found): there is no fallback that would
 * cut elsewhere.
 */
final class GraphemeText
{
    /**
     * $text when it has at most $limit code points, else its greatest prefix of whole clusters that fits $limit
     * with $ellipsis after it (see the class comment).
     */
    public static function cut(string $text, int $limit, string $ellipsis = ''): string
    {
        if ($limit < 0) {
            throw new \InvalidArgumentException("A text cannot be cut to {$limit} characters");
        }
        [$read, $whole] = self::head($text, $limit);

        return $whole
            ? $read
            : self::shorten($text, $limit + 1, $ellipsis, static fn (string $cut): bool => mb_strlen($cut, 'UTF-8') <= $limit) ?? '';
    }

    /**
     * For a text that does not fit, by a measure of the caller's: with P(k) its first k clusters and N their
     * number, P(k).$ellipsis for the greatest k < N that $fits; when there is none, P(k) for the greatest k < N
     * that $fits; null when not even the empty text does. $fits must hold up to some length and not after it (a
     * bisection finds the greatest), and for no text of more than $most code points: only that many are read.
     *
     * @param  \Closure(string): bool  $fits
     */
    public static function shorten(string $text, int $most, string $ellipsis, \Closure $fits): ?string
    {
        [$read] = self::head($text, $most);
        $ends = self::clusterEnds($read);
        // The last boundary is the whole text's end (it did not fit), or where the reading stopped: that cluster
        // may go on. The others are the whole text's: a boundary depends on what is before it and the next code point.
        array_pop($ends);
        foreach ([$ellipsis, ''] as $suffix) {
            $cut = static fn (int $k): string => substr($read, 0, $ends[$k]).$suffix;
            $k = self::greatest(count($ends) - 1, static fn (int $k): bool => $fits($cut($k)));
            if ($k !== null) {
                return $cut($k);
            }
        }

        return null;
    }

    /**
     * The clusters of $text, in order: what a reader counts as its characters. Reads the whole text.
     *
     * @return list<string>
     */
    public static function clusters(string $text): array
    {
        $read = self::asRead($text);
        $clusters = [];
        $start = 0;
        foreach (self::clusterEnds($read) as $end) {
            if ($end > $start) {
                $clusters[] = substr($read, $start, $end - $start);
                $start = $end;
            }
        }

        return $clusters;
    }

    /**
     * The first $max code points of $text as read (invalid UTF-8 as U+FFFD), and whether that is all of it.
     *
     * @return array{string, bool}
     */
    private static function head(string $text, int $max): array
    {
        // A code point, or an invalid sequence read as one U+FFFD, takes at most 4 bytes: the first 4 * ($max + 1)
        // bytes hold the first $max + 1 of them, read as in the whole text.
        $read = self::asRead(substr($text, 0, 4 * ($max + 1)));
        $head = mb_substr($read, 0, $max, 'UTF-8');

        return [$head, $head === $read];
    }

    /**
     * The byte offsets of the cluster boundaries of $read (valid UTF-8), from 0 to its length.
     *
     * @return non-empty-list<int>
     */
    private static function clusterEnds(string $read): array
    {
        $breaks = \IntlBreakIterator::createCharacterInstance('root');
        if ($breaks === null || $breaks->setText($read) === false) {
            throw new \RuntimeException('ICU character break iterator unavailable');
        }
        $ends = [$breaks->first()];
        for ($end = $breaks->next(); $end !== \IntlBreakIterator::DONE; $end = $breaks->next()) {
            $ends[] = $end;
        }

        return $ends;
    }

    /** $text as the JSON encoder writes it, read back: valid UTF-8 unchanged, each invalid sequence U+FFFD. */
    private static function asRead(string $text): string
    {
        $read = json_decode(json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);

        return is_string($read) ? $read : '';
    }

    /**
     * The greatest k in 0..$last for which $fits(k), given a $fits that holds up to some k and not after
     * it; null when it holds for none.
     *
     * @param  \Closure(int): bool  $fits
     */
    private static function greatest(int $last, \Closure $fits): ?int
    {
        if ($last < 0 || ! $fits(0)) {
            return null;
        }
        $low = 0; // $fits($low) holds
        $high = $last;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($fits($middle)) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $low;
    }
}
