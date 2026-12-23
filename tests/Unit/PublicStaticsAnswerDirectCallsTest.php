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
use NewSolari\Core\Entity\Traits\SoftDeletes;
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
            // core's SoftDeletes, a mutation target since 2026-12-19 (lane D8C-D-TAIL)
            'SoftDeletes::bootSoftDeletes(), on a model: its notDeleted scope' => ['bootSoftDeletesCalledOnAModel', true],
            'SoftDeletes::restoring(), on a model: its listener' => ['restoringCalledOnAModel', 1],
            'SoftDeletes::restored(), on a model: its listener' => ['restoredCalledOnAModel', 1],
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

    /** Whether one more call of the boot method put a new notDeleted scope in place (the model has booted already). */
    private function bootSoftDeletesCalledOnAModel(): bool
    {
        $probe = new DirectCallSoftDeleteProbe;
        $before = DirectCallSoftDeleteProbe::getGlobalScope('notDeleted');
        $probe->bootSoftDeletes();
        $after = DirectCallSoftDeleteProbe::getGlobalScope('notDeleted');

        return $before !== null && $after !== null && $after !== $before;
    }

    /** How many restoring listeners registering one through a model adds. */
    private function restoringCalledOnAModel(): int
    {
        $probe = new DirectCallSoftDeleteProbe;
        $event = 'eloquent.restoring: '.DirectCallSoftDeleteProbe::class;
        $before = count(Event::getListeners($event));
        $probe->restoring(static function (): void {});

        return count(Event::getListeners($event)) - $before;
    }

    /** How many restored listeners registering one through a model adds. */
    private function restoredCalledOnAModel(): int
    {
        $probe = new DirectCallSoftDeleteProbe;
        $event = 'eloquent.restored: '.DirectCallSoftDeleteProbe::class;
        $before = count(Event::getListeners($event));
        $probe->restored(static function (): void {});

        return count(Event::getListeners($event)) - $before;
    }

    /** A long title is cut between two of a reader's characters (GraphemeText), here before a thumb whose skin tone does not fit. */
    #[Test]
    public function test_a_deleted_records_long_title_is_not_cut_inside_a_character(): void
    {
        $record = new class extends \NewSolari\Core\Entity\BaseEntity {};
        $record->setRawAttributes(['title' => str_repeat('a', 199)."\u{1F44D}\u{1F3FD} b"]);

        $this->assertSame(str_repeat('a', 199), $this->notesType()->titleOf($record));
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

/** A model with SoftDeletes, never saved: the boot method's and the event registrars' direct calls. */
final class DirectCallSoftDeleteProbe extends Model
{
    use SoftDeletes;

    protected $table = 'direct_call_soft_delete_probes';
}
