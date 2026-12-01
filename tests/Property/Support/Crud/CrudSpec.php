<?php

namespace NewSolari\Core\Tests\Property\Support\Crud;

/**
 * What a mini-app module supplies to the generic CRUD harness: its routes and response keys, its
 * table, and its fields (CrudField). Everything else (actors, partitions, the operations, the
 * reference model, the comparison after every step) is the harness's.
 */
final class CrudSpec
{
    /** The record's privacy field (MiniAppBase::getPrivacyField()). */
    public string $privacyField = 'is_public';

    /**
     * The routes validate the body before they look the record up (a FormRequest): a refused body
     * may answer 422 where the lookup would answer 404 or 403. Which refusal comes first is not
     * specified; both change nothing.
     */
    public bool $validatesBeforeLookup = true;

    /**
     * What a record of the caller's partition they may not read / change answers: 403, or 404
     * where the module hides its existence (budgets).
     */
    public int $forbiddenStatus = 403;

    /** The table has source_plugin (HasSourcePlugin): lists take `exclude_meta_app`. */
    public bool $sourceTracking = false;

    /**
     * A rule over several fields: fn (array $values, array $sent, string $op, ?array $current): ?string,
     * the reason a write is refused (null: accepted). $values are the record's fields after the
     * write, $sent the fields the request sent (name => stored value or null), $current the stored
     * fields before an update (null on create, or for an id with no record).
     */
    public ?\Closure $rule = null;

    /** Search text beyond the searchable fields: fn (array $values): list<string>. */
    public ?\Closure $extraHaystacks = null;

    /**
     * A search term longer than ApiConstants::SEARCH_TERM_MAX_LENGTH is refused (400), as
     * MiniAppControllerTrait::searchWithPlugin() does. false: the module's own search controller
     * does not (BaseController::searchTermFrom() has no limit): pinned, and reported.
     */
    public bool $searchTermLimit = true;

    /** A blank search term lists every record the caller may read (budgets), instead of a 400. */
    public bool $blankSearchListsAll = false;

    /** The search response's list key, when not the list's (null: $listKey). */
    public ?string $searchKey = null;

    /** Export formats the route takes (each checked); others answer 400. @var list<string> */
    public array $exportFormats = ['json', 'csv'];

    /** The export's CSV has the record id in its first column. */
    public bool $csvIdFirst = true;

    /**
     * Module keys a body may name that must be ignored (read-only fields: `['is_system', true]`),
     * sent besides the harness's own server-owned keys.
     *
     * @var list<array{0: string, 1: mixed}>
     */
    public array $extraInjections = [];

    /** What the harness leaves out for this module, and why (printed in the report). */
    public string $excluded = '';

    /** Steps per sequence (at most), sequences per run in normal mode. */
    public int $maxSteps = 14;

    /**
     * @param  class-string  $modelClass
     * @param  list<CrudField>  $fields
     * @param  array<string, mixed>  $seedBody  a valid create body (the records every sequence starts with)
     */
    public function __construct(
        public readonly string $module,
        public readonly string $basePath,
        public readonly string $table,
        public readonly string $modelClass,
        public readonly string $permissionPrefix,
        public readonly string $itemKey,
        public readonly string $listKey,
        public readonly array $fields,
        public readonly array $seedBody,
    ) {
        $names = array_map(fn (CrudField $f) => $f->name, $fields);
        if (! in_array($this->privacyField, $names, true)) {
            throw new \LogicException("{$module}: the spec has no {$this->privacyField} field");
        }
    }

    public function field(string $name): CrudField
    {
        foreach ($this->fields as $f) {
            if ($f->name === $name) {
                return $f;
            }
        }

        throw new \LogicException("{$this->module}: no field {$name}");
    }

    /** @return list<CrudField> */
    public function searchable(): array
    {
        return array_values(array_filter($this->fields, fn (CrudField $f) => $f->searchable));
    }
}
