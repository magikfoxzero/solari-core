<?php

namespace NewSolari\Core\Tests\Unit\Entity;

use NewSolari\Core\Entity\BaseEntity;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * BaseEntity::setAttribute() returns what Eloquent's does (coverage/core.md CORE-64): the model, so
 * `$entity->setAttribute(...)->setAttribute(...)` chains, for a plain, an encrypted and a calendar-
 * date attribute alike. It called the parent and dropped its answer (null), for every entity of
 * every module (found in wave 6's coordinator review of budgets' BudgetItem::setAttribute(); nothing
 * chained on it yet). StoresDatesInAppTimezone::setAttribute(), which models on Eloquent's Model use,
 * already returned it.
 */
class SetAttributeReturnsModelTest extends TestCase
{
    #[Test]
    public function test_set_attribute_returns_the_model(): void
    {
        $entity = new SetAttributeProbe;

        $this->assertSame($entity, $entity->setAttribute('title', 'plain'));
        $this->assertSame($entity, $entity->setAttribute('secret', 'encrypted'));
        $this->assertSame($entity, $entity->setAttribute('starts_on', '2026-12-08'));
        $this->assertSame($entity, $entity->setAttribute('title', null));
    }

    #[Test]
    public function test_set_attribute_calls_chain(): void
    {
        $entity = (new SetAttributeProbe)
            ->setAttribute('title', 'first')
            ->setAttribute('secret', 'kept')
            ->setAttribute('starts_on', '2026-12-08');

        $this->assertInstanceOf(SetAttributeProbe::class, $entity);
        $this->assertSame('first', $entity->title);
        $this->assertSame('kept', $entity->secret, 'the encrypted attribute reads back as written');
        $this->assertNotSame('kept', $entity->getAttributes()['secret'], 'and is stored encrypted');
        $this->assertSame('2026-12-08', $entity->toArray()['starts_on']);
    }
}

/**
 * A BaseEntity with a plain, an encrypted and a calendar-date attribute (no table: nothing is saved).
 *
 * @property string|null $title
 * @property string|null $secret
 */
class SetAttributeProbe extends BaseEntity
{
    protected $table = 'set_attribute_probe';

    /** @var list<string> */
    protected $encrypted = ['secret'];

    /** @var array<string, string> */
    protected $casts = ['starts_on' => 'date'];
}
