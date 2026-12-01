<?php

namespace NewSolari\Core\Tests\Property\Support\Crud;

/**
 * A difference between the app and the CRUD reference model. $signature names the check (the
 * operation, what was compared, the statuses), so shrinking keeps only changes after which the same
 * check still fails.
 */
final class CrudMismatch extends \RuntimeException
{
    public function __construct(public readonly string $signature, string $message, public readonly string $transcript)
    {
        parent::__construct($message);
    }
}
