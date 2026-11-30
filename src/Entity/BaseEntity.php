<?php

namespace NewSolari\Core\Entity;

use NewSolari\Core\Entity\Traits\BelongsToPartition;
use NewSolari\Core\Entity\Traits\SoftDeleteCascade;
use NewSolari\Core\Entity\Traits\SoftDeletes;
use NewSolari\Core\Entity\Traits\StoresDatesInAppTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * createWithValidation() and BelongsToPartition::bootBelongsToPartition() call `new static`:
 * every entity must stay constructible as Eloquent's Model is, with `(array $attributes = [])`.
 * PHPStan checks each subclass constructor against that (the tag below), instead of trusting it.
 *
 * The columns every entity table has, so code that holds "some entity" reads them as typed
 * attributes. Only these two: tests/Unit/Entity/BaseEntityCommonColumnsTest checks every concrete
 * subclass in every package against this list (column present, not nullable). partition_id and
 * created_by are not on it — 12 entity tables have no partition_id (child records that belong to
 * their parent's partition: PersonEmail, TaskChecklist, FileVersion, ...; identity_partitions
 * itself), several allow null, and 45 have no created_by — so they are read through
 * partitionIdOrNull() / createdByOrNull(), whose null the caller must handle.
 *
 * @property string $record_id the primary key
 * @property bool $deleted the soft-delete flag (SoftDeletes casts it to boolean)
 *
 * @phpstan-consistent-constructor
 */
abstract class BaseEntity extends Model
{
    use SoftDeletes, SoftDeleteCascade, BelongsToPartition;

    // Date-times are stored as the instant they name ('...-06:00' and Carbons in other zones are
    // converted to the app timezone; Eloquent kept their wall-clock): fromDateTime(). This
    // class's setAttribute() overrides the trait's, so it calls calendarDateAsWritten() itself.
    use StoresDatesInAppTimezone;

    /**
     * The attributes that should be encrypted.
     *
     * @var list<string>
     */
    protected $encrypted = [];

    /**
     * The validation rules for the entity: attribute => rule string, a rule object, or a list of
     * rules (strings and rule objects).
     *
     * @var array<string, string|object|list<string|object>>
     */
    protected $validations = [];

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table;

    /**
     * The primary key for the model.
     *
     * @var string
     */
    protected $primaryKey = 'record_id';

    /**
     * The "type" of the primary key ID.
     *
     * @var string
     */
    protected $keyType = 'string';

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        // Automatically generate UUID for record_id if not set
        static::creating(function ($model) {
            // getKeyName() is a string (Eloquent has no composite keys; no entity overrides it)
            $keyName = $model->getKeyName();
            if (empty($model->{$keyName})) {
                $model->{$keyName} = (string) Str::uuid();
            }
        });
    }

    /**
     * Create a new entity with validation.
     *
     * @param  array<string, mixed>  $data  attribute values (any attribute the model fills)
     * @return static
     *
     * @throws ValidationException
     */
    public static function createWithValidation(array $data)
    {
        $instance = new static;

        // Ensure record_id is set before validation
        if (empty($data['record_id'])) {
            $data['record_id'] = (string) Str::uuid();
        }

        // Validate the data
        $instance->validateData($data);

        // NOTE: Do NOT call encryptFields() here - setAttribute() handles encryption
        // to prevent double encryption when create() calls fill() -> setAttribute()

        // what static::create($data) forwards to, spelled out: typed static (the forwarded call
        // is typed as the base class)
        return $instance->newQuery()->create($data);
    }

    /**
     * Update the entity with validation.
     *
     * @param  array<string, mixed>  $data  attribute values (any attribute the model fills)
     * @return bool
     *
     * @throws ValidationException
     */
    public function updateWithValidation(array $data)
    {
        // Validate the data
        $this->validateData($data);

        // NOTE: Do NOT call encryptFields() here - setAttribute() handles encryption
        // to prevent double encryption when update() calls fill() -> setAttribute()

        return $this->update($data);
    }

    /**
     * Validate the given data.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    protected function validateData(array $data): void
    {
        if (! empty($this->validations)) {
            $validator = Validator::make($data, $this->validations);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }
        }
    }

    /**
     * Encrypt sensitive fields.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function encryptFields(array $data)
    {
        foreach ($this->encrypted as $field) {
            if (isset($data[$field])) {
                $data[$field] = Crypt::encryptString(self::encryptableText($field, $data[$field]));
            }
        }

        return $data;
    }

    /**
     * The text an encrypted attribute stores: a string, or a number or boolean as its text (what
     * Crypt::encryptString() made of them before). Anything else (an array, an object) cannot be
     * encrypted as text: our caller's error, not the user's.
     */
    private static function encryptableText(string $key, mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        throw new \InvalidArgumentException("Encrypted attribute {$key} must be text, got ".get_debug_type($value));
    }

    /**
     * Decrypt sensitive fields.
     *
     * @param  string|null  $value
     * @return string|null
     */
    protected function decryptField($value)
    {
        if ($value === null) {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Exception $e) {
            return $value;
        }
    }

    /**
     * Get the encrypted attribute.
     *
     * @param  string  $key
     * @return mixed
     */
    public function getAttribute($key)
    {
        $value = parent::getAttribute($key);

        // an encrypted column holds the ciphertext text; anything else is returned as stored
        if (in_array($key, $this->encrypted) && is_string($value)) {
            return $this->decryptField($value);
        }

        return $value;
    }

    /**
     * Set the encrypted attribute.
     *
     * @param  string  $key
     * @param  mixed  $value
     */
    public function setAttribute($key, $value)
    {
        $value = $this->emptyDateAsNull($key, $value);

        // Only encrypt non-null values for encrypted fields
        if (in_array($key, $this->encrypted) && $value !== null) {
            $value = Crypt::encryptString(self::encryptableText($key, $value));
        }

        parent::setAttribute($key, $this->calendarDateAsWritten($key, $value));
    }

    /**
     * Delete the entity with validation (soft delete).
     *
     * Sets the 'deleted' flag to true instead of removing the record.
     *
     * @param  string|null  $deletedBy  User ID who is deleting (for audit trail)
     * @return bool
     *
     * @throws \Exception
     */
    public function deleteWithValidation(?string $deletedBy = null)
    {
        // Check if deletion is allowed
        if (method_exists($this, 'canDelete') && ! $this->canDelete()) {
            throw new \Exception('Deletion not allowed for this entity');
        }

        // Set deleted_by if the table has the column and deletedBy is provided (saved by the soft
        // delete). It asked "is deleted_by in $fillable?": 27 models whose table has it do not
        // list it, so their deletions recorded no one (TableColumns).
        if ($deletedBy && TableColumns::has($this, 'deleted_by')) {
            $this->setAttribute('deleted_by', $deletedBy);
        }

        return $this->delete(); // Uses SoftDeletes trait - sets deleted = true
    }

    /**
     * The record's partition_id: null when its table has no such column (see the class
     * docblock) or the value is not set. Code that works on any entity must treat null as "no
     * partition" — never as a match for a user's partition.
     */
    public function partitionIdOrNull(): ?string
    {
        $value = $this->getAttribute('partition_id');

        return is_string($value) ? $value : null;
    }

    /**
     * The record's created_by (its owner): null when its table has no such column (see the class
     * docblock) or the record has no creator. A null owner is no one: never compare it to a user
     * id that could be null or empty.
     */
    public function createdByOrNull(): ?string
    {
        $value = $this->getAttribute('created_by');

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Check if the current user has permission to perform an action.
     *
     * @param  string  $action
     * @param  string|null  $userId
     * @return bool
     */
    public function checkPermission($action, $userId = null)
    {
        if (method_exists($this, 'hasPermission')) {
            // a model's own hasPermission() answers a bool; anything else is not a grant
            return $this->hasPermission($action, $userId) === true;
        }

        return true; // Default to true if no permission method exists
    }
}
