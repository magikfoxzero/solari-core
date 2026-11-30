<?php

namespace NewSolari\Core\Validation;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Security\RecordAccess;

/**
 * A foreign key in a request must name a record the caller can READ, not merely one that
 * exists: `exists:budgets,record_id` let a member attach another user's private budget to her
 * invoice (or a private person to a seat, a private prompt to a chain, another user's message as
 * the parent of hers) and then read it back in full, because the response loads the relation.
 *
 * The record must be in the request's partition, not deleted, and readable under
 * RecordAccess's rules — the rules of checkDataAccess($record, $user, 'read'): system user,
 * partition admin, owner, public, or a live share. A record the caller may not read fails with
 * the same message as a missing one, so the rule does not reveal which ids exist.
 *
 *   new ReadableRecord(Budget::class, $user, $partitionId)            // a model this app loads
 *   ReadableRecord::table('files', $user, $partitionId, ['file', 'files'])
 *       ->ownedBy('uploaded_by', 'created_by')->alsoInHomePartition()  // a table only (receipts)
 *   (new ReadableRecord(Prompt::class, ...))->where(fn ($p, $u) => ...)   // an extra condition
 *   (new ReadableRecord(PrivateMessage::class, ...))
 *       ->readableWhen(fn ($m, $u) => $plugin->checkDataAccess($m, $u, 'read'))
 *       // a type whose plugin overrides checkDataAccess: its rule instead of RecordAccess's
 *
 * Replaces the receipts module's ReadableFile (which now delegates here).
 */
final class ReadableRecord implements ValidationRule
{
    /** @var list<string> */
    private array $ownerColumns = ['created_by'];

    /** @var list<string> */
    private array $shareableTypes = [];

    private bool $homePartitionToo = false;

    /** @var list<Closure> */
    private array $conditions = [];

    private string $column = 'record_id';

    private ?Closure $readable = null;

    /**
     * @param  string  $source  an Eloquent model class, or a table name (see table())
     */
    public function __construct(private string $source, private mixed $user, private ?string $partitionId)
    {
    }

    /**
     * A table whose model this app does not load. $shareableTypes are the morph aliases of its
     * model, the morph class first (['file', 'files']); a share counts only under the morph class,
     * as in the model's own app (RecordAccess::canReadRow).
     *
     * @param  list<string>  $shareableTypes
     */
    public static function table(string $table, mixed $user, ?string $partitionId, array $shareableTypes = []): self
    {
        $rule = new self($table, $user, $partitionId);
        $rule->shareableTypes = $shareableTypes;

        return $rule;
    }

    /** The columns that name the record's owner (default created_by). */
    public function ownedBy(string ...$columns): self
    {
        $this->ownerColumns = array_values($columns);

        return $this;
    }

    /** The column the value is matched against (default record_id). */
    public function column(string $column): self
    {
        $this->column = $column;

        return $this;
    }

    /**
     * Also accept records in the caller's home partition: /api/files/upload stores a file in the
     * uploader's home partition, which differs from the request's for a system admin working in
     * another partition (for everyone else the middleware makes the two the same).
     */
    public function alsoInHomePartition(): self
    {
        $this->homePartitionToo = true;

        return $this;
    }

    /**
     * An extra condition the record must meet: fn (Model|object $record, IdentityUserContract $user): bool.
     */
    public function where(Closure $condition): self
    {
        $this->conditions[] = $condition;

        return $this;
    }

    /**
     * Decide readability with this check INSTEAD of RecordAccess's owner/public/share rules,
     * for a type whose plugin overrides checkDataAccess — private messages are readable by
     * their sender and recipients, never because is_public or created_by says so:
     * fn (Model|object $record, IdentityUserContract $user): bool. The partition and deleted
     * filters still apply.
     */
    public function readableWhen(Closure $check): self
    {
        $this->readable = $check;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }
        if (! is_string($value) && ! is_int($value)) {
            $fail('The selected :attribute is invalid.');

            return;
        }

        $user = $this->user;
        if (! $user instanceof IdentityUserContract) {
            $fail('The selected :attribute is invalid.');

            return;
        }

        $source = $this->source;
        $model = is_subclass_of($source, Model::class) ? new $source() : null;
        $table = $model ? $model->getTable() : $this->source;
        $connection = $model ? $model->getConnection() : DB::connection();
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasTable($table)) {
            $fail('The :attribute cannot be verified: the '.$table.' table is not available to this service.');

            return;
        }

        $partitions = array_values(array_unique(array_filter([
            $this->partitionId,
            $this->homePartitionToo ? $user->getPartitionId() : null,
        ])));
        if ($partitions === [] && ! $user->isSystemUser()) {
            $fail('The selected :attribute is invalid.');

            return;
        }

        // the model's query without its global scopes (the partition and deleted filters are
        // applied here), or the bare table
        $query = $model ? $model->newQueryWithoutScopes() : $connection->table($table);
        $query->where($table.'.'.$this->column, (string) $value);
        if ($partitions !== [] && $schema->hasColumn($table, 'partition_id')) {
            $query->whereIn($table.'.partition_id', $partitions);
        }
        if ($schema->hasColumn($table, 'deleted')) {
            $query->where($table.'.deleted', false);
        }
        $record = $query->first();
        // the id as sent, not another spelling of it: MySQL's utf8mb4_unicode_ci matched
        // 'PBT-RR-...' to the stored 'pbt-rr-...' (and 'id ' to 'id'), so a reference was accepted
        // and stored in a form PHP's === and SQLite never match (RecordAccessPropertyTest, --db=mysql)
        $stored = match (true) {
            $record instanceof Model => $record->getAttribute($this->column),
            $record !== null => $record->{$this->column} ?? null,
            default => null,
        };
        if (! (is_string($stored) || is_int($stored)) || (string) $stored !== (string) $value) {
            $record = null;
        }

        // a model source gives a model, a table a raw row
        $readable = $record !== null && match (true) {
            $this->readable !== null => (bool) ($this->readable)($record, $user),
            $record instanceof Model => RecordAccess::canRead($record, $user, $this->ownerColumns),
            default => RecordAccess::canReadRow($record, $this->shareableTypes, $user, $this->ownerColumns),
        };
        foreach ($this->conditions as $condition) {
            $readable = $readable && (bool) $condition($record, $user);
        }

        if (! $readable) {
            $fail('The selected :attribute is invalid.');
        }
    }
}
