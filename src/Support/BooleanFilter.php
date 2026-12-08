<?php

namespace NewSolari\Core\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * A boolean list filter (`?is_active=true`), read one way everywhere (FILT-6's rule, 2026-12-07;
 * one helper since CORE-7): 1 / true / on / yes and 0 / false / off / no, in any letter case
 * (filter_var() FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE), are the boolean; any other
 * scalar names none and matches nothing; null (absent, or blank: ConvertEmptyStringsToNull makes
 * `?is_active=` null) and a non-scalar (`?is_active[]=1`) are no filter.
 *
 * MiniAppBase::getDataQuery() reads a boolean column's filter so, and its control flags parse with
 * it (booleanFilter(): there a non-boolean is a 422). It replaces the copies FILT-6 gave the modules
 * that filter a boolean in their own query: news' is_pinned, private messages' flagFilter() (the
 * list's and the inbox's own flags), prompt chains' is_active, and bottles' admin lists
 * (challenges' is_global, achievements' and dex designs' is_active). Login banners, prompts and
 * broadcast messages leave theirs to the column rule. coverage/core.md CORE-66.
 */
final class BooleanFilter
{
    /** The boolean a scalar names; null when it names none, and for anything that is not a scalar. */
    public static function parse(mixed $value): ?bool
    {
        return is_scalar($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
    }

    /** Whether $value is a filter that names no boolean: a scalar parse() reads as null. */
    public static function matchesNothing(mixed $value): bool
    {
        return is_scalar($value) && self::parse($value) === null;
    }

    /**
     * The boolean the filter $value asks for, or null when the caller adds nothing: no filter, or
     * one that names no boolean - which has made $query match nothing (`1 = 0`) here.
     *
     * @param  Builder<*>  $query
     */
    public static function wanted(Builder $query, mixed $value): ?bool
    {
        if (self::matchesNothing($value)) {
            $query->whereRaw('1 = 0');
        }

        return self::parse($value);
    }
}
