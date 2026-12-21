<?php

namespace NewSolari\Core\Http;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Deletion\RecentlyDeleted;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * "Recently deleted": GET /api/recently-deleted (what the caller may restore) and
 * POST /api/recently-deleted/{type}/{id}/restore (restore one). The rule - who sees and restores
 * what, in which partition - is RecentlyDeleted's (the owner's answer 6, 2026-12-06; TRASH-6);
 * anything the caller may not restore answers as a record that does not exist.
 */
class RecentlyDeletedController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->getAuthenticatedUser($request);
        $partition = RecentlyDeleted::workingPartition($user, $request);

        try {
            $list = $partition === null ? ['items' => [], 'truncated' => false] : RecentlyDeleted::listFor($user, $partition);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return $this->exceptionResponse($e, 'Failed to list the deleted records', 500, [
                'user_id' => $user->getRecordId(),
                'partition_id' => $partition,
            ]);
        }

        return $this->successResponse($list + ['limit' => RecentlyDeleted::LIMIT]);
    }

    public function restore(Request $request, string $type, string $id): JsonResponse
    {
        $user = $this->getAuthenticatedUser($request);
        $partition = RecentlyDeleted::workingPartition($user, $request);

        try {
            // the record's row locked until its restore commits: a restore and the archive (or a
            // second restore) never both act on it
            $restored = $partition === null
                ? null
                : \NewSolari\Core\Database\WriteLock::transaction(\NewSolari\Core\Entity\Models\EntityRelationship::class, fn () => RecentlyDeleted::restore($type, $id, $user, $partition));
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            // a module's own refusal of the restore (a folder whose name was taken since: 409)
            throw $e;
        } catch (\Exception $e) {
            return $this->exceptionResponse($e, 'Failed to restore the record', 500, [
                'type' => $type,
                'record_id' => $id,
                'user_id' => $user->getRecordId(),
            ]);
        }

        if ($restored === null) {
            return $this->errorResponse(RecentlyDeleted::NOT_FOUND, 404);
        }
        if ($restored === false) {
            return $this->errorResponse('The record could not be restored', 409);
        }

        return $this->successResponse($restored);
    }
}
