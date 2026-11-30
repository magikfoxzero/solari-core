<?php

namespace NewSolari\Core\Validation;

/**
 * Rules for a field of an existing record that apply only when the request CHANGES the field.
 *
 * Forms resend every field on save. A link checked on write (ReadableRecord: the budget of an
 * invoice, the prompt of a chain step, the person of a seat) was made when the linked record was
 * readable — by the record's owner, or by whoever linked it — and the next editor may not be able
 * to read it: a write-share recipient of an invoice whose budget is private to the owner got 422
 * on every save, because the SPA resends budget_id (reproduced 2026-11-29). Keeping a link does
 * not give the editor anything (responses leave out a linked record the caller cannot read), so
 * only a new value is checked.
 *
 *   'budget_id' => ['nullable', 'string', ...UnlessUnchanged::rules($request->input('budget_id'), $invoice->budget_id, new ReadableRecord(...))]
 *
 * The stored value must come from a record the caller may already write (or the comparison
 * itself tells a caller which value a record they cannot open holds).
 *
 * Generalises event-planning's LinkedRecordRules::unlessUnchanged (which now delegates here).
 */
final class UnlessUnchanged
{
    /**
     * $rules, or none when $value is the stored $current. ($value and $current are whatever the
     * request and the record hold: same() narrows them; the rules come back as given.)
     *
     * @template TRule
     *
     * @param  TRule  ...$rules
     * @return list<TRule>
     */
    public static function rules(mixed $value, mixed $current, mixed ...$rules): array
    {
        return self::same($value, $current) ? [] : array_values($rules);
    }

    /**
     * Is $value the stored $current? Ids only (string or int, compared as text: a column read
     * back as an int matches the same id sent as a string); null or '' is never "unchanged" —
     * clearing a link needs no check anyway.
     */
    public static function same(mixed $value, mixed $current): bool
    {
        if ($value === null || $value === '' || $current === null) {
            return false;
        }
        if (! (is_string($value) || is_int($value)) || ! (is_string($current) || is_int($current))) {
            return false;
        }

        return (string) $value === (string) $current;
    }
}
