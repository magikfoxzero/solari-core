<?php

namespace NewSolari\Core\Tests\Property\Support\Crud;

/**
 * What a mini-app module supplies to the generic CRUD harness: its routes and response keys, its
 * table, and its fields (CrudField). Everything else (actors, partitions, the operations, the
 * reference model, the comparison after every step) is the harness's.
 */
final class CrudSpec
{
    /** Every operation the harness knows. */
    public const OPERATIONS = ['create', 'show', 'update', 'delete', 'restore', 'list', 'search', 'export'];

    /**
     * The record's privacy field (MiniAppBase::getPrivacyField()); null for a module without one
     * (news: partition-wide content; its read rule is its own, $readRule).
     */
    public ?string $privacyField = 'is_public';

    // ------------------------------------------------------------------ model extensions (CRUD-2)
    // Each defaults to the generic behaviour of the eleven wave-1 modules; a module that differs
    // states how in its spec, from its own documented rules, never by calling its code.

    /** The operations the module's routes offer: the others are never generated. @var list<string> */
    public array $operations = self::OPERATIONS;

    /**
     * Fields the server derives on a write: fn (array $values, string $op, ?array $current, array $sent): array,
     * the record's fields after the server's own changes (a folder's path from its name, an
     * event's end date from its start, news' published_at when it is published), applied before
     * $rule; $sent holds the fields the request sent (name => stored value, or null).
     */
    public ?\Closure $derive = null;

    /**
     * Who reads a live record of the working partition (show, list, search, export):
     * fn (CrudReference $m, string $actor, string $partition, array $rec): bool. Null: core's rule
     * (system user, partition admin, owner, public).
     */
    public ?\Closure $readRule = null;

    /** Who changes or deletes one: the same signature. Null: core's rule (system user, admin, owner). */
    public ?\Closure $writeRule = null;

    /**
     * A refusal before the record is looked up (after a FormRequest's field rules when
     * $validatesBeforeLookup): fn (CrudReference $m, string $actor, string $partition, string $op): ?int,
     * e.g. writes for administrators only (login banners: 403 for anyone else).
     */
    public ?\Closure $gate = null;

    /** What show answers for a record of the caller's partition they may not read (null: $forbiddenStatus). */
    public ?int $forbiddenReadStatus = null;

    /** The record in a create / show / update answer: fn (array $json, string $op): mixed (null: result.<itemKey>). */
    public ?\Closure $itemFrom = null;

    /** A list answer's records and total: fn (array $json): array{0: mixed, 1: mixed} (null: result.<listKey>, result.pagination.total). */
    public ?\Closure $listFrom = null;

    /** A search answer's records and total (null total: the route reports none). Null: as $listFrom, under $searchKey. */
    public ?\Closure $searchFrom = null;

    /** An export answer's data: fn (array $json, string $text, string $format): mixed, the rows (json) or the CSV text. */
    public ?\Closure $exportFrom = null;

    /** A shorter term (after trimming) finds nothing, 200 (invoices: 2). */
    public int $searchMinLength = 1;

    /** The search answers at most this many records, with no total (null: paged as the list). */
    public ?int $searchLimit = null;

    /**
     * The records every sequence starts with, made through the API: [actor, public, partition
     * header ('A' or 'B', for the system user; null: the actor's home)].
     *
     * @var list<array{0: string, 1: bool, 2: ?string}>
     */
    public array $seedPlan = [['a_owner', false, null], ['a_member', true, null], ['b_member', false, null], ['b_member', true, null]];

    /** The module's permissions withheld from an actor: actor => actions (news: 'manage'). @var array<string, list<string>> */
    public array $withheld = [];

    /** The delete route: fn (string $id): array{0: string, 1: string} method and path (null: DELETE basePath/id). */
    public ?\Closure $deleteRoute = null;

    /**
     * More world than the partitions and actors (rows a field refers to, a table of another
     * service the module reads): fn (\Illuminate\Foundation\Testing\TestCase $t, array $actors): void,
     * run once per test before the seed records.
     */
    public ?\Closure $world = null;

    /** The list takes `?<privacyField>=` as a filter (invoices' own list does not: false). */
    public bool $privacyFilter = true;

    /**
     * A create records its author as the last writer (updated_by), as MiniAppBase does; false for a
     * controller of its own that leaves updated_by null until the first update (none today: support's
     * FAQ and invoices did until 2026-12-02, SUP-10 and INVC-12).
     */
    public bool $updatedByOnCreate = true;

    /** Outcomes this module's run need not reach (and why, in $excluded): e.g. 'update 403' where no member may update. @var list<string> */
    public array $unreachable = [];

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

    // (Two acceptances were here until 2026-12-01: `searchTermLimit = false`, a module's own search
    // that took a term of any length (entities, inventory-objects, people: core's
    // BaseController::searchTermFrom() had no limit), and `blankSearchListsAll`, budgets' blank
    // search that listed everything. Every search route now reads its term with core's
    // requiredSearchTermFrom(): blank 400, longer than SEARCH_TERM_MAX_LENGTH characters 422.)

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
        // (the privacy field is checked by the harness's setUp: a spec may set it to null after this)
    }

    /** Whether the module offers $op. */
    public function offers(string $op): bool
    {
        return in_array($op, $this->operations, true);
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
