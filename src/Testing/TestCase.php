<?php

namespace NewSolari\Core\Testing;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * Laravel's TestCase with `forgetGuards()` (ForgetsGuards). The webos tests extend it; a module's
 * `tests/TestCase.php` extends Laravel's own and uses the trait, which is the same thing.
 * (A trait that no analysed class uses is a PHPStan error: this class is the use.)
 * DispatchesActionsLikeWebos is used here for the same reason and is a no-op in webos: no webos controller
 * inherits Illuminate's callAction() through App\Http\Controllers\Controller, so WebosControllerDispatcher
 * dispatches every one as Laravel does. It matters in the module services, whose TestCases use it too.
 * SqliteWriteWindow (the SQLite write-lock probes' file database and second connection) is used here for
 * the same reason: core's probes extend this class; a module's probe uses the trait itself.
 */
abstract class TestCase extends BaseTestCase
{
    use DispatchesActionsLikeWebos;
    use ForgetsGuards;
    use SqliteWriteWindow;
}
