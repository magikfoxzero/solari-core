<?php

namespace NewSolari\Core\Tests\Unit\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NewSolari\Core\Entity\Models\Entity;
use NewSolari\Core\Http\BaseController;
use NewSolari\Core\Http\Traits\MiniAppControllerTrait;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * MiniAppControllerTrait::updateWithPlugin() answered with `$item->fresh()->toArray()`. fresh() is
 * null when the row is gone by then (another request deleted it), so that was an Error — which
 * the trait's catch (\Exception) does not catch — and a 500. A record that is gone is a 404.
 */
class MiniAppUpdateVanishedItemTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_item_deleted_during_the_update_is_a_404(): void
    {
        $partition = IdentityPartition::create(['record_id' => 'vanish-partition', 'name' => 'Vanish']);
        $admin = IdentityUser::create([
            'record_id' => 'vanish-admin',
            'partition_id' => $partition->record_id,
            'username' => 'vanishadmin',
            'email' => 'vanishadmin@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $admin->setSystemUser(true);
        $entity = Entity::create(['partition_id' => $partition->record_id, 'name' => 'Short-lived']);

        $controller = new class extends BaseController
        {
            use MiniAppControllerTrait;

            public function update(Request $request, string $id): JsonResponse
            {
                $plugin = new class extends MiniAppBase
                {
                    protected $pluginId = 'vanish-mini-app';

                    protected $pluginName = 'Vanishes';

                    public function getDataModel(): string
                    {
                        return Entity::class;
                    }

                    public function getValidationRules(): array
                    {
                        return [];
                    }

                    /** The update "succeeds" while someone else deletes the row. */
                    public function updateThenVanish(Entity $item, array $data, mixed $user): bool
                    {
                        $item->forceDelete();

                        return true;
                    }
                };

                return $this->updateWithPlugin($request, $id, $plugin, 'updateThenVanish');
            }
        };

        $request = Request::create('/api/vanishes/'.$entity->record_id, 'PUT', ['name' => 'Renamed']);
        $request->attributes->set('authenticated_user', $admin);

        $response = $controller->update($request, $entity->record_id);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['value']);
    }
}
