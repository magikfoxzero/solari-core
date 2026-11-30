<?php

namespace NewSolari\Core\Security;

/**
 * Input sanitizer for plain-text fields (every request field that is not a rich-text field).
 *
 * Plain text is stored exactly as typed, minus HTML markup. It is NOT HTML-encoded: output
 * encoding belongs to the renderer (React escapes text, Blade's {{ }} escapes), and encoding
 * on input stored 'R&D' as 'R&amp;D', broke URLs ('?a=1&amp;b=2') and made any text after a
 * '<' disappear ('a<b' became 'a').
 *
 * What is removed: complete tags (<b>, </b>, <img ...>, <!doctype ...>, <?xml ...?>), HTML
 * comments, the contents of script-like elements, NUL/control characters and invalid UTF-8.
 * Removal repeats until nothing changes, so nested tricks like <scr<script>x</script>ipt>
 * cannot reassemble a tag.
 *
 * Which '<' survive: a '<' starts a tag when a letter follows it (or '!', '?' or '/' and then a
 * letter), and that tag runs to the next '>' anywhere later in the value — the HTML parsing
 * rule, which the old purifier applied too. So a '<' is kept only when it cannot start a tag
 * ('a < b', '3<5', '<=') or no '>' follows it ('a<b'). 'Fix x<y check -> done' becomes
 * 'Fix x done': '<y check ->' is a tag.
 */
final class PlainTextSanitizer
{
    /** Elements whose content is removed with them (as the old purifier did). */
    private const SCRIPT_LIKE = [
        'script' => true, 'style' => true, 'iframe' => true, 'object' => true, 'embed' => true,
        'noscript' => true, 'noembed' => true, 'noframes' => true, 'template' => true,
        'textarea' => true, 'title' => true, 'xmp' => true, 'plaintext' => true,
    ];

    private const NAME_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    /**
     * This runs on every plain-text field of every request in every app, before authentication
     * and rate limiting, so it must be linear in the input. (A regex version with `.*?` scanning
     * to the end for each unclosed `<style` was quadratic: 600 KB of them held a worker for 13 s.)
     */
    public static function clean(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';

        // Each pass is one forward scan. Repeat until nothing changes, so a tag reassembled
        // from pieces (<scr<script>x</script>ipt>) is removed as well.
        // Up to 20 changing passes, plus one more to confirm the result is stable (the cap used to
        // give up right after a 20th pass that had already produced a clean value).
        for ($pass = 0; $pass <= 20; $pass++) {
            // No complete tag or comment can exist without both '<' and a later '>'.
            if (! str_contains($value, '<') || ! str_contains($value, '>')) {
                return $value;
            }
            $next = self::stripMarkupOnce($value);
            if ($next === $value) {
                return $value;
            }
            $value = $next;
        }

        // Still changing: hostile input. Remove every '<' so no tag can survive — only ever
        // removing text (the old fallback, HTMLPurifier, HTML-encoded and so ADDED text: '&' -> '&amp;').
        return str_replace('<', '', $value);
    }

    /**
     * One linear pass in document order: drops comments, complete tags, and script-like
     * elements together with their content. Every '<' is looked at once, every search moves
     * forward, and failed searches are remembered, so no input can make a pass quadratic.
     */
    private static function stripMarkupOnce(string $v): string
    {
        $len = strlen($v);
        $out = '';
        $copied = 0;              // text before this offset is already in $out (or dropped)
        $scan = 0;                // where to look for the next '<'
        $noCommentEndFrom = null; // no '-->' exists at or after this offset
        $closeCache = [];         // element name => [searched from, found at | false]

        while (($lt = strpos($v, '<', $scan)) !== false) {
            $c1 = $v[$lt + 1] ?? '';

            if ($c1 === '!' && substr($v, $lt, 4) === '<!--') {
                $end = ($noCommentEndFrom !== null && $lt + 4 >= $noCommentEndFrom)
                    ? false : strpos($v, '-->', $lt + 4);
                if ($end === false) {
                    // Unclosed comment: its '<' is text; tags after it are still removed.
                    $noCommentEndFrom ??= $lt + 4;
                    $scan = $lt + 1;
                    continue;
                }
                $out .= substr($v, $copied, $lt - $copied);
                $copied = $scan = $end + 3;
                continue;
            }

            // A tag starts with '<', optionally '!', '?' or '/', then an ASCII letter.
            $nameStart = ($c1 === '!' || $c1 === '?' || $c1 === '/') ? $lt + 2 : $lt + 1;
            if (! ctype_alpha($v[$nameStart] ?? '')) {
                $scan = $lt + 1;
                continue;
            }
            $gt = strpos($v, '>', $nameStart);
            if ($gt === false) {
                break; // no '>' anywhere later, so no complete tag can follow
            }

            $out .= substr($v, $copied, $lt - $copied);
            $copied = $scan = $gt + 1;

            if ($c1 !== '/' && $c1 !== '!' && $c1 !== '?') {
                $name = strtolower(substr($v, $nameStart, strspn($v, self::NAME_CHARS, $nameStart)));
                if (isset(self::SCRIPT_LIKE[$name])) {
                    // Drop the content through the closing tag, if there is one; with no closing
                    // tag only the opening tag goes (as before).
                    $close = self::findClosingTag($v, $name, $copied, $closeCache);
                    if ($close !== false) {
                        $closeGt = strpos($v, '>', $close);
                        $copied = $scan = ($closeGt === false) ? $len : $closeGt + 1;
                    }
                }
            }
        }

        return $out.substr($v, $copied);
    }

    /**
     * First "</name" at or after $from, reusing earlier results so repeated unclosed openings
     * don't each rescan the rest of the value: searches only ever cover new ground.
     *
     * @param  array<string, array{0: int, 1: int|false}>  $cache
     */
    private static function findClosingTag(string $v, string $name, int $from, array &$cache): int|false
    {
        if (isset($cache[$name])) {
            [$searchedFrom, $found] = $cache[$name];
            if ($found === false && $from >= $searchedFrom) {
                return false;
            }
            if ($found !== false && $found >= $from) {
                return $found;
            }
        }
        $found = stripos($v, '</'.$name, $from);
        $cache[$name] = [$from, $found];

        return $found;
    }
}
