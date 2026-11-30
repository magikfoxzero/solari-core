<?php

namespace NewSolari\Core\Tests\Unit\Validation;

use NewSolari\Core\Validation\UnlessUnchanged;
use PHPUnit\Framework\TestCase;

/**
 * UnlessUnchanged: a link a form resends unchanged is not re-checked (invoice budget_id, prompt
 * chain steps, event-plan budget/person/floor-plan links); anything else keeps its rules.
 */
class UnlessUnchangedTest extends TestCase
{
    public function test_an_unchanged_id_drops_the_rules(): void
    {
        $rule = new \stdClass;
        $this->assertSame([], UnlessUnchanged::rules('budget-1', 'budget-1', $rule));
        $this->assertSame([], UnlessUnchanged::rules('42', 42, $rule), 'an int column matches the id sent as text');
        $this->assertSame([], UnlessUnchanged::rules(42, '42', $rule));
    }

    public function test_anything_else_keeps_them(): void
    {
        $rule = new \stdClass;
        $other = new \stdClass;
        $this->assertSame([$rule], UnlessUnchanged::rules('budget-2', 'budget-1', $rule), 'a changed id');
        $this->assertSame([$rule, $other], UnlessUnchanged::rules('budget-2', null, $rule, $other), 'nothing stored');
        $this->assertSame([$rule], UnlessUnchanged::rules(null, null, $rule), 'null is never "unchanged"');
        $this->assertSame([$rule], UnlessUnchanged::rules('', '', $rule));
        $this->assertSame([$rule], UnlessUnchanged::rules(['budget-1'], 'budget-1', $rule), 'not an id');
        $this->assertSame([$rule], UnlessUnchanged::rules(true, '1', $rule));
        $this->assertSame([$rule], UnlessUnchanged::rules('Budget-1', 'budget-1', $rule), 'ids compare exactly');
    }
}
