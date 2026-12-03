<?php

namespace NewSolari\Core\Support;

/**
 * A wall clock: a date and a time with no offset, read in a named timezone. Events and event
 * plans store their times this way (start_date + start_time in the record's `timezone`), and so
 * do the events a recurring plan generates.
 *
 * One reading for every module that stores them: events (Event::startsAt() / endsAt()) and
 * event-planning (EventInstanceGeneratorService, EventPlan::timezoneName()). The rule was
 * EventInstanceGeneratorService::instantIn() (2026-11-30); Event read its wall clocks in the
 * app's timezone instead, so an event and the deletion of the generated events disagreed on when
 * the same event starts.
 */
final class WallClock
{
    /**
     * The validation rule for a timezone field whose wall clocks are read here: a zone name PHP
     * knows (DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC)), case and all. The
     * backward-compatible names are in on purpose: the SPA sends the browser's zone
     * (Intl.DateTimeFormat().resolvedOptions().timeZone), and Chrome reports ICU's canonical
     * names, several of them old ("Asia/Calcutta", "Europe/Kiev", "America/Buenos_Aires"), which
     * 'timezone:all' refuses. Refused: any other text, an offset ('+05:30') and a wrong case
     * ('america/chicago'), which PHP reads but which are not names.
     */
    public const ZONE_RULE = 'timezone:all_with_bc';

    /**
     * The instant a wall clock ('Y-m-d H:i:s'; 'H:i' and 'G:i' times are read too) in $zone names,
     * by RFC 5545 section 3.3.5, as a DateTimeImmutable in $zone:
     *  - one the zone skips (a DST gap) is read with the offset before the gap: later by the
     *    gap's length (Chicago 2026-03-08 02:30 is 03:30 CDT). PHP's parser reads it so in every
     *    gap of 1970-2037 but one: the second hour of America/Indiana/Winamac's two-hour gap of
     *    2007-03-11 at the offset after it (03:59:59 is 07:59:59Z, before the change); so a wall
     *    clock that neither reading below shows is taken at the offset of a day before (09:59:59Z);
     *  - one the zone shows twice (the repeated hour) is the first time it is shown, after a DST
     *    fall-back the daylight-saving one (Chicago 2026-11-01 01:30 is 06:30Z), after any other
     *    change the one before it (Africa/Tripoli 1996-09-29 23:00 is 21:00Z, +02:00; Europe/Dublin
     *    1986-10-26 01:48 is 00:48Z, IST, +01:00). PHP's parser gives the second
     *    for zones east of UTC (Europe/Berlin 2026-10-25 02:30 is 01:30Z, +01:00, to it), so the
     *    wall clock is also read at the offset of a day before (the one in force before the
     *    change: a zone's changes are months apart), and that reading is taken when the zone
     *    shows the wall clock then, earlier.
     * The instants are built from their timestamps ('@'.$ts, then setTimezone()), never with
     * setTimestamp() on a date-time in the zone: PHP 8.3 then settles a repeated wall clock as a
     * DST fall-back (isdst 1 to 0) would, and where the change is not one it returns the second
     * time even when asked for the first: a change between two standard offsets (Africa/Tripoli
     * 1996-09-29 23:00, +02 to +01: setTimestamp(21:00Z) gives 22:00Z) or a negative DST
     * (Europe/Dublin, whose winter GMT is the isdst one: setTimestamp(1986-10-26 00:48Z) gives
     * 01:48Z). instant() gave the second time there (coverage/events.md EVT-05).
     * Not getTransitions(): it returns false for an offset zone ('+05:30'), which its stub does
     * not say.
     *
     * @param  string  $zone  a zone DateTimeZone takes (zoneOrAppZone() gives one)
     *
     * @throws \Exception when $wall is not a date and time or $zone is not a zone
     */
    public static function instant(string $wall, string $zone): \DateTimeImmutable
    {
        $tz = new \DateTimeZone($zone);
        $asUtc = new \DateTimeImmutable($wall, new \DateTimeZone('UTC'));
        $wall = $asUtc->format('Y-m-d H:i:s');
        $read = new \DateTimeImmutable($wall, $tz);
        $before = $tz->getOffset(new \DateTimeImmutable('@'.($read->getTimestamp() - 86400)));
        $earlier = (new \DateTimeImmutable('@'.($asUtc->getTimestamp() - $before)))->setTimezone($tz);
        if ($earlier->format('Y-m-d H:i:s') === $wall) {
            return $earlier < $read ? $earlier : $read;
        }

        // shown once: PHP's reading; skipped (neither shows it): at the offset before the gap
        return $read->format('Y-m-d H:i:s') === $wall ? $read : $earlier;
    }

    /**
     * The zone a record's wall clocks are in: its own $zone when PHP knows it, else the app's
     * timezone (UTC when that is unset). The timezone columns took any text until 2026-11-30
     * (ZONE_RULE now), and a record without one is in the app's zone.
     */
    public static function zoneOrAppZone(?string $zone): string
    {
        if ($zone !== null && $zone !== '') {
            try {
                new \DateTimeZone($zone);

                return $zone;
            } catch (\Exception) {
                // unknown zone: fall back
            }
        }

        $appZone = config('app.timezone'); // may be unset or null

        return is_string($appZone) && $appZone !== '' ? $appZone : 'UTC';
    }
}
