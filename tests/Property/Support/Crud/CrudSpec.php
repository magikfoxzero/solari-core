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

    // (searchMinLength went in wave 6, FILT-6: a module's own minimum search length, under which a term
    // found nothing. Every search route takes core's one rule since A-63 removed invoices' 2: no spec set it.)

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
     * The list follows core's column rule (MiniAppBase::getDataQuery()): every column of the list's
     * table that the model does not hide is a filter, `?<column>=<value>`, a boolean column compared
     * as a boolean (a value that is not one matches nothing), an integer one as a number, text as
     * the database compares it; surrounding blanks are trimmed (TrimStrings), a blank value is no
     * filter. true: the harness generates such a filter for each field of a kind it compares
     * exactly on both databases (string, e-mail, URL, colour, enum, boolean, integer). Off by
     * default: many lists are their own and take only the filters they name (news, invoices,
     * private messages, support, youtube-transcripts' channels), and the filters a spec marks
     * ->filter() are generated either way, of any kind (C-98, 2026-12-06): an own list's boolean
     * filter is read as core's rule reads one unless the field says otherwise
     * (CrudField::nonBooleanRefused(): a 422), and compares the field as the caller sees it where the
     * spec has a $view (private messages: a recipient's own flags). One filter is left out by
     * naming it as `?<field>=` in $excluded, with the reason.
     */
    public bool $coreColumnFilters = false;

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

    /**
     * The name space of the unique fields (CrudField::uniqueInPartition): fn (array $fields, string
     * $owner): string, from a record's fields after the write and its owner. A value is taken only
     * by another record of the partition in the same space. Null: one space, the partition. (Tags:
     * system and partition tags share the partition's, each member's personal tags are their own -
     * TAGKIND-7, coverage/tags.md TAG-08.)
     */
    public ?\Closure $uniqueScope = null;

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

    /**
     * What the harness leaves out for this module, and why (printed in the report). A list filter
     * named here as `?<field>=` is not generated ($coreColumnFilters).
     */
    public string $excluded = '';

    /** Steps per sequence (at most), sequences per run in normal mode. */
    public int $maxSteps = 14;

    // ------------------------------------------------------------ participants' copies (PM-04, 2026-12-03)
    // A record whose participants each hold a copy with flags of their own (private messages:
    // the recipients' copies, the sender's flags on the message itself). Each knob defaults to the
    // behaviour above; a module that uses them states its rules in its spec.

    /** The routes are behind `partition.home`: every actor, a system user too, works in their home partition. */
    public bool $homePartition = false;

    /**
     * A live record of the partition that is gone for one actor alone (404 by id, in no list):
     * fn (CrudReference $m, string $actor, array $rec): bool (a message its sender deleted for themselves).
     */
    public ?\Closure $hiddenFrom = null;

    /** What delete answers for a record of the caller's partition they may not delete (null: $forbiddenStatus). */
    public ?int $forbiddenDeleteStatus = null;

    /**
     * Body keys besides the fields, drawn when the step runs (they may name other records):
     * fn (?CrudRandom $r, CrudReference $m, string $actor, string $partition, string $op): array{0: array<string, mixed>, 1: list<string>, 2: mixed},
     * the keys, the reasons the request is refused for them (none: accepted) and a plan for
     * $created. With no CrudRandom: a valid create body for a seed record.
     */
    public ?\Closure $bodyExtra = null;

    /** The model's new record after a create, from $bodyExtra's plan: fn (CrudReference $m, string $actor, array $rec, mixed $plan): array. */
    public ?\Closure $created = null;

    /**
     * The model's record after an accepted update: fn (CrudReference $m, string $actor, array $rec, array $values, array $sent): array,
     * $values evaluate()'s fields after the write, $sent the fields sent (null: the fields become
     * $values and updated_by the caller).
     */
    public ?\Closure $updated = null;

    /** What an accepted delete does to the model: fn (CrudReference $m, string $actor, string $id): void (null: deleted, deleted_by the caller). */
    public ?\Closure $deleted = null;

    /** The fields an answer shows a user: fn (string $userId, array $rec, string $op): array (null: the record's fields). */
    public ?\Closure $view = null;

    /** The module's own check of a record in an answer: fn (CrudReference $m, string $userId, array $rec, array $item, string $op): ?string, the difference ($rec: the model's record, a new one too). */
    public ?\Closure $itemCheck = null;

    /** Other tables against the model after every step: fn (CrudReference $m): ?string, the difference. */
    public ?\Closure $compareMore = null;

    /**
     * Routes on one record besides the CRUD ones (mark as read): name => [method, path after the
     * record's, fn (CrudReference $m, string $actor, string $partition, string $id): int the status,
     * fn (CrudReference $m, string $actor, string $id): void what a 200 does to the model, and
     * optionally (YT-04) fn (CrudReference $m, string $actor, string $id, int $status, array $json): ?string,
     * the answer's check (run before the model changes; the difference), and fn (int $status): bool,
     * the statuses whose answer changes the model (null: 200 only)].
     *
     * @var array<string, array{0: string, 1: string, 2: \Closure, 3: \Closure, 4?: ?\Closure, 5?: ?\Closure}>
     */
    public array $actions = [];

    /**
     * Lists besides the CRUD list (an inbox): name => [path after basePath, fn (CrudReference $m,
     * string $actor, string $partition): list<string> the ids it shows]; read with $listFrom, each
     * record checked through $view with the op 'view:<name>'.
     *
     * @var array<string, array{0: string, 1: \Closure}>
     */
    public array $views = [];

    /**
     * Sequences run before the generated ones, in the generated commands' form (op, actor,
     * header; target ['slot', n]; body and outcomes; inject; term, filter, format, action, view as
     * the op needs; a write's $bodyExtra keys as 'extra' => fn (CrudReference $m): array{0, 1, 2},
     * $bodyExtra's result for this step): outcomes a coverage gate asks for are then reached by
     * construction, not by the luck of the draw.
     *
     * @var list<list<array<string, mixed>>>
     */
    public array $fixedSequences = [];

    // ------------------------------------------------------- queued imports and own steps (YT-04, 2026-12-06)
    // A module whose create queues a job against an upstream (youtube-transcripts: a channel's import
    // from YouTube), with routes besides the CRUD ones. Each knob defaults to the behaviour above:
    // every other spec decodes the same sequences and runs them as before.

    /** What an accepted create answers (an import: 202, its job queued). */
    public int $createStatus = 201;

    /**
     * A fake upstream for the module's code (its queued jobs, run in a step): fn (): array, URL
     * pattern => response as Http::fake() takes them, registered before the harness's catch-all
     * 503 (null: the catch-all alone).
     */
    public ?\Closure $upstream = null;

    /**
     * Who sees a live record of the working partition in a list: fn (CrudReference $m, string $actor,
     * string $partition, array $rec): bool (null: whoever reads it, $readRule). A module whose list
     * and show disagree (youtube-transcripts: show by id is the partition's, the list the visibility
     * scope's).
     */
    public ?\Closure $listRule = null;

    /**
     * Run at the start of every sequence, inside its savepoint: fn (CrudReference $m): void (a queue
     * faked anew, so a step that runs the queued jobs runs this sequence's own).
     */
    public ?\Closure $beforeSequence = null;

    /**
     * Steps besides the CRUD operations, the actions and the views: name => [weight,
     * fn (CrudRandom $r, CrudReference $m, string $actor, string $partition, ?string $header, array $args): array],
     * the step's plan, drawn when it runs ($args: a fixed sequence's choices, its command's 'args'). A request: method, path, body (null: none), expect (the
     * statuses the model allows) and why, check: fn (int $status, array $json, string $text): ?string
     * (the difference), apply: fn (int $status, array $json): void (what it does to the model),
     * outcomes: fn (int $status): list<string>, label. Or, with method null, work of the system with no
     * request (run: fn (): void, then apply and outcomes; the queued jobs run).
     *
     * @var array<string, array{0: int, 1: \Closure}>
     */
    public array $requests = [];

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
