<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Core\Plugin\MetaAppBase;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Plugin\PluginInterface;
use NewSolari\Core\Services\PluginRegistry;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * Found bringing core to PHPStan level 7 (argument.type on rules and ids):
 *  - MetaAppBase::validateContainerData() relaxed an update's rules with
 *    str_replace('required', 'sometimes'): 'required_with:x' became 'sometimes_with:x', a rule
 *    that does not exist (BadMethodCallException), and strpos() on a rule given as an array was
 *    a TypeError;
 *  - MetaAppBase::validateMetaEntityData() passed each referenced id to find(): a nested list
 *    made it a collection, which reached checkDataAccess(BaseEntity), a TypeError (the ids come
 *    from the request);
 *  - MiniAppBase::isFieldNullable() imploded a rule array, and a rule object without
 *    __toString (a closure rule) threw.
 */
class PluginRuleTypesTest extends TestCase
{
    use RefreshDatabase;

    private IdentityUser $admin;

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => 'rules-partition', 'name' => 'Rules']);
        $this->admin = IdentityUser::create([
            'record_id' => 'rules-admin',
            'partition_id' => 'rules-partition',
            'username' => 'rulesadmin',
            'email' => 'rulesadmin@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->admin->setSystemUser(true);
    }

    /** @param array<string, mixed> $rules */
    private function meta(array $rules): MetaAppBase
    {
        $meta = new class extends MetaAppBase
        {
            protected $pluginId = 'rules-meta';

            protected $miniAppDependencies = ['rules-mini'];

            /** @var array<string, mixed> */
            public array $rules = [];

            public function getIntegrationRoutes(): array { return []; }
            protected function initializeIntegrationLogic() {}
            public function getContainerModel(): string { return IdentityPartition::class; }
            public function getValidationRules(): array { return $this->rules; }
            public function getLinkableEntityTypes(): array { return []; }
            public function getTimelineDateFields(): array { return []; }
            public function getEntityVisualConfig(): array { return []; }

            /** @param array<string, mixed> $data */
            public function references(array $data, IdentityUser $user): void
            {
                $this->validateMetaEntityData($data, $user);
            }
        };
        $meta->rules = $rules;

        return $meta;
    }

    private function mini(): MiniAppBase
    {
        return new class extends MiniAppBase
        {
            protected $pluginId = 'rules-mini';

            public function getDataModel(): string
            {
                return IdentityPartition::class;
            }

            public function getValidationRules(): array
            {
                return ['notes' => ['nullable', static function (string $attribute, mixed $value, \Closure $fail): void {}]];
            }
        };
    }

    public function test_an_update_relaxes_only_the_standalone_required_rule(): void
    {
        $meta = $this->meta([
            'name' => 'required_with:title|string',
            'title' => ['required', 'string'],
            'code' => 'string|required',
        ]);

        $validated = $meta->validateContainerData(['title' => 'T', 'name' => 'N'], 'update', $this->admin);

        $this->assertSame('T', $validated['title']);
        $this->assertSame('N', $validated['name']);
    }

    public function test_a_nested_list_of_referenced_ids_is_refused_not_a_type_error(): void
    {
        $mini = $this->mini();
        $registry = new class($mini) extends PluginRegistry
        {
            public function __construct(private PluginInterface $mini) {}

            public function get(string $pluginId): ?PluginInterface
            {
                return $pluginId === 'rules-mini' ? $this->mini : null;
            }
        };
        $this->app->instance(PluginRegistry::class, $registry);
        $this->app->instance('plugin.manager', $registry);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('must be a list of ids');

        $this->meta([])->references(['rules-mini' => [['rules-partition']]], $this->admin);
    }

    public function test_a_rule_array_holding_a_closure_still_reads_nullable(): void
    {
        $validated = $this->mini()->validateData(['notes' => ''], 'create', $this->admin);

        $this->assertArrayHasKey('notes', $validated);
        $this->assertNull($validated['notes'], "'' of a nullable field is null");
    }
}
