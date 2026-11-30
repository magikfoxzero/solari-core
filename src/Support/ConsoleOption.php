<?php

namespace NewSolari\Core\Support;

use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Console options read typed, refusing anything else.
 *
 * `(int) $this->option('grace')` turned `--grace=abc` into 0, and a retention or grace period of 0
 * deletes everything (files sweep, files quarantine, push cleanup, identity orphan:cleanup all
 * had that bug). Read the option here instead, at the start of handle(), before any work: a value
 * that is not a whole number throws, which artisan (and the scheduler) report as a failed run.
 */
final class ConsoleOption
{
    /**
     * A whole-number option (`--days=30`): absent, empty or null is $default; ASCII digits are their
     * value; anything else (`abc`, `-1`, `1.5`, `1e3`, an array option, a number too large for an
     * int) throws.
     *
     * @throws InvalidArgumentException naming the option and the value
     */
    public static function wholeNumber(Command $command, string $name, int $default): int
    {
        $value = $command->option($name);
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/', $value) === 1) {
            // FILTER_VALIDATE_INT refuses leading zeros ('007') and anything past PHP_INT_MAX
            $digits = ltrim($value, '0');
            $int = filter_var($digits === '' ? '0' : $digits, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if (is_int($int)) {
                return $int;
            }
        }

        throw new InvalidArgumentException(sprintf(
            'The --%s option must be a whole number (0 or more), %s given.',
            $name,
            is_string($value) ? '"'.$value.'"' : get_debug_type($value)
        ));
    }
}
