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
     *  - one the zone skips (a DST gap) is read with the offset before the gap, as PHP reads it:
     *    later by the gap's length (Chicago 2026-03-08 02:30 is 03:30 CDT);
     *  - one the zone shows twice (the repeated hour) is the first time it is shown, the
     *    daylight-saving one (Chicago 2026-11-01 01:30 is 06:30Z). PHP's parser gives the second
     *    for zones east of UTC (Europe/Berlin 2026-10-25 02:30 is 01:30Z, +01:00, to it), so the
     *    wall clock is also read at the offset of a day before (the one in force before the
     *    change: a zone's changes are months apart), and that reading is taken when the zone
     *    shows the wall clock then, earlier.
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
        $before = $tz->getOffset($read->setTimestamp($read->getTimestamp() - 86400));
        $earlier = $read->setTimestamp($asUtc->getTimestamp() - $before);

        return $earlier < $read && $earlier->format('Y-m-d H:i:s') === $wall ? $earlier : $read;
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
