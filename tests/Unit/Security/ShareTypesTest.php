<?php

namespace NewSolari\Core\Tests\Unit\Security;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use NewSolari\Core\Security\ShareTypes;
use Tests\TestCase;

/**
 * Which shareable_type values grant anything: only a model's morph class. Another alias of the
 * same model, its class name, a class that is no model and an unknown name grant nothing.
 */
class ShareTypesTest extends TestCase
{
    /** @var array<string, class-string> */
    private array $morphMap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->morphMap = Relation::morphMap();
        // the first alias of a class is its morph class (getMorphClass(): array_search)
        Relation::morphMap([
            'st_note' => ShareTypesNoteFixture::class,
            'st_notes' => ShareTypesNoteFixture::class,
            'st_task' => ShareTypesTaskFixture::class,
            'st_abstract' => ShareTypesAbstractFixture::class,
            'st_plain' => \stdClass::class,
        ]);
    }

    protected function tearDown(): void
    {
        Relation::morphMap($this->morphMap, false);
        parent::tearDown();
    }

    public function test_the_model_a_type_names(): void
    {
        $this->assertSame(ShareTypesNoteFixture::class, ShareTypes::modelFor('st_note'));
        $this->assertSame(ShareTypesNoteFixture::class, ShareTypes::modelFor('st_notes'));
        $this->assertSame(ShareTypesNoteFixture::class, ShareTypes::modelFor(ShareTypesNoteFixture::class));
    }

    public function test_no_model_for_names_no_instantiable_model_answers_to(): void
    {
        $this->assertNull(ShareTypes::modelFor(''));
        $this->assertNull(ShareTypes::modelFor('st_unknown'));
        $this->assertNull(ShareTypes::modelFor('No\\Such\\ClassAnywhere'));
        // a class, but no model: by name and through a morph alias
        $this->assertNull(ShareTypes::modelFor(\stdClass::class));
        $this->assertNull(ShareTypes::modelFor('st_plain'));
        // a model that cannot be instantiated
        $this->assertNull(ShareTypes::modelFor('st_abstract'));
        $this->assertNull(ShareTypes::modelFor(ShareTypesAbstractFixture::class));
    }

    public function test_the_morph_class_a_share_must_be_stored_under(): void
    {
        $this->assertSame('st_note', ShareTypes::morphClassFor('st_note'));
        $this->assertSame('st_note', ShareTypes::morphClassFor('st_notes'));
        $this->assertSame('st_note', ShareTypes::morphClassFor(ShareTypesNoteFixture::class));
        $this->assertSame('st_task', ShareTypes::morphClassFor('st_task'));
        $this->assertNull(ShareTypes::morphClassFor('st_unknown'));
        $this->assertNull(ShareTypes::morphClassFor(\stdClass::class));
    }

    public function test_only_the_morph_class_grants(): void
    {
        $this->assertTrue(ShareTypes::grants('st_note'));
        $this->assertTrue(ShareTypes::grants('st_task'));
        $this->assertFalse(ShareTypes::grants('st_notes'), 'another alias of the model');
        $this->assertFalse(ShareTypes::grants(ShareTypesNoteFixture::class), 'the class name');
        $this->assertFalse(ShareTypes::grants('st_unknown'));
        $this->assertFalse(ShareTypes::grants('st_plain'));
        $this->assertFalse(ShareTypes::grants(''));
    }

    public function test_granting_keeps_the_granting_types_once_each_in_order_as_a_list(): void
    {
        $this->assertSame(
            ['st_note', 'st_task'],
            ShareTypes::granting(['st_note', 'st_note', 'st_notes', 7, null, ['st_task'], 'st_task', ShareTypesNoteFixture::class, 'st_task', 'st_unknown']),
        );
        $this->assertSame(['st_task', 'st_note'], ShareTypes::granting(new \ArrayIterator(['st_task', 'st_notes', 'st_note'])));
        $this->assertSame([], ShareTypes::granting([]));
        $this->assertSame([], ShareTypes::granting(['st_notes', 'st_unknown', 3]));
    }
}

class ShareTypesNoteFixture extends Model
{
}

class ShareTypesTaskFixture extends Model
{
}

abstract class ShareTypesAbstractFixture extends Model
{
}
