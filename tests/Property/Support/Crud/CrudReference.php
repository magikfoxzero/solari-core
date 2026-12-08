<?php

namespace NewSolari\Core\Tests\Property\Support\Crud;

/**
 * The in-memory reference model of one mini-app's records, written from the documented rules
 * (PLAN.md section 1 / README "TLA+: record-level authorization": read = system user, or same
 * partition and (partition admin, owner, public); write and delete = system user, partition admin
 * or owner, never public alone; a deleted record is no one's), not from the code under test.
 *
 * Partitions: a regular user always works in their home partition; a system user in the partition
 * they select (X-Partition-ID), else their home. A record of another partition is invisible: 404 by
 * id, absent from every list. A record of one's own partition one may not read is a 403.
 *
 * Shares are not generated (RecordAccess / ReadableRecord properties and tla/authz cover them).
 */
final class CrudReference
{
    /** A value the server assigns on create (CrudField::$assigned), filled in from its answer. */
    public const ASSIGNED = "\0assigned";

    /**
     * extra: a module's own state of the record (CrudSpec::$created and the other hooks; private
     * messages: the recipients' copies).
     *
     * @var array<string, array{partition: string, owner: string, updated_by: string, fields: array<string, mixed>, deleted: bool, deleted_by: ?string, extra?: mixed}>
     */
    public array $records = [];

    /** Record ids in creation order (the slots commands name). @var list<string> */
    public array $order = [];

    /** Outcomes a spec's hook reached in the step that runs (the harness collects and clears them). @var list<string> */
    public array $outcomes = [];

    /**
     * The spec's own model state beyond the records (YT-04: youtube-transcripts' imports and videos,
     * CrudSpec::$requests), copied with the model for every sequence.
     *
     * @var array<string, mixed>
     */
    public array $state = [];

    /**
     * @param  array<string, array{id: string, home: string, system: bool, admin_of: list<string>}>  $actors
     */
    public function __construct(
        public readonly CrudSpec $spec,
        public readonly array $actors,
        public readonly bool $mysql,
    ) {
    }

    /** The partition a request works in (regular users: their home; a header names only it). */
    public function workingPartition(string $actor, ?string $header): string
    {
        $a = $this->actors[$actor];

        return $a['system'] && $header !== null && ! $this->spec->homePartition ? $header : $a['home'];
    }

    /** A live record of $partition that is gone for $actor alone (CrudSpec::$hiddenFrom). */
    public function hiddenFrom(string $actor, array $rec): bool
    {
        return $this->spec->hiddenFrom !== null && (bool) ($this->spec->hiddenFrom)($this, $actor, $rec);
    }

    public function isAdmin(string $actor, string $partition): bool
    {
        $a = $this->actors[$actor];

        return $a['system'] || in_array($partition, $a['admin_of'], true);
    }

    /** Whether $actor holds the module's $action permission (CrudSpec::$withheld). */
    public function holds(string $actor, string $action): bool
    {
        return ! in_array($action, $this->spec->withheld[$actor] ?? [], true);
    }

    /** Listed / searched / exported / shown to $actor working in $partition. */
    public function canRead(string $actor, string $partition, string $id): bool
    {
        $rec = $this->records[$id] ?? null;
        if ($rec === null || $rec['deleted'] || $rec['partition'] !== $partition || $this->hiddenFrom($actor, $rec)) {
            return false;
        }
        if ($this->spec->readRule !== null) {
            return (bool) ($this->spec->readRule)($this, $actor, $partition, $rec);
        }

        return $this->isAdmin($actor, $partition)
            || $rec['owner'] === $this->actors[$actor]['id']
            || ($this->spec->privacyField !== null && $rec['fields'][$this->spec->privacyField] === true);
    }

    /** GET by id: 404 (no live record in the working partition), 403 or 200. */
    public function readStatus(string $actor, string $partition, string $id): int
    {
        $rec = $this->records[$id] ?? null;
        if ($rec === null || $rec['deleted'] || $rec['partition'] !== $partition || $this->hiddenFrom($actor, $rec)) {
            return 404;
        }

        return $this->canRead($actor, $partition, $id) ? 200 : ($this->spec->forbiddenReadStatus ?? $this->spec->forbiddenStatus);
    }

    /** PUT / DELETE by id before the body is judged: 404, 403 or 200 (owner, admin, system user). */
    public function writeStatus(string $actor, string $partition, string $id): int
    {
        $rec = $this->records[$id] ?? null;
        if ($rec === null || $rec['deleted'] || $rec['partition'] !== $partition || $this->hiddenFrom($actor, $rec)) {
            return 404;
        }
        $may = $this->spec->writeRule !== null
            ? (bool) ($this->spec->writeRule)($this, $actor, $partition, $rec)
            : $this->isAdmin($actor, $partition) || $rec['owner'] === $this->actors[$actor]['id'];

        return $may ? 200 : $this->spec->forbiddenStatus;
    }

    /** @return list<string> ids $actor lists in $partition, in creation order */
    public function visible(string $actor, string $partition): array
    {
        return array_values(array_filter($this->order, fn (string $id) => $this->canList($actor, $partition, $id)));
    }

    /** Listed (and searched, exported) for $actor in $partition: CrudSpec::$listRule, else canRead(). */
    public function canList(string $actor, string $partition, string $id): bool
    {
        if ($this->spec->listRule === null) {
            return $this->canRead($actor, $partition, $id);
        }
        $rec = $this->records[$id] ?? null;

        return $rec !== null && ! $rec['deleted'] && $rec['partition'] === $partition && ! $this->hiddenFrom($actor, $rec)
            && (bool) ($this->spec->listRule)($this, $actor, $partition, $rec);
    }

    /**
     * The record's fields after a create or update with these field outcomes, or the reasons it is
     * refused.
     *
     * @param  array<string, array{0: string, 1?: mixed}>  $outcomes  field => generation outcome, for the fields sent
     * @param  array<string, mixed>|null  $current  the stored fields (update), null on create
     * @param  string|null  $owner  the record's owner (the creator on create): its unique fields' name space (CrudSpec::$uniqueScope)
     * @return array{ok: bool, values: array<string, mixed>, reasons: list<string>, fieldLevel: bool}
     */
    public function evaluate(string $op, array $outcomes, ?array $current, string $partition, ?string $selfId, ?string $owner = null): array
    {
        $values = $current ?? [];
        $sent = [];
        $reasons = [];
        foreach ($this->spec->fields as $f) {
            $present = array_key_exists($f->name, $outcomes);
            if ($op === 'create') {
                if (! $f->creatable) {
                    $values[$f->name] = $f->default;

                    continue;
                }
                if (! $present) {
                    if ($f->requiredOnCreate) {
                        $reasons[] = "{$f->name} is required";
                    }
                    $values[$f->name] = $f->assigned !== null ? self::ASSIGNED : $f->default;

                    continue;
                }
                if ($f->assigned !== null && $outcomes[$f->name][0] === 'null') {
                    $values[$f->name] = self::ASSIGNED; // the server's, as when it is left out

                    continue;
                }
            } elseif (! $present || ! $f->updatable) {
                continue;
            }
            $outcome = $outcomes[$f->name];
            $nullRule = $op === 'create' ? $f->nullOnCreate : $f->nullOnUpdate;
            switch ($outcome[0]) {
                case 'ok':
                    $values[$f->name] = $outcome[1];
                    $sent[$f->name] = $outcome[1];
                    break;
                case 'null':
                    if ($nullRule === CrudField::NULL_REFUSED) {
                        $reasons[] = "{$f->name}: null refused";
                    } elseif ($nullRule === CrudField::NULL_KEEPS && $op === 'update') {
                        // the stored value stays (nothing sent, for the rule over several fields)
                    } else {
                        $values[$f->name] = $nullRule === CrudField::NULL_DEFAULT ? $f->default : null;
                        $sent[$f->name] = null;
                    }
                    break;
                default:
                    $reasons[] = "{$f->name}: ".($outcome[1] ?? 'refused');
            }
        }
        $fieldLevel = $reasons !== [];
        if (! $fieldLevel && $this->spec->derive !== null && ($op === 'create' || $current !== null)) {
            $values = ($this->spec->derive)($values, $op, $current, $sent);
        }
        if (! $fieldLevel && $this->spec->rule !== null) {
            $why = ($this->spec->rule)($values, $sent, $op, $current);
            if (is_string($why)) {
                $reasons[] = $why;
            }
        }
        if ($reasons === []) {
            foreach ($this->spec->fields as $f) {
                if ($f->uniqueInPartition && ($values[$f->name] ?? null) !== null && $values[$f->name] !== self::ASSIGNED
                    && $this->taken($f, $values[$f->name], $partition, $selfId, $this->scopeOf($values, $owner))) {
                    $reasons[] = "{$f->name}: taken in the partition";
                }
            }
        }

        return ['ok' => $reasons === [], 'values' => $values, 'reasons' => $reasons, 'fieldLevel' => $fieldLevel];
    }

    /**
     * The name space of a record's unique fields (CrudSpec::$uniqueScope), or null: the partition's one.
     *
     * @param  array<string, mixed>  $fields
     */
    public function scopeOf(array $fields, ?string $owner): ?string
    {
        return $this->spec->uniqueScope === null ? null : (string) ($this->spec->uniqueScope)($fields, $owner ?? '');
    }

    /**
     * Another record of the partition (deleted ones too) has this value (MySQL: case-insensitive);
     * with $scope, only one in that name space (CrudSpec::$uniqueScope).
     */
    public function taken(CrudField $f, mixed $value, string $partition, ?string $selfId, ?string $scope = null): bool
    {
        foreach ($this->records as $id => $rec) {
            if ($id === $selfId || $rec['partition'] !== $partition
                || ($scope !== null && $this->scopeOf($rec['fields'], $rec['owner']) !== $scope)) {
                continue;
            }
            $other = $rec['fields'][$f->name] ?? null;
            if (is_string($other) && is_string($value)
                && ($this->mysql ? strtolower($other) === strtolower($value) : $other === $value)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a record matches a search term: some search text contains it (ASCII case-insensitive). */
    public function matches(string $id, string $term): bool
    {
        $needle = strtolower($term);
        foreach ($this->haystacks($id) as $text) {
            if (str_contains(strtolower($text), $needle)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function haystacks(string $id): array
    {
        $fields = $this->records[$id]['fields'];
        $out = [];
        foreach ($this->spec->searchable() as $f) {
            $text = $f->searchText($fields[$f->name] ?? null);
            if ($text !== null) {
                $out[] = $text;
            }
        }
        if ($this->spec->extraHaystacks !== null) {
            // (the record as a second argument: private messages search their sender's name)
            foreach (($this->spec->extraHaystacks)($fields, $this->records[$id]) as $text) {
                $out[] = $text;
            }
        }

        return $out;
    }
}
