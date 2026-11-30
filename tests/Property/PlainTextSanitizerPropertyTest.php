<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';
require_once __DIR__.'/Support/HostileText.php';
require_once __DIR__.'/Support/ReferencePlainText.php';
require_once __DIR__.'/Support/Html5StartTags.php';

use Eris\Generators;
use NewSolari\Core\Security\PlainTextSanitizer;
use NewSolari\Core\Tests\Property\Support\HostileText;
use NewSolari\Core\Tests\Property\Support\Html5StartTags;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Core\Tests\Property\Support\ReferencePlainText;
use PHPUnit\Framework\Attributes\Test;

/**
 * Properties of PlainTextSanitizer::clean() (every plain-text request field, before auth and
 * rate limiting) over generated adversarial text: markup fragments in every combination, nested
 * constructs that reassemble after an inner tag goes, script-like elements, control characters,
 * CR/LF and invalid UTF-8. A "complete tag" is the class docblock's: '<', optionally '!', '?' or
 * '/', an ASCII letter, and a '>' anywhere later.
 */
class PlainTextSanitizerPropertyTest extends PropertyTestCase
{
    /** '<' [!?/]? ASCII letter ... '>' (the first '>' after it; any '>' later will do) */
    public const COMPLETE_TAG = '~<[!?/]?[A-Za-z][^>]*>~';

    public const COMMENT = '~<!--.*?-->~s';

    private const MARKER = 'QQMARKQQ';

    #[Test]
    public function clean_is_idempotent(): void
    {
        $this->property(300)->forAll(HostileText::string())->then(function (string $x): void {
            $once = PlainTextSanitizer::clean($x);
            $this->assertSame($once, PlainTextSanitizer::clean($once), 'clean(clean(x)) !== clean(x) for x = '.self::show($x));
        });
    }

    #[Test]
    public function the_output_holds_no_complete_tag_and_no_comment(): void
    {
        $this->property(300)->forAll(HostileText::string())->then(function (string $x): void {
            $out = PlainTextSanitizer::clean($x);
            $this->assertDoesNotMatchRegularExpression(self::COMPLETE_TAG, $out, 'tag left in clean('.self::show($x).') = '.self::show($out));
            $this->assertDoesNotMatchRegularExpression(self::COMMENT, $out, 'comment left in clean('.self::show($x).') = '.self::show($out));
            $this->assertTrue(mb_check_encoding($out, 'UTF-8'), 'invalid UTF-8 from '.self::show($x));
        });
    }

    /**
     * The security question asked with the HTML5 tokenizer's own rules (quoted attribute values,
     * bogus comments, abrupt comment ends): a browser would create no element from the output.
     */
    #[Test]
    public function a_browser_would_create_no_element_from_the_output(): void
    {
        $this->property(300)->forAll(HostileText::string())->then(function (string $x): void {
            $out = PlainTextSanitizer::clean($x);
            $tag = Html5StartTags::first($out);
            $this->assertNull($tag, 'start tag '.self::show($tag).' in clean('.self::show($x).') = '.self::show($out));
        });
    }

    /**
     * Nothing is added: the output is the normalised input with parts deleted — for every value
     * that settles within the sanitizer's 20 passes. Deeper nesting (20+ levels of '<' that each
     * reassemble a tag) goes to the fallback, which removes every '<': see the two tests below.
     */
    #[Test]
    public function the_output_is_a_subsequence_of_the_normalised_input(): void
    {
        $this->property(300)->forAll(HostileText::string())->then(function (string $x): void {
            if (ReferencePlainText::fallsBack($x)) {
                return; // the legacy fallback: the_legacy_fallback_fails_closed
            }
            $out = PlainTextSanitizer::clean($x);
            $this->assertTrue(
                self::isSubsequence($out, ReferencePlainText::normalise($x)),
                'clean('.self::show($x).') = '.self::show($out).' adds text',
            );
        });
    }

    /**
     * What the fallback does guarantee: no '<' survives at all (it removes every one). (A
     * script-like name in the nest usually does not fall back: its content, closers included,
     * goes at once.)
     */
    #[Test]
    public function the_legacy_fallback_fails_closed(): void
    {
        $this->property(100)
            ->forAll(Generators::choose(20, 30), Generators::elements(HostileText::NAMES), HostileText::fragments())
            ->then(function (int $depth, string $name, string $text): void {
                $x = str_repeat('<', $depth).$name.'>'.str_repeat($name.'>', $depth - 1).$text;
                if (! ReferencePlainText::fallsBack($x)) {
                    return;
                }
                $out = PlainTextSanitizer::clean($x);
                $this->assertStringNotContainsString('<', $out, 'clean('.self::show($x).') = '.self::show($out));
            });
    }

    /**
     * Known deviation, reported (Security/** belongs to the session-hardening work): a value
     * whose passes change it 20 times is handed to legacy(), which HTML-encodes it, so 'R&D'
     * behind 20 levels of nesting is stored as 'R&amp;D' — the encoding the rewrite removed.
     * Minimal case: 20 x '<', then 20 x 'b>', then '&' (clean after its 20th pass already: the
     * loop does not check whether a 21st would change it). Falling back to deleting every
     * remaining '<' instead would keep "nothing added" and "no complete tag", and stay linear.
     * Fixed 2026-11-29; now a plain regression assertion.
     */
    #[Test]
    public function the_legacy_fallback_adds_entities_known_deviation(): void
    {
        $x = str_repeat('<', 20).str_repeat('b>', 20).'&';
        $out = PlainTextSanitizer::clean($x);
        $this->assertSame('&', $out);
    }

    #[Test]
    public function text_without_a_lt_sign_only_gets_normalised(): void
    {
        $this->property(300)->forAll(HostileText::textWithoutLt())->then(function (string $x): void {
            $this->assertSame(ReferencePlainText::normalise($x), PlainTextSanitizer::clean($x), 'x = '.self::show($x));
        });
    }

    #[Test]
    public function normalised_text_without_a_lt_sign_is_unchanged(): void
    {
        $this->property(200)->forAll(HostileText::textWithoutLt())->then(function (string $x): void {
            $x = ReferencePlainText::normalise($x);
            $this->assertSame($x, PlainTextSanitizer::clean($x), 'x = '.self::show($x));
        });
    }

    /** A closed script-like element (in the data state) takes its content with it. */
    #[Test]
    public function the_content_of_a_closed_script_like_element_never_survives(): void
    {
        $content = Generators::map(
            static fn (array $t): string => $t[0].self::MARKER.$t[1],
            Generators::tuple(HostileText::fragments(), HostileText::fragments()),
        );
        $this->property(300)
            ->forAll(HostileText::scriptElementParts(HostileText::dataStatePrefix(), $content, HostileText::fragments()))
            ->then(function (array $parts): void {
                [$x] = $parts;
                $out = PlainTextSanitizer::clean($x);
                $this->assertStringNotContainsString(self::MARKER, $out, 'clean('.self::show($x).') = '.self::show($out));
            });
    }

    /** Differential: the linear scanner computes what the naive reference of its rules does. */
    #[Test]
    public function clean_agrees_with_the_reference_implementation(): void
    {
        $this->property(500)->forAll(HostileText::string())->then(function (string $x): void {
            $this->assertSame(ReferencePlainText::clean($x), PlainTextSanitizer::clean($x), 'x = '.self::show($x));
        });
    }

    /**
     * Linear time: the same hostile pattern at 4x the length takes at most 8x as long (linear
     * is 4x, quadratic 16x). Best of three timings per size; a small absolute allowance absorbs
     * timer noise on fast inputs.
     */
    #[Test]
    public function clean_runs_in_linear_time_on_hostile_patterns(): void
    {
        // the patterns that made earlier versions quadratic, always checked: unclosed comments,
        // unclosed script-like openings (each searched to the end for its close), tag starts
        foreach (['<!--', '<style>', '<script>x', '<!--<style>', '<a', '<style', '<textarea><title>',
            '<<!--', '</', '<!-- <a ', 'x<y check -> ', '<iframe>-->', '<!--<script>'] as $known) {
            $this->assertLinear($known);
        }
        $unit = Generators::map(
            static fn (array $parts): string => implode('', $parts) ?: '<style',
            Generators::seq(Generators::elements([
                '<style', '<script', '<textarea ', '<title>', '<!--', '<!-', '<a', '<b>', '</', '<',
                '>', '-->', '</style', '</scr', 'x', ' ', '"', '<?', '<!', '<iframe', '<plaintext',
            ])),
        );
        $this->property(12)->forAll($unit)->then(function (string $unit): void {
            $this->assertLinear($unit);
        });
    }

    private function assertLinear(string $unit): void
    {
        $base = self::deep() ? 64 * 1024 : 32 * 1024;
        $small = str_repeat($unit, intdiv($base, strlen($unit)) + 1);
        $large = str_repeat($small, 4);
        $tSmall = self::bestTime(static fn () => PlainTextSanitizer::clean($small));
        $tLarge = self::bestTime(static fn () => PlainTextSanitizer::clean($large));
        $this->assertLessThanOrEqual(
            8 * $tSmall + 0.02,
            $tLarge,
            sprintf('unit %s: %.1f ms at %d bytes, %.1f ms at %d bytes', self::show($unit), $tSmall * 1000, strlen($small), $tLarge * 1000, strlen($large)),
        );
    }

    /**
     * Linear time also on the other slow path: text nested deeper than 20 passes resolve (each
     * pass peels one level), which then goes through the legacy purifier.
     */
    #[Test]
    public function clean_runs_in_linear_time_when_it_falls_back_to_the_legacy_purifier(): void
    {
        $this->property(4)->forAll(Generators::elements(['b', 'script', 'style', 'a']), Generators::choose(21, 40))
            ->then(function (string $name, int $depth): void {
                $nest = str_repeat('<', $depth).$name.'>'.str_repeat($name.'>', $depth - 1);
                $small = $nest.str_repeat('text & more < ', 2048);
                $large = $nest.str_repeat('text & more < ', 4 * 2048);
                $tSmall = self::bestTime(static fn () => PlainTextSanitizer::clean($small));
                $tLarge = self::bestTime(static fn () => PlainTextSanitizer::clean($large));
                $this->assertLessThanOrEqual(
                    8 * $tSmall + 0.02,
                    $tLarge,
                    sprintf('depth %d %s: %.1f ms at %d bytes, %.1f ms at %d bytes', $depth, $name, $tSmall * 1000, strlen($small), $tLarge * 1000, strlen($large)),
                );
            });
    }

    /** @return float seconds, the fastest of three runs */
    private static function bestTime(callable $run): float
    {
        $best = INF;
        for ($i = 0; $i < 3; $i++) {
            $start = hrtime(true);
            $run();
            $best = min($best, (hrtime(true) - $start) / 1e9);
        }

        return $best;
    }

    private static function isSubsequence(string $sub, string $of): bool
    {
        $j = 0;
        $n = strlen($sub);
        for ($i = 0; $i < $n; $i++) {
            $j = strpos($of, $sub[$i], $j);
            if ($j === false) {
                return false;
            }
            $j++;
        }

        return true;
    }
}
