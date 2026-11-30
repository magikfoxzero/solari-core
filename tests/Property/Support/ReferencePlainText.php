<?php

namespace NewSolari\Core\Tests\Property\Support;

use NewSolari\Core\Security\PlainTextSanitizer;
use RuntimeException;

/**
 * Independent reference for PlainTextSanitizer::clean(), written from its documented rules
 * rather than from its code, and deliberately naive (regex matching from each position,
 * rescanning freely: quadratic, fine for test-sized input):
 *
 *  - normalise: invalid UTF-8 scrubbed (mb_scrub), CRLF and lone CR become LF, then the C0
 *    controls other than TAB/LF and DEL removed;
 *  - one pass, leftmost construct first: a comment '<!--' ... first later '-->' is dropped; a
 *    tag — '<', optionally '!', '?' or '/', an ASCII letter, then everything to the first later
 *    '>' (HTML's tag-open rule; the HTML tokenizer would also honour quoted attribute values,
 *    see Html5StartTags for that stricter oracle) — is dropped; a start tag whose name (its
 *    ASCII letters and digits) is script-like also drops everything after it up to and
 *    including the first later '</name' and the '>' after that (to the end when no '>'
 *    follows); every other character is kept;
 *  - passes repeat until one changes nothing (up to 20 changing passes, then one more to
 *    confirm); a value still changing after that has every remaining '<' removed (the fallback
 *    only ever removes text).
 */
final class ReferencePlainText
{
    public const SCRIPT_LIKE = ['script', 'style', 'iframe', 'object', 'embed', 'noscript', 'noembed',
        'noframes', 'template', 'textarea', 'title', 'xmp', 'plaintext'];

    public const MAX_PASSES = 20;

    /** construct at the current position: a closed comment, or a tag (group 1 = '!'/'?'/'/', group 2 = name) */
    private const CONSTRUCT = '~\G(?:<!--.*?-->|<([!?/]?)([A-Za-z][A-Za-z0-9]*)[^>]*>)~s';

    public static function normalise(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');
        $value = preg_replace('~\r\n?~', "\n", $value);
        $controls = [];
        foreach ([...range(0, 8), 11, 12, ...range(14, 31), 127] as $byte) {
            $controls[chr($byte)] = '';
        }

        return strtr($value, $controls);
    }

    public static function clean(string $value): string
    {
        $value = self::normalise($value);
        for ($pass = 0; $pass <= self::MAX_PASSES; $pass++) {
            $next = self::pass($value);
            if ($next === $value) {
                return $value;
            }
            $value = $next;
        }

        return str_replace('<', '', $value);
    }

    /**
     * Whether clean() falls back (removes every '<'): its passes still change it after
     * MAX_PASSES changing passes and the confirming one.
     */
    public static function fallsBack(string $value): bool
    {
        $value = self::normalise($value);
        for ($pass = 0; $pass <= self::MAX_PASSES; $pass++) {
            $next = self::pass($value);
            if ($next === $value) {
                return false;
            }
            $value = $next;
        }

        return true;
    }

    public static function pass(string $v): string
    {
        $out = '';
        $i = 0;
        $n = strlen($v);
        while ($i < $n) {
            if ($v[$i] !== '<') {
                $out .= $v[$i++];

                continue;
            }
            $found = preg_match(self::CONSTRUCT, $v, $m, 0, $i);
            if ($found === false) {
                throw new RuntimeException('reference regex failed: '.preg_last_error_msg());
            }
            if ($found === 0) {
                $out .= '<'; // cannot start a comment or tag here: text
                $i++;

                continue;
            }
            $i += strlen($m[0]);
            $isStartTag = isset($m[2]) && $m[2] !== '' && $m[1] === '';
            if ($isStartTag && in_array(strtolower($m[2]), self::SCRIPT_LIKE, true)) {
                $close = stripos($v, '</'.strtolower($m[2]), $i);
                if ($close !== false) {
                    $closeGt = strpos($v, '>', $close);
                    $i = $closeGt === false ? $n : $closeGt + 1;
                }
            }
        }

        return $out;
    }
}
