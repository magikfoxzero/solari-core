<?php

namespace NewSolari\Core\Tests\Unit\Http;

require_once __DIR__.'/../../Support/RefreshDatabaseWithProbeTables.php';

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Http\BaseController;
use NewSolari\Core\Http\Traits\MiniAppControllerTrait;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Tests\Support\RefreshDatabaseWithProbeTables;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

/**
 * A user who may edit a record but does not own it (a share with edit access) and changes its
 * is_public got a 500 from every mini-app: MiniAppBase::validateData() refused with a plain
 * \Exception('Permission denied: only the owner ...'), which MiniAppControllerTrait's
 * catch (\Exception) turned into 'Failed to update item', 500. A refusal is a 403. The same
 * catch also turned getAuthenticatedUser()'s HttpException(401) into a 500.
 */
class MiniAppPrivacyChangeDeniedTest extends TestCase
{
    use RefreshDatabaseWithProbeTables;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $editor;

    protected function probeTables(): array
    {
        return ['privacy_probe_items' => function (Blueprint $table) {
            $table->string('record_id')->primary();
            $table->string('partition_id');
            $table->string('name');
            $table->boolean('is_public')->default(false);
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->boolean('deleted')->default(false);
            $table->string('deleted_by')->nullable();
            $table->timestamps();
        }];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'privacy-partition', 'name' => 'Privacy']);
        $this->owner = $this->user('privacy-owner');
        $this->editor = $this->user('privacy-editor');
    }

    public function test_an_editor_who_is_not_the_owner_changing_privacy_is_a_403(): void
    {
        $item = PrivacyProbeItem::create([
            'partition_id' => $this->partition->record_id,
            'name' => 'Owned',
            'is_public' => false,
            'created_by' => $this->owner->record_id,
        ]);

        $response = $this->update($this->editor, $item->record_id, ['is_public' => true]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['value']);
        $this->assertSame('Permission denied: only the owner or an administrator can change privacy settings', $response->getData(true)['result']);
        $this->assertFalse((bool) $item->fresh()?->is_public, 'the record stays private');
    }

    public function test_the_editor_may_still_change_other_fields(): void
    {
        $item = PrivacyProbeItem::create([
            'partition_id' => $this->partition->record_id,
            'name' => 'Owned',
            'is_public' => false,
            'created_by' => $this->owner->record_id,
        ]);

        $response = $this->update($this->editor, $item->record_id, ['name' => 'Renamed']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Renamed', $item->fresh()?->name);
    }

    public function test_a_request_without_an_authenticated_user_is_a_401(): void
    {
        $item = PrivacyProbeItem::create([
            'partition_id' => $this->partition->record_id,
            'name' => 'Owned',
            'created_by' => $this->owner->record_id,
        ]);

        $response = $this->update(null, $item->record_id, ['name' => 'Renamed']);

        $this->assertSame(401, $response->getStatusCode());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function update(?IdentityUser $user, string $id, array $data): JsonResponse
    {
        $controller = new class extends BaseController
        {
            use MiniAppControllerTrait;

            public function update(Request $request, string $id): JsonResponse
            {
                $plugin = new class extends MiniAppBase
                {
                    protected $pluginId = 'privacy-probe-mini-app';

                    protected $pluginName = 'Privacy probes';

                    public function getDataModel(): string
                    {
                        return PrivacyProbeItem::class;
                    }

                    public function getValidationRules(): array
                    {
                        return ['name' => 'sometimes|string|max:255', 'is_public' => 'boolean'];
                    }

                    /** Edit access without ownership, as a share with 'edit' permission grants. */
                    public function checkDataAccess(BaseEntity $entity, IdentityUserContract $user, string $action = 'read'): bool
                    {
                        return true;
                    }
                };

                return $this->updateWithPlugin($request, $id, $plugin, 'updateDataItem');
            }
        };

        $request = Request::create('/api/privacy-probes/'.$id, 'PUT', $data);
        if ($user !== null) {
            $request->attributes->set('authenticated_user', $user);
        }

        try {
            return $controller->update($request, $id);
        } catch (HttpExceptionInterface $e) {
            // the trait rethrows a refusal (ERRMSG, 2026-12-01; it echoed the exception's message
            // itself): the exception handler renders it, as the client receives it
            $response = $this->app->make(ExceptionHandler::class)->render($request, $e);
            $this->assertInstanceOf(JsonResponse::class, $response);

            return $response;
        }
    }

    private function user(string $id): IdentityUser
    {
        return IdentityUser::create([
            'record_id' => $id,
            'partition_id' => $this->partition->record_id,
            'username' => str_replace('-', '', $id),
            'email' => $id.'@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
    }
}

class PrivacyProbeItem extends BaseEntity
{
    protected $table = 'privacy_probe_items';

    protected $fillable = ['record_id', 'partition_id', 'name', 'is_public', 'created_by', 'updated_by'];

    protected $casts = ['is_public' => 'boolean'];
}
