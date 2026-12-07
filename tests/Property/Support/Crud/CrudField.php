<?php

namespace NewSolari\Core\Tests\Property\Support\Crud;

/**
 * One field of a mini-app record, as the generic CRUD harness sees it: its kind, the documented
 * rule for each value (what is accepted, what it is stored as, what null does), whether search
 * looks at it, and how a stored value is compared.
 *
 * A module's field spec (its CrudSpec) is written by hand from the module's documented rules (the
 * route's FormRequest or the plugin's getValidationRules(), the migration's column, what the
 * plugin's create method stores). The harness never calls the module's code to decide what a value
 * should become: each generated value carries its expected outcome from construction (a string of
 * 256 characters is too long for max:255 because it was built that way).
 *
 * Inputs pass Laravel's TrimStrings and ConvertEmptyStringsToNull before validation (the services'
 * default global middleware) and core's SecurityMiddleware (PlainTextSanitizer on plain text,
 * HTMLPurifier on the rich-text names): the generator uses text both leave unchanged except for
 * the trim (no '<', '>', '&', '"', control characters), so the expected stored value is the trimmed
 * input and a blank string is null. Sanitization itself has its own properties (README).
 */
final class CrudField
{
    public const STRING = 'string';   // single-line text with a maximum length (characters)

    public const TEXT = 'text';       // plain text, no length rule (a TEXT / LONGTEXT column)

    public const RICH = 'rich';       // a rich-text field (SecurityMiddleware's HTMLPurifier path)

    public const ENUM = 'enum';       // one of $values, compared exactly

    public const BOOL = 'bool';       // Laravel's boolean rule: true, false, 0, 1, '0', '1'

    public const INT = 'int';         // Laravel's integer rule, between $min and $max

    public const DECIMAL = 'decimal'; // Laravel's numeric rule, between $min and $max, $scale decimals stored

    public const DATE = 'date';       // a calendar date (Y-m-d)

    public const EMAIL = 'email';

    public const URL = 'url';

    public const COLOR = 'color';     // #rgb, #rrggbb or #rrggbbaa

    public const TIME = 'time';       // H:i:s

    /** What null (or a blank string, which ConvertEmptyStringsToNull makes null) does. */
    public const NULL_STORES = 'stores';   // accepted, stored as null (an update clears the field)

    public const NULL_DEFAULT = 'default'; // accepted, the field's default is stored

    public const NULL_REFUSED = 'refused'; // a 422

    public const NULL_KEEPS = 'keeps';     // accepted, the stored value is kept (update only)

    public bool $requiredOnCreate = false;

    public string $nullOnCreate = self::NULL_STORES;

    public string $nullOnUpdate = self::NULL_STORES;

    /** Stored when a create leaves the field out (and by NULL_DEFAULT). */
    public mixed $default = null;

    public bool $searchable = false;

    public bool $creatable = true;

    public bool $updatable = true;

    /** Unique among the partition's records, deleted ones included (a unique index with partition_id). */
    public bool $uniqueInPartition = false;

    /** Offered as a list filter (`?name=value`, compared exactly; a bool column as a boolean). */
    public bool $listFilter = false;

    /**
     * BOOL list filter: a value that is no boolean is a 422, the list's own rule (support feedback's
     * ?is_starred=, the owner's answer during wave 5), not core's column rule's (it matches nothing).
     */
    public bool $nonBooleanRefused = false;

    /** STRING: maximum characters. INT / DECIMAL: maximum value. */
    public int|float|null $max = null;

    /** INT / DECIMAL: minimum value. */
    public int|float|null $min = null;

    /** ENUM values. @var list<string> */
    public array $values = [];

    /** DECIMAL: decimals the column stores. */
    public int $scale = 2;

    /** STRING / TEXT values only from words that compare alike on every collation (unique fields). */
    public bool $asciiOnly = false;

    /** Hidden from the JSON ($hidden): compared in the table only; a list filter on it is ignored. */
    public bool $hidden = false;

    /** The response's key of this name means something else (compared in the table only). */
    public bool $tableOnly = false;

    /** TIME: 'H:i' is accepted too (stored as H:i:00; SQLite keeps the text as sent). */
    public bool $shortTime = false;

    /**
     * Why arrays and objects are not generated for this field ('' : they are): a pinned, reported
     * defect that would fail every run until its owner fixes it.
     */
    public string $noNonScalar = '';

    /**
     * Why null (and a blank) is not generated for this field ('' : it is): a pinned, reported
     * defect (a NOT NULL column whose null is a 500) that would fail every run until its owner
     * fixes it; its own failing test names it (CRUD-2).
     */
    public string $noNull = '';

    /**
     * Why values longer than this are not generated as valid ones (null: none): a pinned, reported
     * disagreement of the rule layers (the request takes more than the model's validations), with
     * its own failing test. Over-limit values are still generated as refusals of the larger rule.
     */
    public ?int $pinnedMax = null;

    /**
     * Why a value over the maximum is not generated ('' : it is): a pinned, reported column overflow
     * (no length rule, so the database's error, a 500 on MySQL), with its own failing test.
     */
    public string $noOverMax = '';

    /**
     * A value the server assigns on create when the request leaves the field out or sends null (an
     * invoice number): fn (mixed $value, CrudReference $m, string $partition): ?string, why the
     * assigned value is wrong (null: acceptable). The model takes the value the create answers
     * with, after this check (a generated value is not predicted, only judged).
     */
    public ?\Closure $assigned = null;

    /** Why the field's spec is what it is, when the rule and the column disagree (printed on failures). */
    public string $note = '';

    private function __construct(public readonly string $name, public readonly string $kind)
    {
    }

    public static function string(string $name, int $max): self
    {
        $f = new self($name, self::STRING);
        $f->max = $max;

        return $f;
    }

    public static function text(string $name): self
    {
        return new self($name, self::TEXT);
    }

    public static function rich(string $name): self
    {
        return new self($name, self::RICH);
    }

    /** @param list<string> $values */
    public static function enum(string $name, array $values): self
    {
        $f = new self($name, self::ENUM);
        $f->values = $values;

        return $f;
    }

    /** A boolean field: not nullable (the rule is `boolean`, a null is refused), default false. */
    public static function bool(string $name): self
    {
        $f = new self($name, self::BOOL);
        $f->nullOnCreate = self::NULL_REFUSED;
        $f->nullOnUpdate = self::NULL_REFUSED;
        $f->default = false;

        return $f;
    }

    public static function int(string $name, int $min, int $max): self
    {
        $f = new self($name, self::INT);
        $f->min = $min;
        $f->max = $max;

        return $f;
    }

    public static function decimal(string $name, float $min, float $max, int $scale = 2): self
    {
        $f = new self($name, self::DECIMAL);
        $f->min = $min;
        $f->max = $max;
        $f->scale = $scale;

        return $f;
    }

    public static function date(string $name): self
    {
        return new self($name, self::DATE);
    }

    public static function email(string $name, int $max = 255): self
    {
        $f = new self($name, self::EMAIL);
        $f->max = $max;

        return $f;
    }

    public static function url(string $name, int $max = 255): self
    {
        $f = new self($name, self::URL);
        $f->max = $max;

        return $f;
    }

    public static function color(string $name): self
    {
        return new self($name, self::COLOR);
    }

    public static function time(string $name): self
    {
        return new self($name, self::TIME);
    }

    public function hidden(): self
    {
        $this->hidden = true;

        return $this;
    }

    public function tableOnly(string $why): self
    {
        $this->tableOnly = true;
        $this->note = $why;

        return $this;
    }

    public function shortTime(): self
    {
        $this->shortTime = true;

        return $this;
    }

    public function noNonScalar(string $why): self
    {
        $this->noNonScalar = $why;

        return $this;
    }

    public function noNull(string $why): self
    {
        $this->noNull = $why;

        return $this;
    }

    public function noOverMax(string $why): self
    {
        $this->noOverMax = $why;

        return $this;
    }

    /** Assigned by the server on create when absent or null ($assigned). */
    public function assignedBy(\Closure $judge): self
    {
        $this->assigned = $judge;

        return $this;
    }

    /** A STRING whose valid values stay within $max characters (a pinned rule-layer disagreement, $why). */
    public function pinMax(int $max, string $why): self
    {
        $this->pinnedMax = $max;
        $this->note = $why;

        return $this;
    }

    /** Required on create; null refused on create and update. */
    public function required(): self
    {
        $this->requiredOnCreate = true;
        $this->nullOnCreate = self::NULL_REFUSED;
        $this->nullOnUpdate = self::NULL_REFUSED;

        return $this;
    }

    public function default(mixed $value): self
    {
        $this->default = $value;

        return $this;
    }

    public function nullOn(string $create, string $update): self
    {
        $this->nullOnCreate = $create;
        $this->nullOnUpdate = $update;

        return $this;
    }

    public function searchable(): self
    {
        $this->searchable = true;

        return $this;
    }

    /**
     * Set by the server only (a counter, a system flag): never generated; a body that names it is
     * ignored, so the stored value stays the default (see CrudSpec::$extraInjections).
     */
    public function readOnly(): self
    {
        $this->creatable = false;
        $this->updatable = false;

        return $this;
    }

    /** Taken by the create route only (the update route's rules leave it out: ignored there). */
    public function createOnly(): self
    {
        $this->updatable = false;

        return $this;
    }

    public function uniqueInPartition(): self
    {
        $this->uniqueInPartition = true;
        $this->asciiOnly = true;

        return $this;
    }

    public function filter(): self
    {
        $this->listFilter = true;

        return $this;
    }

    /** A list filter whose value, when it is no boolean, is refused (422): $nonBooleanRefused. */
    public function nonBooleanRefused(): self
    {
        $this->listFilter = true;
        $this->nonBooleanRefused = true;

        return $this;
    }

    public function asciiOnly(): self
    {
        $this->asciiOnly = true;

        return $this;
    }

    public function note(string $note): self
    {
        $this->note = $note;

        return $this;
    }

    // ---------------------------------------------------------------- generation

    /**
     * Words values are made of. ASCII words compare alike under SQLite's LIKE and MySQL's
     * utf8mb4 *_ci collations once lowercased; the others (CJK, Greek, an emoji) are stored and
     * read back, and no ASCII search term can match them under either. No accented Latin letter
     * (MySQL folds 'é' to 'e', SQLite does not).
     */
    public const WORDS = [
        'alpha', 'Bravo', 'charlie', 'DELTA', 'echo', 'Foxtrot', 'golf', 'hotel', 'India', 'juliet',
        'kilo', 'lima', 'mike', 'Oscar', 'papa', 'quebec', 'romeo', 'sierra', 'tango', 'x-ray',
        'fifty%', 'under_score', 'back\\slash', "O'Brien", 'a.b', '42', '日本語', 'Ωμέγα', '😀',
    ];

    /** ASCII words without LIKE metacharacters (unique fields: they compare alike on every collation). */
    public const PLAIN_WORDS = [
        'alpha', 'Bravo', 'charlie', 'DELTA', 'echo', 'Foxtrot', 'golf', 'hotel', 'India', 'juliet',
        'kilo', 'lima', 'mike', 'Oscar', 'papa', 'quebec', 'romeo', 'sierra', 'tango',
    ];

    /**
     * A value for this field: [json value, outcome]. Outcome: ['ok', stored value] (accepted, stored
     * as that), ['null'] (null after the input middleware: the field's null rule decides), or
     * ['bad', reason] (refused, 422).
     *
     * Updates send null more often (a clear is the update's own case).
     *
     * @return array{0: mixed, 1: array{0: string, 1?: mixed}}
     */
    public function generate(CrudRandom $r, string $op = 'create'): array
    {
        $roll = $r->int(0, 99);
        $nulls = $op === 'update' ? 20 : 8;
        if ($roll < $nulls) {
            $null = $r->pick([[null, ['null']], [null, ['null']], ['', ['null']], ["  \t ", ['null']]]);

            return $this->noNull === '' ? $null : $this->valid($r); // (pinned: CrudField::$noNull)
        }
        if ($roll < $nulls + 10) {
            return $this->invalid($r);
        }

        return $this->valid($r, $roll < $nulls + 20);
    }

    /**
     * An accepted value; $edge: one at a boundary (the maximum length or value, padding).
     *
     * @return array{0: mixed, 1: array{0: string, 1: mixed}}
     */
    public function valid(CrudRandom $r, bool $edge = false): array
    {
        switch ($this->kind) {
            case self::STRING:
                $max = (int) ($this->pinnedMax ?? $this->max);
                if ($edge) {
                    // exactly the maximum, counted in characters (multi-byte ones too)
                    $unit = $this->asciiOnly ? 'k' : $r->pick(['k', 'Ω', '語']);
                    $value = str_repeat($unit, $max);

                    return [$value, ['ok', $value]];
                }
                $value = $this->words($r, $r->int(1, 3), $max);

                return $r->chance(0.2) ? [" {$value}\t", ['ok', $value]] : [$value, ['ok', $value]];

            case self::TEXT:
            case self::RICH:
                $value = $edge ? $this->longText($r) : $this->words($r, $r->int(1, 6), 2000, true);

                return $r->chance(0.2) ? ["\n {$value}  ", ['ok', $value]] : [$value, ['ok', $value]];

            case self::ENUM:
                $value = $r->pick($this->values);

                return $edge ? [" {$value} ", ['ok', $value]] : [$value, ['ok', $value]];

            case self::BOOL:
                return $r->pick([[true, ['ok', true]], [false, ['ok', false]], [1, ['ok', true]], [0, ['ok', false]],
                    ['1', ['ok', true]], ['0', ['ok', false]]]);

            case self::INT:
                $min = (int) $this->min;
                $max = (int) $this->max;
                $value = $edge ? $r->pick([$min, $max]) : $r->int($min, min($max, $min + 1000));

                return $r->chance(0.25) ? [(string) $value, ['ok', $value]] : [$value, ['ok', $value]];

            case self::DECIMAL:
                $factor = 10 ** $this->scale;
                $lo = (int) ceil((float) $this->min * $factor);
                $hi = (int) floor((float) $this->max * $factor);
                // half small values (around 0, or the minimum), half anywhere in the range
                $small = max($lo, min($hi, 0));
                $cents = $edge ? $r->pick([$lo, $hi])
                    : ($r->chance(0.5) ? $r->int($small, min($hi, $small + 100000 * $factor)) : $r->int($lo, $hi));
                $value = $cents / $factor;
                $text = number_format($value, $this->scale, '.', '');

                return $r->chance(0.3) ? [$text, ['ok', round($value, $this->scale)]] : [$value, ['ok', round($value, $this->scale)]];

            case self::DATE:
                $value = sprintf('%04d-%02d-%02d', $r->int(1900, 2099), $r->int(1, 12), $r->int(1, 28));

                return [$value, ['ok', $value]];

            case self::EMAIL:
                $value = $r->pick(['ada@example.com', 'first.last+tag@sub.example.org', 'x@example.co.uk', 'o_brien@example.net']);

                return [$value, ['ok', $value]];

            case self::URL:
                $value = $edge ? self::longUrl((int) $this->max)
                    : $r->pick(['https://example.com', 'http://example.org/path?q=1&r=2', 'https://sub.example.net/a/b#frag', 'https://example.com:8443/x']);

                return [$value, ['ok', $value]];

            case self::COLOR:
                $value = $r->pick(['#fff', '#A1B2C3', '#11223344', '#000000']);

                return [$value, ['ok', $value]];

            case self::TIME:
                $value = $edge ? $r->pick(['00:00:00', '23:59:59']) : sprintf('%02d:%02d:%02d', $r->int(0, 23), $r->int(0, 59), $r->int(0, 59));
                if ($this->shortTime && $r->chance(0.3)) {
                    return [substr($value, 0, 5), ['ok', substr($value, 0, 5).':00']];
                }

                return [$value, ['ok', $value]];
        }

        throw new \LogicException("unknown kind {$this->kind}");
    }

    /**
     * A refused value (422).
     *
     * @return array{0: mixed, 1: array{0: string, 1: string}}
     */
    public function invalid(CrudRandom $r): array
    {
        $common = [[['an', 'array'], 'an array'], [['k' => 'v'], 'an object']];
        $choices = match ($this->kind) {
            self::STRING => [
                [str_repeat($this->asciiOnly ? 'k' : $r->pick(['k', 'Ω']), (int) $this->max + 1), 'one character over max:'.$this->max],
                [12345, 'a number'], [true, 'a boolean'],
            ],
            self::TEXT, self::RICH => [[12345, 'a number'], [false, 'a boolean']],
            self::ENUM => [
                ['not-a-'.$this->name, 'no listed value'], [self::otherCase($this->values[0]), 'another case'],
                [$this->values[0].'s', 'a near miss'], [7, 'a number'],
            ],
            self::BOOL => [['true', "the text 'true'"], ['yes', "the text 'yes'"], [2, 'the number 2'], ['maybe', 'text']],
            self::INT => [
                [(int) $this->min - 1, 'below min:'.$this->min], [(int) $this->max + 1, 'above the maximum '.$this->max],
                [2.5, 'a fraction'], ['abc', 'text'], ['4.5', 'a fraction as text'],
            ],
            self::DECIMAL => [
                [(float) $this->min - 1, 'below min:'.$this->min], [(float) $this->max * 10 + 1, 'above the maximum '.$this->max],
                ['abc', 'text'], ['1,5', 'a decimal comma'],
            ],
            self::DATE => [['2026-02-30', 'no such day'], ['2026-13-01', 'no such month'], ['not a date', 'text'], [true, 'a boolean']],
            self::EMAIL => [['not-an-email', 'no @'], ['a@', 'no domain'], ['@example.com', 'no local part'], ['a b@example.com', 'a space']],
            self::URL => [['not a url', 'text'], ['example.com', 'no scheme'], ['http//example.com', 'no colon'],
                [self::longUrl((int) $this->max + 1), 'one character over max:'.$this->max]],
            self::COLOR => [['red', 'a colour name'], ['#ggg', 'not hex'], ['#12345', 'five digits'], ['fff', 'no #']],
            self::TIME => [['25:00:00', 'no such hour'], ['12:60:00', 'no such minute'], ['noon', 'text'],
                ...($this->shortTime ? [['12:00:5', 'a partial second']] : [['12:00', 'no seconds']])],
        };
        // a length limit is the refusal most often missed (a rule shorter than the column, or none):
        // over-max values are half of a string's or URL's invalid ones
        if (in_array($this->kind, [self::STRING, self::URL], true) && $r->chance(0.5) && $this->noOverMax === '') {
            return [$choices[$this->kind === self::URL ? 3 : 0][0], ['bad', $choices[$this->kind === self::URL ? 3 : 0][1]]];
        }
        if ($this->noOverMax !== '') { // (pinned: CrudField::$noOverMax) the other refusals only
            $choices = array_values(array_filter($choices, fn (array $c) => ! str_contains($c[1], 'over max') && ! str_contains($c[1], 'above the maximum')));
        }
        [$value, $reason] = $r->pick([...$choices, ...($this->noNonScalar === '' ? $common : [])]);

        return [$value, ['bad', $reason]];
    }

    /** A valid URL of exactly $length characters (a long path). */
    private static function longUrl(int $length): string
    {
        $base = 'https://example.com/';

        return $base.str_repeat('a', max(1, $length - strlen($base)));
    }

    /** The value in another letter case ('draft' -> 'Draft', 'New' -> 'NEW'). */
    private static function otherCase(string $value): string
    {
        $other = ucfirst($value);

        return $other !== $value ? $other : strtoupper($value).(strtoupper($value) === $value ? 'x' : '');
    }

    /** Words joined by spaces (text kinds sometimes by a newline), at most $max characters. */
    private function words(CrudRandom $r, int $count, int $max, bool $multiline = false): string
    {
        $pool = $this->asciiOnly ? self::PLAIN_WORDS : self::WORDS;
        $parts = [];
        for ($i = 0; $i < $count; $i++) {
            $parts[] = $r->pick($pool);
        }
        $out = '';
        foreach ($parts as $i => $word) {
            $sep = $i === 0 ? '' : ($multiline && $r->chance(0.2) ? "\n" : ' ');
            if (mb_strlen($out.$sep.$word) > $max) {
                break;
            }
            $out .= $sep.$word;
        }

        return $out === '' ? mb_substr($parts[0], 0, max(1, $max)) : $out;
    }

    /** A long text (300 to 3000 characters; at most $pinnedMax). */
    private function longText(CrudRandom $r): string
    {
        $target = min($r->int(300, 3000), $this->pinnedMax ?? PHP_INT_MAX);
        $out = $r->pick(self::PLAIN_WORDS);
        while (mb_strlen($out) < $target) {
            $out .= ($r->chance(0.1) ? "\n" : ' ').$r->pick(self::WORDS);
        }

        // within a pinned maximum (the last word may run past it; no blank left at the end to trim)
        return $this->pinnedMax === null ? $out : rtrim(mb_substr($out, 0, $target));
    }

    // ---------------------------------------------------------------- comparison

    /** Whether a value read back (JSON or the raw column) is the expected stored value. */
    public function same(mixed $expected, mixed $actual): bool
    {
        if ($expected === null) {
            return $actual === null;
        }
        if ($actual === null) {
            return false;
        }

        return match ($this->kind) {
            self::BOOL => in_array($actual, [true, false, 0, 1, '0', '1'], true) && (bool) $actual === $expected,
            self::INT => is_numeric($actual) && (float) $actual == $expected && (int) $actual === $expected,
            self::DECIMAL => is_numeric($actual) && abs((float) $actual - (float) $expected) < 0.5 / (10 ** $this->scale),
            self::DATE => is_string($actual) && substr($actual, 0, 10) === $expected,
            self::TIME => is_string($actual) && (strlen($actual) === 5 ? $actual.':00' : substr($actual, -8)) === $expected,
            default => is_string($actual) && $actual === $expected,
        };
    }

    /** The text a search compares (null: none), as the column holds it. */
    public function searchText(mixed $stored): ?string
    {
        if ($stored === null) {
            return null;
        }

        return match ($this->kind) {
            self::BOOL => $stored ? '1' : '0',
            self::INT => (string) $stored,
            self::DECIMAL => number_format((float) $stored, $this->scale, '.', ''),
            default => (string) $stored,
        };
    }
}
