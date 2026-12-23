<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/HostileText.php';
require_once __DIR__.'/Support/ReferencePlainText.php';

use Eris\Generators;
use NewSolari\Core\Support\GraphemeText;
use NewSolari\Core\Tests\Property\Support\HostileText;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Properties of GraphemeText::cut() (OQ-11, CORE-107). The texts are built from known clusters, so the expected cut
 * is counted here without ICU: as many whole clusters as fit. Any two of them side by side stay two clusters.
 */
class GraphemeTextPropertyTest extends PropertyTestCase
{
    private const CLUSTERS = [
        'a', ' ', '.', "\u{E9}", "\u{4E2D}", "\u{1F600}", "\r\n", "\n",
        "e\u{301}", "o\u{302}\u{323}\u{301}",                      // combining marks
        "\u{1F1EB}\u{1F1F7}", "\u{1F1EF}\u{1F1F5}",                // flags
        "\u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467}",             // a family
        "\u{1F44D}\u{1F3FD}", "\u{2764}\u{FE0F}",                  // a skin tone, a variation selector
        "\u{1112}\u{1161}\u{11AB}", "\u{1100}\u{1161}", "\u{D55C}", // Hangul jamo and a syllable
        "x\u{301}\u{301}\u{301}\u{301}\u{301}\u{301}\u{301}\u{301}\u{301}\u{301}\u{301}\u{301}", // 13 code points
    ];

    /** @param  list<string>  $clusters */
    private static function expected(array $clusters, int $limit, string $ellipsis): string
    {
        if (mb_strlen(implode('', $clusters), 'UTF-8') <= $limit) {
            return implode('', $clusters);
        }
        $suffix = mb_strlen($ellipsis, 'UTF-8') <= $limit ? $ellipsis : '';
        $kept = '';
        foreach ($clusters as $cluster) {
            if (mb_strlen($kept.$cluster.$suffix, 'UTF-8') > $limit) {
                break;
            }
            $kept .= $cluster;
        }

        return $kept.$suffix;
    }

    #[Test]
    public function the_cut_keeps_the_most_whole_clusters_that_fit(): void
    {
        $this->property(500)->forAll(
            Generators::seq(Generators::elements(self::CLUSTERS)),
            Generators::choose(0, 40),
            Generators::elements(['', '...', "\u{2026}"]),
        )->then(function (array $clusters, int $limit, string $ellipsis): void {
            $clusters = array_values(array_filter($clusters, is_string(...)));
            $text = implode('', $clusters);
            $cut = GraphemeText::cut($text, $limit, $ellipsis);

            $this->assertSame(self::expected($clusters, $limit, $ellipsis), $cut, "limit {$limit} of ".self::show($text));
            $this->assertSame($clusters, GraphemeText::clusters($text));
        });
    }

    #[Test]
    public function the_cut_of_any_bytes_is_valid_within_the_limit_a_prefix_and_settled(): void
    {
        $this->property(500)->forAll(
            HostileText::string(),
            Generators::choose(0, 40),
            Generators::elements(['', '...']),
        )->then(function (string $text, int $limit, string $ellipsis): void {
            $cut = GraphemeText::cut($text, $limit, $ellipsis);
            $label = "limit {$limit} of ".self::show($text).' gave '.self::show($cut);
            $read = json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
            $this->assertIsString($read);

            $this->assertTrue(mb_check_encoding($cut, 'UTF-8'), $label);
            $this->assertLessThanOrEqual($limit, mb_strlen($cut, 'UTF-8'), $label);
            $this->assertLessThanOrEqual(4 * $limit, strlen($cut), $label);
            $this->assertSame($cut, GraphemeText::cut($cut, $limit, $ellipsis), "cut again: {$label}");
            if ($cut !== $read) {
                $kept = $ellipsis !== '' && str_ends_with($cut, $ellipsis) ? substr($cut, 0, -strlen($ellipsis)) : $cut;
                $this->assertTrue(str_starts_with($read, $kept), $label);
                $this->assertGreaterThan($limit, mb_strlen($read, 'UTF-8'), "cut although it fits: {$label}");
            }
        });
    }
}
