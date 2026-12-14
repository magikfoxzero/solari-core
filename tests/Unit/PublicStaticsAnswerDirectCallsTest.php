<?php

namespace NewSolari\Core\Tests\Unit;

require_once __DIR__.'/../Support/ContractUser.php';

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Mockery\MockInterface;
use NewSolari\Core\Contracts\PartitionAppServiceContract;
use NewSolari\Core\Deletion\DeletedType;
use NewSolari\Core\Deletion\RecentlyDeleted;
use NewSolari\Core\Entity\Traits\HasHierarchy;
use NewSolari\Core\Entity\Traits\Shareable;
use NewSolari\Core\Tests\Support\ContractUser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Core's public statics answer a caller outside their class (MUT-8 "Static visibility", 2026-12-12): each row
 * calls one from this test, as a caller elsewhere would, and checks the answer. Made protected,
 * RecentlyDeleted's (a final class without __call or __callStatic) raise Error; a model trait's boot method,
 * called on a model, goes Model::__call() to the query builder, which has no such method
 * (BadMethodCallException). Called on the class instead, Model::__callStatic() would still reach a protected
 * one, so the boot rows call it on a model. A public static that no test calls from outside gets its row here.
 */
class PublicStaticsAnswerDirectCallsTest extends TestCase
{
    /** @return array<string, array{0: string, 1: mixed}> */
    public static function directCalls(): array
    {
        return [
            'RecentlyDeleted::administers(): the admin of the partition' => ['administersCalledFromOutside', true],
            'RecentlyDeleted::opensTo(): not while the partition has the app off' => ['opensToCalledFromOutside', false],
            'RecentlyDeleted::query(): the deleted records of the partition' => ['queryCalledFromOutside', [true, 'p-a']],
            'HasHierarchy::bootHasHierarchy(), on a model: its saving listener' => ['bootHasHierarchyCalledOnAModel', 1],
            'Shareable::bootShareable(), on a model: its deleting listener' => ['bootShareableCalledOnAModel', 1],
        ];
    }

    #[DataProvider('directCalls')]
    public function test_a_public_static_answers_a_caller_outside_its_class(string $call, mixed $expected): void
    {
        $this->assertSame($expected, $this->{$call}());
    }

    private function administersCalledFromOutside(): bool
    {
        return RecentlyDeleted::administers(new ContractUser('u-1', 'p-a', adminOf: ['p-a']), 'p-a');
    }

    private function opensToCalledFromOutside(): bool
    {
        $type = $this->notesType();
        $this->mock(PartitionAppServiceContract::class, function (MockInterface $apps) use ($type): void {
            $apps->shouldReceive('isEnabled')->once()->with('p-a', $type->plugin->getId())->andReturn(false);
        });

        return RecentlyDeleted::opensTo($type, new ContractUser('u-1', 'p-a', system: true), 'p-a');
    }

    /** @return list<mixed> the first two bindings: deleted = true, partition_id = 'p-a' */
    private function queryCalledFromOutside(): array
    {
        $query = RecentlyDeleted::query($this->notesType(), new ContractUser('u-1', 'p-a', adminOf: ['p-a']), 'p-a');

        return array_slice($query->getBindings(), 0, 2);
    }

    /** How many saving listeners one more call of the boot method adds (the model has booted already). */
    private function bootHasHierarchyCalledOnAModel(): int
    {
        $probe = new DirectCallHierarchyProbe;
        $event = 'eloquent.saving: '.DirectCallHierarchyProbe::class;
        $before = count(Event::getListeners($event));
        $probe->bootHasHierarchy();

        return count(Event::getListeners($event)) - $before;
    }

    /** How many deleting listeners one more call of the boot method adds (the model has booted already). */
    private function bootShareableCalledOnAModel(): int
    {
        $probe = new DirectCallShareProbe;
        $event = 'eloquent.deleting: '.DirectCallShareProbe::class;
        $before = count(Event::getListeners($event));
        $probe->bootShareable();

        return count(Event::getListeners($event)) - $before;
    }

    private function notesType(): DeletedType
    {
        $type = RecentlyDeleted::types()['notes'] ?? null;
        $this->assertNotNull($type, 'notes is a listed type core serves');

        return $type;
    }
}

/** A model with HasHierarchy, never saved: the boot method's direct call. */
final class DirectCallHierarchyProbe extends Model
{
    use HasHierarchy;

    protected $table = 'direct_call_hierarchy_probes';

    protected function getParentColumn(): string
    {
        return 'parent_id';
    }
}

/** A model with Shareable, never deleted: the boot method's direct call. */
final class DirectCallShareProbe extends Model
{
    use Shareable;

    protected $table = 'direct_call_share_probes';
}
