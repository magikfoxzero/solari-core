<?php

namespace NewSolari\Core\Tests\Property\Support;

/**
 * The first start tag an HTML5 tokenizer (WHATWG HTML, "Tokenization") would emit for a text,
 * starting in the data state: the security question "would a browser turning this into DOM
 * create an element?". Independent of PlainTextSanitizer and stricter than its documented rule:
 * quoted attribute values hide '>' ('<a title=">">' is one tag), '<?' and '<!' that do not
 * start a comment are bogus comments ending at the next '>', comments may close abruptly
 * ('<!-->'), and a tag that reaches the end of the input is dropped (EOF in tag).
 *
 * Only start tags create elements, so after the first one nothing else matters and raw-text
 * elements (script, style, ...) need no special handling. Character references do not change
 * where tags start or end. The input is assumed normalised (no CR, no NUL).
 */
final class Html5StartTags
{
    /** @return string|null the source text of the first start tag, or null when none */
    public static function first(string $s): ?string
    {
        $n = strlen($s);
        $i = 0;
        while ($i < $n) {
            $lt = strpos($s, '<', $i);
            if ($lt === false) {
                return null;
            }
            $i = $lt + 1;
            $c = $s[$i] ?? '';
            if (self::alpha($c)) {
                $end = self::tagEnd($s, $i);
                if ($end === null) {
                    return null; // EOF in tag: nothing is emitted, and nothing follows
                }

                return substr($s, $lt, $end - $lt + 1);
            }
            if ($c === '/') {
                $d = $s[$i + 1] ?? '';
                if (self::alpha($d)) {
                    $end = self::tagEnd($s, $i + 1); // an end tag: skipped, creates nothing
                    if ($end === null) {
                        return null;
                    }
                    $i = $end + 1;
                } elseif ($d === '>') {
                    $i += 2; // '</>' is dropped
                } elseif ($d === '') {
                    return null;
                } else {
                    $i = self::bogusCommentEnd($s, $i + 1);
                }

                continue;
            }
            if ($c === '!') {
                if (substr($s, $i + 1, 2) === '--') {
                    $i = self::commentEnd($s, $i + 3);
                } else {
                    // DOCTYPE ends at the first '>' too (even inside its quoted identifiers);
                    // CDATA outside foreign content and anything else is a bogus comment
                    $i = self::bogusCommentEnd($s, $i + 1);
                }

                continue;
            }
            if ($c === '?') {
                $i = self::bogusCommentEnd($s, $i); // '?' is part of the comment
            }
            // anything else: the '<' was text; continue in the data state at $i
        }

        return null;
    }

    private static function alpha(string $c): bool
    {
        return $c !== '' && (($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z'));
    }

    private static function space(string $c): bool
    {
        return $c === "\t" || $c === "\n" || $c === "\f" || $c === ' ';
    }

    /**
     * From the tag name's first letter: the offset of the '>' that ends the tag, or null at EOF.
     * Tag name, attribute name and unquoted value states end at '>'; quoted values do not.
     */
    private static function tagEnd(string $s, int $i): ?int
    {
        $n = strlen($s);
        $state = 'name';
        for (; $i < $n; $i++) {
            $c = $s[$i];
            switch ($state) {
                case 'name':
                    if (self::space($c)) {
                        $state = 'beforeAttrName';
                    } elseif ($c === '/') {
                        $state = 'selfClosing';
                    } elseif ($c === '>') {
                        return $i;
                    }
                    break;
                case 'beforeAttrName':
                    if (self::space($c)) {
                        break;
                    }
                    if ($c === '/' || $c === '>') {
                        $state = 'afterAttrName';
                        $i--; // reconsume

                        break;
                    }
                    $state = 'attrName'; // '=' here starts a name '=' (an error, same effect)
                    break;
                case 'attrName':
                    if (self::space($c) || $c === '/' || $c === '>') {
                        $state = 'afterAttrName';
                        $i--;
                    } elseif ($c === '=') {
                        $state = 'beforeAttrValue';
                    }
                    break;
                case 'afterAttrName':
                    if (self::space($c)) {
                        break;
                    }
                    if ($c === '/') {
                        $state = 'selfClosing';
                    } elseif ($c === '=') {
                        $state = 'beforeAttrValue';
                    } elseif ($c === '>') {
                        return $i;
                    } else {
                        $state = 'attrName';
                    }
                    break;
                case 'beforeAttrValue':
                    if (self::space($c)) {
                        break;
                    }
                    if ($c === '"') {
                        $state = 'valueDouble';
                    } elseif ($c === "'") {
                        $state = 'valueSingle';
                    } elseif ($c === '>') {
                        return $i; // missing-attribute-value: the tag is emitted
                    } else {
                        $state = 'valueUnquoted';
                    }
                    break;
                case 'valueDouble':
                    if ($c === '"') {
                        $state = 'afterValueQuoted';
                    }
                    break;
                case 'valueSingle':
                    if ($c === "'") {
                        $state = 'afterValueQuoted';
                    }
                    break;
                case 'valueUnquoted':
                    if (self::space($c)) {
                        $state = 'beforeAttrName';
                    } elseif ($c === '>') {
                        return $i;
                    }
                    break;
                case 'afterValueQuoted':
                    if (self::space($c)) {
                        $state = 'beforeAttrName';
                    } elseif ($c === '/') {
                        $state = 'selfClosing';
                    } elseif ($c === '>') {
                        return $i;
                    } else {
                        $state = 'beforeAttrName';
                        $i--;
                    }
                    break;
                case 'selfClosing':
                    if ($c === '>') {
                        return $i;
                    }
                    $state = 'beforeAttrName';
                    $i--;
                    break;
            }
        }

        return null;
    }

    /** Offset after a bogus comment that starts at $i (it ends at the next '>' or at EOF). */
    private static function bogusCommentEnd(string $s, int $i): int
    {
        $gt = strpos($s, '>', $i);

        return $gt === false ? strlen($s) : $gt + 1;
    }

    /**
     * Offset after a comment whose body starts at $i (just after '<!--'): comment start states
     * close on '>' or '->' at once (abrupt-closing-of-empty-comment); the comment then ends at
     * '-->' or '--!>' (incorrectly-closed-comment), or at EOF.
     */
    private static function commentEnd(string $s, int $i): int
    {
        $n = strlen($s);
        if (($s[$i] ?? '') === '>') {
            return $i + 1;
        }
        if (substr($s, $i, 2) === '->') {
            return $i + 2;
        }
        for ($j = $i; $j < $n; $j++) {
            if ($s[$j] !== '-' || ($s[$j + 1] ?? '') !== '-') {
                continue;
            }
            // comment end state after '--': further '-' stay in it; '>' or '!>' close it
            $k = $j + 2;
            while (($s[$k] ?? '') === '-') {
                $k++;
            }
            if (($s[$k] ?? '') === '>') {
                return $k + 1;
            }
            if (($s[$k] ?? '') === '!' && ($s[$k + 1] ?? '') === '>') {
                return $k + 2;
            }
            $j = $k - 1; // back in the comment state
        }

        return $n;
    }
}
