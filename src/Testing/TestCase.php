<?php

namespace NewSolari\Core\Testing;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * Laravel's TestCase with `forgetGuards()` (ForgetsGuards). The webos tests extend it; a module's
 * `tests/TestCase.php` extends Laravel's own and uses the trait, which is the same thing.
 * (A trait that no analysed class uses is a PHPStan error: this class is the use.)
 */
abstract class TestCase extends BaseTestCase
{
    use ForgetsGuards;
}
