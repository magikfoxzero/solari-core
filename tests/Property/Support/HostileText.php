<?php

namespace NewSolari\Core\Tests\Property\Support;

use Eris\Generator;
use Eris\Generators;

/**
 * Generators of adversarial text for the plain-text sanitizer: strings assembled from markup
 * fragments (tag starts, comment delimiters, script-like element names in mixed case, quotes),
 * text, control characters, CR/LF, multibyte and invalid UTF-8 pieces, and deliberately nested
 * constructs that only reassemble into a tag after an inner one is removed.
 */
final class HostileText
{
    /** Pieces that change how a scanner reads what follows. */
    public const MARKUP = [
        '<', '>', '/', '!', '?', '-', '--', '=', '"', "'",
        '<!--', '-->', '<!-', '<!---', '--!>', '<!-->', '<!--->', '--->',
        '</', '<!', '<?', '?>', '<<', '>>', '< ', ' >', '<=', '3<5', 'a<b', 'x<y check ->',
        '<b>', '</b>', '<B>', '<a href="x">', '<a title=">">', '<img src=x onerror=alert(1)>',
        '<!doctype html>', '<?xml version="1.0"?>', '<svg/onload=alert(1)>', '<scr', 'ipt>',
        '<script>', '</script>', '<SCRIPT>', '</Script >', '</script', '<style>', '</style>',
        '<style', '<textarea>', '</textarea>', '<title>', '</title>', '<xmp>', '<plaintext>',
        '<iframe src=x>', '</iframe>', '<noscript>', '</noscript>', '<template>', '</template>',
        '<object>', '</object>', '<embed>', '<noembed>', '</noembed>', '<noframes>',
        '</noframes>', '<script-x>', '</scripts>', '<style/x>',
        '<1>', '</1>', '<!1>', '<?1>', '< b>', '<é>', '<日>',
    ];

    /** Element names, in mixed case, so a fragment can complete a tag started by another. */
    public const NAMES = [
        'script', 'SCRIPT', 'Script', 'style', 'iframe', 'object', 'embed', 'noscript', 'noembed',
        'noframes', 'template', 'textarea', 'title', 'xmp', 'plaintext', 'a', 'b', 'img', 'div', 'x1',
    ];

    /** Ordinary text, whitespace and characters a normaliser touches. */
    public const TEXT = [
        'a', 'b', 'x', 'Z', '0', '1', ' ', '  ', "\n", "\t", "\r", "\r\n", "\n\r", "\r\r\n",
        '&', '&amp;', '&lt;', '&gt;', '&#60;', '&nbsp;', '&', 'R&D', '?a=1&b=2', ';', ':',
        "\0", "\x01", "\x08", "\x0B", "\x0C", "\x0E", "\x1F", "\x7F",
        'é', 'ß', '日本語', '😀', "\u{2028}", "\u{FEFF}", "\u{FF1C}", "\u{200B}", "\u{0085}",
        "\xFF", "\xC3", "\xE2\x82", "\xF0\x9F\x98", "\xC0\xBC", "\xED\xA0\x80", "\xF4\x90\x80\x80",
    ];

    /** Any adversarial string: a mix of fragments, names and text. */
    public static function string(): Generator
    {
        return Generators::frequency(
            [6, self::fragments()],
            [2, self::nested()],
            [1, self::scriptElement(self::dataStatePrefix(), self::fragments())],
            [1, self::bytes()],
        );
    }

    /** Concatenated fragments. */
    public static function fragments(): Generator
    {
        return Generators::map(
            static fn (array $parts): string => implode('', $parts),
            Generators::seq(Generators::frequency(
                [4, Generators::elements(self::MARKUP)],
                [2, Generators::elements(self::NAMES)],
                [4, Generators::elements(self::TEXT)],
            )),
        );
    }

    /** Text without any '<' (what is left alone apart from normalisation). */
    public static function textWithoutLt(): Generator
    {
        return Generators::map(
            static fn (array $parts): string => str_replace('<', '', implode('', $parts)),
            Generators::seq(Generators::frequency(
                [6, Generators::elements(self::TEXT)],
                [2, Generators::elements(self::NAMES)],
                [2, Generators::elements(['>', '-->', '/', '!', '?', '"', '=', '->', ' > '])],
            )),
        );
    }

    /** Raw bytes, including invalid UTF-8 and every control character. */
    public static function bytes(): Generator
    {
        return Generators::map(
            static fn (array $bytes): string => implode('', array_map('chr', $bytes)),
            Generators::seq(Generators::frequency(
                [3, Generators::choose(0, 255)],
                [2, Generators::elements([ord('<'), ord('>'), ord('/'), ord('!'), ord('-'), ord('a'), ord('S')])],
            )),
        );
    }

    /**
     * A construct that reassembles: depth levels of '<' before an inner tag, each closed by
     * 'name>' after it ('<<<b>b>b>' needs three passes), with fragments around it.
     */
    public static function nested(): Generator
    {
        // (a map over a tuple, not bind(): Eris 1.3 cannot shrink a bind() inside frequency())
        return Generators::map(
            static fn (array $t): string => $t[2]
                .str_repeat('<', $t[0]).$t[1].'>'.str_repeat($t[1].'>', $t[0] - 1)
                .$t[3],
            Generators::tuple(
                Generators::choose(1, 24),
                Generators::elements(self::NAMES),
                self::fragments(),
                self::fragments(),
            ),
        );
    }

    /**
     * Text and harmless complete tags, never inside an open tag, comment or script-like element
     * afterwards: what can precede an element that must still be read as one.
     */
    public static function dataStatePrefix(): Generator
    {
        return Generators::map(
            static fn (array $parts): string => implode('', $parts),
            Generators::seq(Generators::frequency(
                [6, Generators::elements(self::TEXT)],
                [2, Generators::elements(['<b>', '</b>', '<a href="x">', '</a>', '<img src=x>', '<br/>',
                    '<p class="a">', '<!-- c -->', '<!doctype html>', '3 < 5', '> '])],
            )),
        );
    }

    /**
     * prefix + <name attrs> + content + </name ...> + suffix, where the content holds no
     * '</name' (case-insensitively, also after normalisation, which can join '</' + NUL +
     * 'script'): a closed script-like element. Returns [string, content, name].
     */
    public static function scriptElementParts(Generator $prefix, Generator $content, Generator $suffix): Generator
    {
        return Generators::map(
            static function (array $t): array {
                [$pre, $name, $attrs, $content, $closeTail, $suf] = $t;
                // keep the opening tag's attributes free of '>' and the content free of a close
                // (looped: removing '</script' from '</scr</scriptipt' leaves '</script')
                $attrs = str_replace('>', '', $attrs);
                $content = ReferencePlainText::normalise($content);
                while (stripos($content, '</'.$name) !== false) {
                    $content = str_ireplace('</'.$name, '', $content);
                }
                $closeTail = str_replace('>', '', $closeTail);

                return [$pre.'<'.$name.$attrs.'>'.$content.'</'.$name.$closeTail.'>'.$suf, $content, $name];
            },
            Generators::tuple(
                $prefix,
                Generators::elements(['script', 'SCRIPT', 'Script', 'style', 'iframe', 'object',
                    'embed', 'noscript', 'noembed', 'noframes', 'template', 'textarea', 'title',
                    'xmp', 'plaintext', 'sTyLe']),
                Generators::elements(['', ' ', ' type="text/javascript"', ' src=x', '/', "\n", ' a=\'<\'']),
                $content,
                Generators::elements(['', ' ', 'x', ' foo="bar"', "\t"]),
                $suffix,
            ),
        );
    }

    public static function scriptElement(Generator $prefix, Generator $suffix): Generator
    {
        return Generators::map(
            static fn (array $parts): string => $parts[0],
            self::scriptElementParts($prefix, self::fragments(), $suffix),
        );
    }
}
