<?php

namespace NewSolari\Core\Tests\Unit\Validation;

use NewSolari\Core\Validation\UnlessUnchanged;
use PHPUnit\Framework\TestCase;

/**
 * UnlessUnchanged::rules() returns its rules as a list (list<TRule>), also when a caller names
 * them (PHP collects named arguments into the variadic under their names): a rule array spread
 * into a field's rules must not gain string keys.
 */
class UnlessUnchangedRulesListTest extends TestCase
{
    public function test_named_rules_come_back_as_a_list(): void
    {
        $readable = new \stdClass;
        $other = new \stdClass;

        $this->assertSame([$readable], UnlessUnchanged::rules('budget-2', 'budget-1', readable: $readable));
        $this->assertSame([$readable, $other], UnlessUnchanged::rules('budget-2', null, readable: $readable, other: $other));
        $this->assertSame([], UnlessUnchanged::rules('budget-1', 'budget-1', readable: $readable));
    }
}
