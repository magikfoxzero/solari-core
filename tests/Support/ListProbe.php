<?php

namespace NewSolari\Core\Tests\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Plugin\MiniAppBase;

/**
 * A mini-app over a table of its own (list_probe_items), for MiniAppBase's list query and data
 * validation tests: ListProbePlugin (its rules, model and meta-app setting are what a test sets;
 * its search matches a name prefix; it reaches the protected helpers a plugin uses), ListProbeItem
 * (is_public cast to boolean, `secret` hidden) and ListProbeLooseItem (the same rows, no cast).
 *
 * Not autoloaded (the core package's tests are not in webos's autoload-dev): require_once it.
 */
final class ListProbe
{
    public const TABLE = 'list_probe_items';

    public static function createTable(): void
    {
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->string('record_id', 36)->primary();
            $table->string('partition_id', 36)->nullable();
            $table->string('name')->nullable();
            $table->string('tagline')->nullable();
            $table->boolean('is_public')->default(false);
            $table->string('secret')->nullable();
            $table->string('parent_id', 36)->nullable();
            $table->string('created_by', 36)->nullable();
            $table->string('updated_by', 36)->nullable();
            $table->boolean('deleted')->default(false);
            $table->string('deleted_by', 36)->nullable();
            $table->string('source_plugin', 64)->nullable();
            $table->string('source_record_id', 36)->nullable();
            $table->timestamps();
        });
    }
}

class ListProbeItem extends BaseEntity
{
    protected $table = 'list_probe_items';

    protected $fillable = ['record_id', 'partition_id', 'name', 'tagline', 'is_public', 'secret', 'parent_id', 'created_by', 'updated_by', 'source_plugin', 'source_record_id'];

    protected $hidden = ['secret'];

    protected $casts = ['is_public' => 'boolean'];
}

/** The same rows, is_public read as the database returns it (no boolean cast). */
class ListProbeLooseItem extends BaseEntity
{
    protected $table = 'list_probe_items';

    protected $casts = [];
}

/** @extends MiniAppBase<ListProbeItem> */
class ListProbePlugin extends MiniAppBase
{
    protected $pluginId = 'list-probe-mini-app';

    protected $pluginName = 'List probes';

    /** @var array<string, mixed> */
    public array $rules = [
        'record_id' => 'sometimes|string|max:36',
        'partition_id' => 'sometimes|string|max:36',
        'name' => 'required|string|max:50',
        'tagline' => 'nullable|string|max:50',
        'is_public' => 'boolean',
        'parent_id' => 'nullable|string|exists:list_probe_items,record_id',
        'created_by' => 'sometimes|string|max:36',
        'updated_by' => 'nullable|string|max:36',
        'deleted_by' => 'nullable|string|max:36',
        'created_at' => 'nullable|date',
    ];

    /** what getPartitionExcludeMetaAppSetting() answers (the partition's "hide meta-app records") */
    public bool $excludeMetaAppSetting = false;

    public static function make(): self
    {
        return new self;
    }

    public function getDataModel(): string
    {
        return ListProbeItem::class;
    }

    public function getValidationRules(): array
    {
        return $this->rules;
    }

    protected function getPartitionExcludeMetaAppSetting(string $partitionId): bool
    {
        return $this->excludeMetaAppSetting;
    }

    protected function applySearchFilter($query, string $searchTerm): void
    {
        $query->where('list_probe_items.name', 'like', $searchTerm.'%');
    }

    public function likePattern(string $searchTerm): string
    {
        return $this->escapeLikePattern($searchTerm);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public function rulesScopedTo(array $rules, ?string $partitionId): array
    {
        return $this->scopeExistsRulesToPartition($rules, $partitionId);
    }

    /**
     * A plugin's own list query that joins a table, then applies the visibility scope (as a plugin
     * that overrides getDataQuery() must: broadcast-messages, private-messages).
     *
     * @return Builder<ListProbeItem>
     */
    public function joinedListQuery(IdentityUserContract $user, string $partitionId): Builder
    {
        $query = ListProbeItem::query()->select('list_probe_items.*')
            ->join('list_probe_items as twin', 'twin.record_id', '=', 'list_probe_items.record_id')
            ->where('list_probe_items.partition_id', $partitionId);
        $this->applyVisibilityScope($query, $user, $partitionId);

        return $query;
    }
}
