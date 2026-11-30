<?php

namespace NewSolari\Core\Entity\Traits;

/**
 * @internal The column text of a calendar date on its way from StoresDatesInAppTimezone's
 * setAttribute() through Eloquent to its fromDateTime(), which stores it unchanged.
 */
final class CalendarDateText implements \Stringable
{
    public function __construct(public readonly string $text) {}

    public function __toString(): string
    {
        return $this->text;
    }
}
