<?php

namespace NewSolari\Core\Tests\Unit\Support;

use NewSolari\Core\Support\GraphemeText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * GraphemeText (OQ-11): a text is cut between grapheme clusters, to a limit in code points that counts the
 * ellipsis, whatever the text: a cluster across the limit, one longer than it, invalid UTF-8, a huge text.
 */
class GraphemeTextTest extends TestCase
{
    /** @return array<string, string> one cluster of several code points each */
    private static function manyPointClusters(): array
    {
        return [
            'a combining accent' => "e\u{301}",
            'a flag' => "\u{1F1EB}\u{1F1F7}",
            'a ZWJ emoji' => "\u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467}",
            'Hangul jamo' => "\u{1112}\u{1161}\u{11AB}",
            'CR LF' => "\r\n",
        ];
    }

    /** @return iterable<string, array{string, int, string}> the cluster, how many code points of it are left of the cut, the text kept */
    public static function cutsAcrossACluster(): iterable
    {
        foreach (self::manyPointClusters() as $name => $cluster) {
            $points = mb_strlen($cluster, 'UTF-8');
            for ($inside = 0; $inside <= $points; $inside++) {
                $before = str_repeat('a', 10 - $inside);
                yield "{$name}, {$inside} of {$points} within" => [$before.$cluster.str_repeat('b', 9), $inside === $points ? $before.$cluster : $before];
            }
        }
    }

    #[Test]
    #[DataProvider('cutsAcrossACluster')]
    public function test_a_cluster_across_the_cut_is_dropped_whole(string $text, string $kept): void
    {
        $this->assertSame($kept, GraphemeText::cut($text, 10));
        $this->assertSame($kept.'...', GraphemeText::cut($text, 13, '...'), 'the limit counts the ellipsis');
    }

    #[Test]
    public function test_the_limit_counts_the_code_points_of_the_result_and_its_ellipsis(): void
    {
        $this->assertSame('abcde', GraphemeText::cut('abcde', 5, '...'), 'a text at the limit is whole');
        $this->assertSame('ab...', GraphemeText::cut('abcdef', 5, '...'));
        $this->assertSame('abcd'."\u{2026}", GraphemeText::cut('abcdef', 5, "\u{2026}"), 'counted in characters, not bytes');
        $this->assertSame('abcde', GraphemeText::cut('abcdef', 5));
        $this->assertSame(str_repeat("\u{1F600}", 5), GraphemeText::cut(str_repeat("\u{1F600}", 5), 5, '...'), 'four-byte characters');
        $this->assertSame(str_repeat("\u{1F600}", 2).'...', GraphemeText::cut(str_repeat("\u{1F600}", 6), 5, '...'));
    }

    #[Test]
    public function test_an_ellipsis_that_does_not_fit_is_left_out(): void
    {
        $this->assertSame('...', GraphemeText::cut('abcdef', 3, '...'));
        $this->assertSame('ab', GraphemeText::cut('abcdef', 2, '...'));
        $this->assertSame('', GraphemeText::cut('abcdef', 0, '...'));
        $this->assertSame('', GraphemeText::cut('', 0));
    }

    #[Test]
    public function test_a_negative_limit_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A text cannot be cut to -1 characters');
        GraphemeText::cut('', -1);
    }

    #[Test]
    public function test_one_cluster_longer_than_the_limit_becomes_the_ellipsis_or_nothing(): void
    {
        $cluster = 'e'.str_repeat("\u{301}", 300);

        $this->assertSame('...', GraphemeText::cut($cluster, 50, '...'));
        $this->assertSame('', GraphemeText::cut($cluster, 50));
        $this->assertSame('', GraphemeText::cut($cluster, 2, '...'), 'nor does the ellipsis fit');
        $this->assertSame('ab...', GraphemeText::cut('ab'.$cluster, 50, '...'));
        $this->assertSame($cluster, GraphemeText::cut($cluster, 301, '...'), 'whole when it fits');
    }

    #[Test]
    public function test_invalid_utf8_is_read_as_the_replacement_character(): void
    {
        $this->assertSame("a\u{FFFD}b", GraphemeText::cut("a\xFFb", 5), 'also when nothing is cut');
        $this->assertSame("a\u{FFFD}", GraphemeText::cut("a\xFFbc", 2));
        $this->assertSame("ab\u{FFFD}", GraphemeText::cut("ab\xC3", 3, '...'), 'a sequence cut short');
        $this->assertSame(["a", "\u{FFFD}", 'b'], GraphemeText::clusters("a\xFFb"));
    }

    #[Test]
    public function test_the_cost_depends_on_the_limit_not_on_the_text(): void
    {
        $marks = 'e'.str_repeat("\u{301}", 8_000_000); // 16 MB, one cluster
        $plain = str_repeat('a', 16_000_000);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $this->assertSame('...', GraphemeText::cut($marks, 500, '...'));
        $this->assertSame(str_repeat('a', 497).'...', GraphemeText::cut($plain, 500, '...'));

        $this->assertLessThan(1_000_000, memory_get_peak_usage() - $before, 'only the head is read');
    }

    #[Test]
    public function test_shorten_measures_as_its_caller_says(): void
    {
        $bytes = static fn (int $limit): \Closure => static fn (string $text): bool => strlen($text) <= $limit;

        $this->assertSame("\u{E9}\u{E9}...", GraphemeText::shorten(str_repeat("\u{E9}", 9), 9, '...', $bytes(8)));
        $this->assertSame('ab', GraphemeText::shorten('abcd', 5, '...', $bytes(2)), 'the ellipsis does not fit');
        $this->assertSame('ab', GraphemeText::shorten('abc', 5, '', $bytes(9)), 'a proper prefix, whatever fits');
        $this->assertSame('ab', GraphemeText::shorten('abcd', 3, '', $bytes(9)), 'the last cluster read may go on');
        $this->assertNull(GraphemeText::shorten('abc', 5, '...', static fn (string $text): bool => false));
        $this->assertNull(GraphemeText::shorten('', 5, '...', $bytes(9)), 'no text is shorter than none');
    }

    #[Test]
    public function test_the_clusters_of_a_text(): void
    {
        $clusters = ['a', ...array_values(self::manyPointClusters()), "\u{E9}", ' '];

        $this->assertSame($clusters, GraphemeText::clusters(implode('', $clusters)));
        $this->assertSame([], GraphemeText::clusters(''));
    }

    /** php -n loads no extension by file, intl included: nothing may be cut by another rule there. */
    #[Test]
    public function test_without_intl_a_cut_raises(): void
    {
        $code = 'require '.var_export((string) (new \ReflectionClass(GraphemeText::class))->getFileName(), true).';'
            .'echo extension_loaded("intl") ? "intl" : "none", "|", \\'.GraphemeText::class.'::cut("ab", 2), "|";'
            .'try { echo \\'.GraphemeText::class.'::cut("abc", 2); } catch (\Throwable $e) { echo $e->getMessage(); }';
        exec(escapeshellarg(PHP_BINARY).' -n -r '.escapeshellarg($code).' 2>&1', $out);

        $this->assertSame('none|ab|Class "IntlBreakIterator" not found', implode("\n", $out));
    }
}
