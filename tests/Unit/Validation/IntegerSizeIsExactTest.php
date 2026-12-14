<?php

namespace NewSolari\Core\Tests\Unit\Validation;

use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The size rules compare an integer as itself, not as the float nearest it (CORE-91): only a float
 * is read as its shortest decimal (StorableDateValidator::trim()). Past 2^53 (9007199254740992) a
 * float holds every other integer only, so 9007199254740993 read as a float is 9007199254740992 and
 * would pass max:9007199254740992. A JSON number that size decodes to an int; as text it is the same
 * number.
 */
class IntegerSizeIsExactTest extends TestCase
{
    #[Test]
    public function an_integer_past_a_floats_precision_is_compared_exactly(): void
    {
        $rules = ['n' => 'numeric|max:9007199254740992'];

        $this->assertTrue(Validator::make(['n' => 9007199254740992], $rules)->passes(), 'the limit itself, as an int');
        $this->assertTrue(Validator::make(['n' => 9007199254740993], $rules)->fails(), 'one over the limit, as an int');
        $this->assertTrue(Validator::make(['n' => '9007199254740993'], $rules)->fails(), 'one over the limit, as text');
    }
}
