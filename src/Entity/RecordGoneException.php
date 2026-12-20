<?php

namespace NewSolari\Core\Entity;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An update found its record gone under the lock it writes under (the row's; on SQLite the database's
 * write lock): purged, or soft-deleted by another request since it read it (lockIfLive() was null).
 * Nothing was written (DECISIONS-8C, owner 2026-12-13; verification/tla/updatedelete). A 404: the
 * handler renders the message (ApiExceptionRenderer), and a controller whose not-found answer is its own
 * errorResponse() catches this type and answers that, so the body stays the one it gives for a missing
 * item (MiniAppControllerTrait::updateWithPlugin(), NotesController::update()).
 */
class RecordGoneException extends NotFoundHttpException
{
}
