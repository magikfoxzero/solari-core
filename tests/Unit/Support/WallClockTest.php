<?php

namespace NewSolari\Core\Tests\Unit\Support;

use DateTimeImmutable;
use DateTimeZone;
use NewSolari\Core\Support\WallClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WallClock::instant(): the instant a wall clock names in a zone, by RFC 5545 section 3.3.5 - a
 * wall clock the zone shows twice is its first time, one the zone skips is read with the offset
 * before the gap (coverage/events.md EVT-05). Checked against an oracle built from the zone's
 * offsets alone (DateTimeZone::getTransitions(); never WallClock, PHP's parser or
 * setTimestamp()): named cases, and every change of every zone PHP lists in 1970-2037.
 *
 * Found 2026-12-02: instant() gave the second time of a wall clock repeated by a change between
 * two standard offsets (Africa/Tripoli 1996-09-29 23:00, TIME) or by a negative DST
 * (Europe/Dublin 1986-10-26 01:48, TIME's deep run): its correction went through setTimestamp(),
 * which PHP 8.3 answers with the second time there. And PHP's parser reads the second hour of
 * America/Indiana/Winamac's two-hour gap of 2007-03-11 at the offset after it, an instant before
 * the change (FIXUP-1's sweep).
 */
class WallClockTest extends TestCase
{
    /** @return array<string, array{string, string, string}> wall clock, zone, the instant (UTC) */
    public static function namedWallClocks(): array
    {
        return [
            'Tripoli: repeated by a change between two standard offsets (+02 to +01), the first time' => ['1996-09-29 23:00:00', 'Africa/Tripoli', '1996-09-29 21:00:00'],
            'Tripoli: the last second of the repeated stretch' => ['1996-09-29 23:59:59', 'Africa/Tripoli', '1996-09-29 21:59:59'],
            'Tripoli: an H:i time' => ['1996-09-29 23:30', 'Africa/Tripoli', '1996-09-29 21:30:00'],
            'Tripoli: the minute before the stretch, shown once' => ['1996-09-29 22:59:00', 'Africa/Tripoli', '1996-09-29 20:59:00'],
            'Tripoli: the wall clock after it, shown once' => ['1996-09-30 00:00:00', 'Africa/Tripoli', '1996-09-29 23:00:00'],
            'Dublin: repeated by a negative DST (winter GMT is the isdst one), the first time, IST' => ['1986-10-26 01:48:00', 'Europe/Dublin', '1986-10-26 00:48:00'],
            'Dublin 1986: the first wall clock of the repeated hour' => ['1986-10-26 01:00:00', 'Europe/Dublin', '1986-10-26 00:00:00'],
            'Dublin 1986: the minute before it, shown once' => ['1986-10-26 00:59:00', 'Europe/Dublin', '1986-10-25 23:59:00'],
            'Dublin 2026: the repeated hour is its first time' => ['2026-10-25 01:30:00', 'Europe/Dublin', '2026-10-25 00:30:00'],
            'Dublin 2026: in the spring gap, the offset before it (GMT)' => ['2026-03-29 01:30:00', 'Europe/Dublin', '2026-03-29 01:30:00'],
            'Chicago: the repeated hour of a DST fall-back is its first time, CDT' => ['2026-11-01 01:30:00', 'America/Chicago', '2026-11-01 06:30:00'],
            'Berlin: east of UTC, PHP parses the second time; the first, CEST' => ['2026-10-25 02:30:00', 'Europe/Berlin', '2026-10-25 00:30:00'],
            'Chicago: in the gap, the offset before it' => ['2026-03-08 02:30:00', 'America/Chicago', '2026-03-08 08:30:00'],
            'Lord Howe: in the half-hour gap' => ['2026-10-04 02:15:00', 'Australia/Lord_Howe', '2026-10-03 15:45:00'],
            'Winamac: in the second hour of a two-hour gap, the offset before it (PHP parses 07:59:59Z)' => ['2007-03-11 03:59:59', 'America/Indiana/Winamac', '2007-03-11 09:59:59'],
            'Winamac: in the first hour of that gap' => ['2007-03-11 02:30:00', 'America/Indiana/Winamac', '2007-03-11 08:30:00'],
            'Kathmandu, +05:45' => ['2026-06-01 12:00:00', 'Asia/Kathmandu', '2026-06-01 06:15:00'],
            'an offset zone' => ['2026-01-01 10:00:00', '+05:30', '2026-01-01 04:30:00'],
            'UTC, a G:i time' => ['2026-01-01 9:05', 'UTC', '2026-01-01 09:05:00'],
        ];
    }

    #[Test]
    #[DataProvider('namedWallClocks')]
    public function test_a_named_wall_clock_is_its_rfc_5545_instant(string $wall, string $zone, string $utc): void
    {
        $got = WallClock::instant($wall, $zone);

        $this->assertSame($utc, $got->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        $this->assertSame($zone, $got->getTimezone()->getName(), 'in the zone it was read in');
        $text = (new DateTimeImmutable($wall, new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        if (! self::skipped($text, $zone)) {
            $this->assertSame($text, $got->format('Y-m-d H:i:s'), 'shows the wall clock');
        }
    }

    /**
     * Every change of every zone PHP lists (backward-compatible names too) in 1970-2037: the wall
     * clocks at both edges and in the middle of each gap and repeated stretch and just around it,
     * against the oracle (ascending instants u with u + offset(u) = w; in a gap, w at the offset
     * before it).
     */
    #[Test]
    public function test_every_change_of_every_zone_from_1970_to_2037_is_read_as_rfc_5545_says(): void
    {
        $from = 0;
        $to = 2145916799;
        $wrong = [];
        $seen = ['shown once' => 0, 'shown twice' => 0, 'skipped' => 0];
        foreach (DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC) as $zone) {
            $segments = self::segments(new DateTimeZone($zone), $from - 4 * 86400, $to + 4 * 86400);
            for ($k = 1, $n = count($segments); $k < $n; $k++) {
                [$t, , $after] = $segments[$k];
                $before = $segments[$k - 1][2];
                $shift = $after - $before;
                if ($shift === 0 || $t < $from + 2 * 86400 || $t > $to - 2 * 86400) {
                    continue;
                }
                $anchor = $t + $before; // the wall clock the change happens at
                $len = abs($shift);
                $walls = [$anchor - $len - 1, $anchor - $len, $anchor - $len + 60, $anchor - 1, $anchor,
                    $anchor + 60, $anchor + intdiv($shift, 2), $anchor + $len - 1, $anchor + $len];
                foreach (array_unique($walls) as $w) {
                    $shown = self::showing($segments, $k, $w);
                    $want = $shown[0] ?? self::inGap($segments, $k, $w);
                    $this->assertNotNull($want, "oracle: {$zone} ".gmdate('Y-m-d H:i:s', $w).' neither shown nor in a gap');
                    $seen[count($shown) === 0 ? 'skipped' : (count($shown) === 1 ? 'shown once' : 'shown twice')]++;
                    $got = WallClock::instant(gmdate('Y-m-d H:i:s', $w), $zone)->getTimestamp();
                    if ($got !== $want) {
                        $wrong[] = sprintf('%s %s (%d instants): want %sZ, got %sZ', $zone, gmdate('Y-m-d H:i:s', $w),
                            count($shown), gmdate('Y-m-d H:i:s', $want), gmdate('Y-m-d H:i:s', $got));
                    }
                }
            }
        }

        $this->assertSame([], array_slice($wrong, 0, 20), count($wrong).' wall clocks read wrong');
        // not vacuous: each kind is there in numbers (tzdata 2026.1: ~104,000 / ~60,000 / ~45,000)
        foreach ($seen as $kind => $count) {
            $this->assertGreaterThan(10000, $count, "{$kind}: ".json_encode($seen));
        }
    }

    // ------------------------------------------------------------------ the oracle

    /**
     * The zone's offsets over [from, to): [start, end, offset] segments, from getTransitions()
     * (its first entry is the state at $from).
     *
     * @return list<array{int, int, int}>
     */
    private static function segments(DateTimeZone $tz, int $from, int $to): array
    {
        $tr = $tz->getTransitions($from, $to);
        if ($tr === false || $tr === []) {
            return [];
        }
        $tr = array_values($tr);
        $out = [];
        for ($i = 0, $n = count($tr); $i < $n; $i++) {
            $start = $i === 0 ? $from : (int) $tr[$i]['ts'];
            $end = $i + 1 < $n ? (int) $tr[$i + 1]['ts'] : $to;
            if ($end > $start) {
                $out[] = [$start, $end, (int) $tr[$i]['offset']];
            }
        }

        return $out;
    }

    /**
     * The instants (ascending) showing the wall clock $w (UTC seconds of its text), from the
     * segments around the k-th.
     *
     * @param  list<array{int, int, int}>  $segments
     * @return list<int>
     */
    private static function showing(array $segments, int $k, int $w): array
    {
        $out = [];
        for ($j = max(0, $k - 4), $n = min(count($segments), $k + 5); $j < $n; $j++) {
            $u = $w - $segments[$j][2];
            if ($u >= $segments[$j][0] && $u < $segments[$j][1]) {
                $out[] = $u;
            }
        }
        sort($out);

        return array_values(array_unique($out));
    }

    /**
     * $w read at the offset before the gap it is in; null when it is in none.
     *
     * @param  list<array{int, int, int}>  $segments
     */
    private static function inGap(array $segments, int $k, int $w): ?int
    {
        for ($j = max(1, $k - 4), $n = min(count($segments), $k + 5); $j < $n; $j++) {
            $t = $segments[$j][0];
            $before = $segments[$j - 1][2];
            $after = $segments[$j][2];
            if ($after > $before && $w >= $t + $before && $w < $t + $after) {
                return $w - $before;
            }
        }

        return null;
    }

    /** Whether $zone skips the wall clock $text (no instant shows it), by the oracle; an offset zone skips none. */
    private static function skipped(string $text, string $zone): bool
    {
        $w = (new DateTimeImmutable($text, new DateTimeZone('UTC')))->getTimestamp();
        $segments = self::segments(new DateTimeZone($zone), $w - 4 * 86400, $w + 4 * 86400);
        foreach ($segments as [$start, $end, $offset]) {
            if ($w - $offset >= $start && $w - $offset < $end) {
                return false;
            }
        }

        return $segments !== [];
    }
}
