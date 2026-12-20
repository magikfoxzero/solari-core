<?php

namespace NewSolari\Core\Http\Traits;

use NewSolari\Core\Constants\ApiConstants;
use NewSolari\Core\Entity\RecordGoneException;
use NewSolari\Core\Support\MalformedDataException;
use NewSolari\Core\Support\Pagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Plugin\MiniAppBase;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Trait MiniAppControllerTrait
 *
 * Provides common functionality for MiniApp plugin controllers
 * following DRY principles to reduce code duplication.
 *
 * The plugin every *WithPlugin() method takes is the controller's mini-app (MiniAppBase: every
 * controller that uses this trait passes one). It was typed `object`, so nothing checked that the
 * methods called on it (getDataModel(), checkDataAccess(), deleteDataItem(), ...) exist.
 *
 * Each action answers an HttpExceptionInterface itself (its status, in the app's response shape)
 * and lets HttpResponseException and Laravel's authentication / authorization / validation
 * exceptions through to the framework before its catch (\Exception): a plugin method called here
 * (FoldersPlugin / TagsPlugin updateDataItem() and deleteDataItem() throw AuthorizationException,
 * plugin validation throws ValidationException) came back as the catch's 500.
 *
 * @requires \NewSolari\Core\Http\BaseController This trait expects to be used
 *           in controllers that extend BaseController or implement getAuthenticatedUser()
 */
trait MiniAppControllerTrait
{
    /**
     * Get the authenticated user from the request.
     * This method must be implemented by the class using this trait.
     */
    abstract protected function getAuthenticatedUser(Request $request): IdentityUserContract;

    /**
     * Get relations to be loaded (override in controller if needed)
     *
     * @return list<string>
     */
    protected function getRelations(): array
    {
        return [];
    }

    /**
     * Convert plural plugin name to singular form for response structure
     */
    protected function getSingularForm(string $pluralName): string
    {
        // Handle irregular plurals and special cases
        $singularMap = [
            'hypotheses' => 'hypothesis',
            'motives' => 'motive',
            'entities' => 'entity',
            'people' => 'person',
            'places' => 'place',
            'files' => 'file',
            'folders' => 'folder',
            'notes' => 'note',
            'news' => 'news', // News is same in singular and plural
            'tags' => 'tag',
            'tasks' => 'task',
            'events' => 'event',
            'investigations' => 'investigation',
            'inventory_objects' => 'inventory_object',
            'blocknotes' => 'blocknote',
            'broadcastmessages' => 'broadcast_message',
            'broadcast_messages' => 'broadcast_message',
            'loginbanners' => 'login_banner',
            'login_banners' => 'login_banner',
            'privatemessages' => 'private_message',
            'private_messages' => 'private_message',
            'reference_materials' => 'reference_material',
        ];

        $lowercaseName = strtolower($pluralName);

        // Return mapped singular form if available
        if (isset($singularMap[$lowercaseName])) {
            return $singularMap[$lowercaseName];
        }

        // Default fallback: remove 's' from end
        return rtrim($lowercaseName, 's');
    }

    /**
     * Convert plural plugin name to plural form with underscores for list responses
     */
    protected function getPluralForm(string $pluralName): string
    {
        // Handle special cases that need underscores
        $pluralMap = [
            'broadcastmessages' => 'broadcast_messages',
            'loginbanners' => 'login_banners',
            'privatemessages' => 'private_messages',
        ];

        $lowercaseName = strtolower($pluralName);

        // Return mapped plural form if available
        if (isset($pluralMap[$lowercaseName])) {
            return $pluralMap[$lowercaseName];
        }

        // Default: return as-is
        return $lowercaseName;
    }

    /**
     * Get the permission base name from plugin ID
     *
     * Converts plugin IDs like 'blocknotes-mini-app' to 'blocknotes'
     * for permission names like 'blocknotes.read'
     *
     * @param  MiniAppBase<*>  $plugin
     */
    protected function getPermissionBaseName(MiniAppBase $plugin): string
    {
        // Plugin ID map for special cases
        $permissionMap = [
            'blocknotes-mini-app' => 'blocknotes',
            'inventory-objects-mini-app' => 'inventory_objects',
            'entities-mini-app' => 'entities',
            'people-mini-app' => 'people',
            'events-mini-app' => 'events',
            'files-mini-app' => 'files',
            'folders-mini-app' => 'folders',
            'notes-mini-app' => 'notes',
            'tags-mini-app' => 'tags',
            'tasks-mini-app' => 'tasks',
            'hypotheses-mini-app' => 'hypotheses',
            'motives-mini-app' => 'motives',
            'places-mini-app' => 'places',
            'investigations-meta-app' => 'investigations',
            'broadcast-messages-mini-app' => 'broadcast_messages',
            'login-banners-mini-app' => 'login_banners',
            'private-messages-mini-app' => 'private_messages',
            'reference-materials-mini-app' => 'reference_materials',
        ];

        $pluginId = $plugin->getId();

        // Return mapped permission base name if available
        if (isset($permissionMap[$pluginId])) {
            return $permissionMap[$pluginId];
        }

        // Default: try to extract from plugin ID by removing '-mini-app' or '-meta-app' suffix
        $baseName = preg_replace('/-(mini|meta|standalone)-app$/', '', $pluginId) ?? $pluginId; // null: a PCRE error

        // Convert hyphens to underscores for consistency
        return str_replace('-', '_', $baseName);
    }

    /**
     * Standard index implementation
     *
     * @param  MiniAppBase<*>  $plugin
     */
    protected function indexWithPlugin(Request $request, MiniAppBase $plugin, string $queryMethod, string $permissionAction = 'read'): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $user->load(['permissions', 'groups.permissions']);

            $permissionName = $this->getPermissionBaseName($plugin).'.'.$permissionAction;
            if (! $plugin->checkUserPermission($user, $permissionName)) {
                return $this->errorResponse('Permission denied', 403);
            }

            // The client's filters, without the control keys and the server's own
            // (_partition_context / _export_limit: see pluginListFilters())
            $filters = $this->pluginListFilters($request, ['per_page', 'page']);

            // per_page at most PAGINATION_MAX; not a positive integer: a 422 (the cast made
            // ?per_page=abc a page of 1, ?per_page[]=1 too)
            $perPage = Pagination::perPage($request);

            // the plugin's query method (getDataQuery() or its own, named by the controller):
            // every one returns getDataQuery()'s Eloquent builder; anything else is our bug
            $query = $this->pluginListQuery($plugin, $queryMethod, $user, $filters, ! empty($this->getRelations()));
            if (! $query instanceof Builder) {
                throw new \LogicException(get_class($plugin).'::'.$queryMethod.'() did not return an Eloquent query');
            }
            $items = $query->paginate($perPage);

            $pluginName = strtolower($plugin->getName());
            $itemsKey = $this->getPluralForm($pluginName);

            return $this->successResponse([
                $itemsKey => $items->items(),
                'pagination' => [
                    'total' => $items->total(),
                    'per_page' => $items->perPage(),
                    'current_page' => $items->currentPage(),
                    'last_page' => $items->lastPage(),
                    'from' => $items->firstItem(),
                    'to' => $items->lastItem(),
                ],
            ]);

        } catch (MalformedDataException $e) {
            throw $e; // an HTTP exception too, but the handler logs its 502/500 and renders its 422's errors
        } catch (HttpExceptionInterface $e) {
            // a refusal from the plugin (AccessDeniedHttpException) or from getAuthenticatedUser():
            // the handler renders it (ApiExceptionRenderer: its status, headers and message)
            throw $e;
        } catch (HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Index failed', ['plugin' => $plugin->getId(), 'error' => $e->getMessage()]);

            return $this->errorResponse('Failed to list items', 500);
        }
    }

    /**
     * A list request's filters for the plugin's query: the query string and body without $control
     * (pagination, format, the search term) and without the keys only the server sets -
     * `_partition_context`, `_export_limit`, partition_id and the authenticated user - plus
     * `_partition_context` = the request's validated partition (PartitionContext::validated()).
     *
     * The plugins read `_partition_context` as the partition to list (MiniAppBase::getDataQuery(),
     * MetaAppBase::getContainerQuery()). It was overwritten only when the request had a partition,
     * and the export never set it: a client's `?_partition_context=` reached them as given (an
     * array was a TypeError, a 500).
     *
     * @param  list<string>  $control
     * @return array<array-key, mixed>
     */
    protected function pluginListFilters(Request $request, array $control): array
    {
        $filters = $request->except([...$control, '_partition_context', '_export_limit', 'partition_id', 'authenticated_user']);
        $partitionId = \NewSolari\Core\Http\PartitionContext::validated($request);
        if ($partitionId !== null) {
            $filters['_partition_context'] = $partitionId;
        }

        return $filters;
    }

    /**
     * The list query of indexWithPlugin() / searchWithPlugin(): $queryMethod($user, $filters), plus
     * $withRelations where the method's third parameter is a bool (the plugins' own query methods).
     * getDataQuery()'s third parameter is the partition to read: it gets none, so its own rule
     * applies - the request's working partition (_partition_context, the validated partition,
     * else the user's home). It was passed the bool too, which PHP made the partition id '1' or
     * '': a system user who selected no partition listed nothing through FoldersController.
     *
     * @param  MiniAppBase<*>  $plugin
     * @param  array<array-key, mixed>  $filters
     * @return mixed what the method returns (the callers check it is a query)
     */
    private function pluginListQuery(MiniAppBase $plugin, string $queryMethod, IdentityUserContract $user, array $filters, bool $withRelations): mixed
    {
        $third = (new \ReflectionMethod($plugin, $queryMethod))->getParameters()[2] ?? null;
        $type = $third?->getType();

        return $type instanceof \ReflectionNamedType && $type->getName() === 'bool'
            ? $plugin->$queryMethod($user, $filters, $withRelations)
            : $plugin->$queryMethod($user, $filters);
    }

    /**
     * Standard store implementation
     *
     * @param  MiniAppBase<*>  $plugin
     */
    protected function storeWithPlugin(Request $request, MiniAppBase $plugin, string $createMethod, string $permissionAction = 'create'): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $user->load(['permissions', 'groups.permissions']);

            $permissionName = $this->getPermissionBaseName($plugin).'.'.$permissionAction;
            if (! $plugin->checkUserPermission($user, $permissionName)) {
                return $this->errorResponse('Permission denied', 403);
            }

            // Use validated() for FormRequest, all() for regular Request, without the fields the
            // server owns: the plugin stores the record in the request's partition as the user
            // (PluginBase::storedPartition(); a client's partition_id here was the partition the
            // record went in)
            $data = $request instanceof FormRequest ? $request->validated() : $request->all();
            unset($data['partition_id'], $data['created_by'], $data['updated_by']);
            $item = $plugin->$createMethod($data, $user);
            if (! $item instanceof Model) {
                // the plugin's create method (createDataItem() or its own) returns the new record
                throw new \LogicException(get_class($plugin).'::'.$createMethod.'() did not return a model');
            }

            $pluginName = strtolower($plugin->getName());
            // Handle irregular plurals and special cases
            $itemKey = $this->getSingularForm($pluginName);

            // Load relations if needed
            $relations = $this->getRelations();
            if ($relations !== []) {
                // Only load relations that aren't already loaded
                $unloadedRelations = array_filter($relations, function ($relation) use ($item) {
                    return ! $item->relationLoaded($relation);
                });
                if (! empty($unloadedRelations)) {
                    $item->load($unloadedRelations);
                }
            }

            return $this->successResponse([
                $itemKey => $this->formatItemWithRelations($item),
                'message' => ucfirst(str_replace('_', ' ', $itemKey)).' created successfully',
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            $errorMessage = 'Validation failed: '.implode(', ', array_keys($e->errors()));

            return $this->errorResponse($errorMessage, 422, ['errors' => $e->errors()]);
        } catch (MalformedDataException $e) {
            throw $e; // an HTTP exception too, but the handler logs its 502/500 and renders its 422's errors
        } catch (HttpExceptionInterface $e) {
            // a refusal from the plugin (AccessDeniedHttpException) or from getAuthenticatedUser():
            // the handler renders it (ApiExceptionRenderer: its status, headers and message)
            throw $e;
        } catch (HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Store failed', ['plugin' => $plugin->getId(), 'error' => $e->getMessage()]);

            return $this->errorResponse('Failed to create item', 500);
        }
    }

    /**
     * Standard show implementation
     *
     * @param  MiniAppBase<*>  $plugin
     */
    protected function showWithPlugin(Request $request, string $id, MiniAppBase $plugin, string $permissionAction = 'read'): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $model = $plugin->getDataModel();
            $item = $model::find($id);

            if (! $item) {
                return $this->errorResponse('Item not found', 404);
            }

            if (! $plugin->checkDataAccess($item, $user, $permissionAction)) {
                return $this->errorResponse('Permission denied', 403);
            }

            $pluginName = strtolower($plugin->getName());
            $itemKey = $this->getSingularForm($pluginName);

            return $this->successResponse([$itemKey => $item->toArray()]);

        } catch (MalformedDataException $e) {
            throw $e; // an HTTP exception too, but the handler logs its 502/500 and renders its 422's errors
        } catch (HttpExceptionInterface $e) {
            // a refusal from the plugin (AccessDeniedHttpException) or from getAuthenticatedUser():
            // the handler renders it (ApiExceptionRenderer: its status, headers and message)
            throw $e;
        } catch (HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Show failed', ['plugin' => $plugin->getId(), 'id' => $id, 'error' => $e->getMessage()]);

            return $this->errorResponse('Failed to get item', 500);
        }
    }

    /**
     * Standard update implementation
     *
     * @param  MiniAppBase<*>  $plugin
     */
    protected function updateWithPlugin(Request $request, string $id, MiniAppBase $plugin, string $updateMethod, string $permissionAction = 'update'): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $model = $plugin->getDataModel();
            $item = $model::find($id);

            if (! $item) {
                return $this->errorResponse('Item not found', 404);
            }

            if (! $plugin->checkDataAccess($item, $user, $permissionAction)) {
                return $this->errorResponse('Permission denied', 403);
            }

            // Use validated() for FormRequest, all() for regular Request
            $data = $request instanceof FormRequest ? $request->validated() : $request->all();
            $result = $plugin->$updateMethod($item, $data, $user);

            if (! $result) {
                return $this->errorResponse('Failed to update item', 500);
            }

            $pluginName = strtolower($plugin->getName());
            $itemKey = $this->getSingularForm($pluginName);

            // Gone since the write (another request purged or soft-deleted it): 404, as an item
            // missing at the start. fresh() found a soft-deleted row (it drops the global scopes) and
            // answered 200 with it; `fresh()->toArray()` on a purged one was a TypeError, a 500
            // (DECISIONS-8C, owner 2026-12-13).
            $fresh = $item->freshIfLive();
            if ($fresh === null) {
                return $this->errorResponse('Item not found', 404);
            }

            return $this->successResponse([
                $itemKey => $fresh->toArray(),
                'message' => ucfirst(str_replace('_', ' ', $itemKey)).' updated successfully',
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            $errorMessage = 'Validation failed: '.implode(', ', array_keys($e->errors()));

            return $this->errorResponse($errorMessage, 422, ['errors' => $e->errors()]);
        } catch (MalformedDataException $e) {
            throw $e; // an HTTP exception too, but the handler logs its 502/500 and renders its 422's errors
        } catch (RecordGoneException) {
            // deleted before the write (MiniAppBase::updateDataItem() refused it under the row lock,
            // nothing written): this action's own 404, not the handler's rendering of it
            return $this->errorResponse('Item not found', 404);
        } catch (HttpExceptionInterface $e) {
            // a refusal from the plugin (AccessDeniedHttpException) or from getAuthenticatedUser():
            // the handler renders it (ApiExceptionRenderer: its status, headers and message)
            throw $e;
        } catch (HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Update failed', ['plugin' => $plugin->getId(), 'id' => $id, 'error' => $e->getMessage()]);

            return $this->errorResponse('Failed to update item', 500);
        }
    }

    /**
     * Standard destroy implementation
     *
     * @param  MiniAppBase<*>  $plugin
     */
    protected function destroyWithPlugin(Request $request, string $id, MiniAppBase $plugin, string $permissionAction = 'delete'): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $model = $plugin->getDataModel();
            $item = $model::find($id);

            if (! $item) {
                return $this->errorResponse('Item not found', 404);
            }

            if (! $plugin->checkDataAccess($item, $user, $permissionAction)) {
                return $this->errorResponse('Permission denied', 403);
            }

            $result = $plugin->deleteDataItem($item, $user);

            if (! $result) {
                return $this->errorResponse('Failed to delete item', 500);
            }

            return $this->successResponse(['message' => 'Item deleted successfully']);

        } catch (MalformedDataException $e) {
            throw $e; // an HTTP exception too, but the handler logs its 502/500 and renders its 422's errors
        } catch (HttpExceptionInterface $e) {
            // a refusal from the plugin (AccessDeniedHttpException) or from getAuthenticatedUser():
            // the handler renders it (ApiExceptionRenderer: its status, headers and message)
            throw $e;
        } catch (HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Delete failed', ['plugin' => $plugin->getId(), 'id' => $id, 'error' => $e->getMessage()]);

            return $this->errorResponse('Failed to delete item', 500);
        }
    }

    /**
     * Escape special characters for SQL LIKE patterns.
     * Prevents LIKE pattern injection; on SQLite too, as MiniAppBase::escapeLikePattern() says.
     */
    protected function escapeLikePattern(string $value): string
    {
        return str_replace(
            ['\\', '%', '_'],
            ['\\\\', '\\%', '\\_'],
            $value
        );
    }

    /**
     * Standard search implementation
     *
     * @param  MiniAppBase<*>  $plugin
     */
    protected function searchWithPlugin(Request $request, MiniAppBase $plugin, string $queryMethod, string $permissionAction = 'read'): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            // BaseController::requiredSearchTermFrom(): not a string (?q[]=x, a TypeError 500 once)
            // or longer than SEARCH_TERM_MAX_LENGTH characters 422, blank 400; "0" is a term (this
            // tested empty($searchTerm), so ?q=0 answered 400 "Search term is required")
            $searchTerm = $this->requiredSearchTermFrom($request);
            if ($searchTerm instanceof JsonResponse) {
                return $searchTerm;
            }

            $user->load(['permissions', 'groups.permissions']);

            // The client's filters, without the control keys and the server's own
            $filters = $this->pluginListFilters($request, ['q', 'per_page', 'page']);

            // LIKE escaping is done by each plugin's applySearchFilter() (all of them escape);
            // escaping here too turned "_" into "\\_", so terms with _ or % never matched.

            // per_page at most PAGINATION_MAX; not a positive integer: a 422
            $perPage = Pagination::perPage($request);

            $query = $this->pluginListQuery($plugin, $queryMethod, $user, $filters, true);
            if (! $query instanceof Builder) {
                throw new \LogicException(get_class($plugin).'::'.$queryMethod.'() did not return an Eloquent query');
            }
            $plugin->applySearchTerm($query, $searchTerm);
            $results = $query->paginate($perPage);

            // Use resource name instead of generic 'results' for consistency with index endpoints
            $pluginName = strtolower($plugin->getName());
            $resourceKey = $this->getPluralForm($pluginName);

            return $this->successResponse([
                $resourceKey => $results->items(),
                'pagination' => [
                    'total' => $results->total(),
                    'per_page' => $results->perPage(),
                    'current_page' => $results->currentPage(),
                    'last_page' => $results->lastPage(),
                    'from' => $results->firstItem(),
                    'to' => $results->lastItem(),
                ],
            ]);
        } catch (MalformedDataException $e) {
            throw $e; // an HTTP exception too, but the handler logs its 502/500 and renders its 422's errors
        } catch (HttpExceptionInterface $e) {
            // a refusal from the plugin (AccessDeniedHttpException) or from getAuthenticatedUser():
            // the handler renders it (ApiExceptionRenderer: its status, headers and message)
            throw $e;
        } catch (HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Search failed', ['plugin' => $plugin->getId(), 'error' => $e->getMessage()]);

            return $this->errorResponse('Search failed', 500);
        }
    }

    /**
     * Standard export implementation
     * Enforces row limits to prevent DoS attacks via large exports.
     *
     * @param  MiniAppBase<*>  $plugin
     */
    protected function exportWithPlugin(Request $request, MiniAppBase $plugin, string $exportMethod, string $permissionAction = 'export'): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $user->load(['permissions', 'groups.permissions']);

            $permissionName = $this->getPermissionBaseName($plugin).'.'.$permissionAction;
            if (! $plugin->checkUserPermission($user, $permissionName)) {
                return $this->errorResponse('Permission denied', 403);
            }

            $format = $request->get('format', 'json');

            // Validate export format. No plugin implements 'excel': allowing it got a 500, not a 400.
            $allowedFormats = ['json', 'csv'];
            if (! in_array($format, $allowedFormats)) {
                return $this->errorResponse('Invalid export format. Allowed formats: '.implode(', ', $allowedFormats), 400);
            }

            // The client's filters, without the control keys and the server's own (the export set
            // no _partition_context: a client's was the partition the export read)
            $filters = $this->pluginListFilters($request, ['format']);

            // Add row limit to filters to prevent DoS via large exports
            $filters['_export_limit'] = ApiConstants::EXPORT_MAX_ROWS;

            $exportData = $plugin->$exportMethod($user, $filters, $format);

            // Check if export was truncated. Exports return ['format' => ..., 'data' => rows|csv];
            // counting $exportData itself always gave 2 (its keys), so truncation never showed.
            // A CSV's rows are its records less the header, read as CSV: its newlines counted a
            // cell with a line break as one more row, and could raise the "limited" warning on an
            // export below the limit (BLK-2, 2026-12-05; coverage/core.md CORE-49).
            $rows = is_array($exportData) && array_key_exists('data', $exportData) ? $exportData['data'] : $exportData;
            $rowCount = is_array($rows) ? count($rows)
                : (is_string($rows) && $rows !== '' ? max(0, \NewSolari\Core\Support\CsvExport::recordCount($rows) - 1) : 0); // CSV: records minus header
            $wasTruncated = $rowCount >= ApiConstants::EXPORT_MAX_ROWS;

            $response = [
                'export' => $exportData,
                'message' => ucfirst($plugin->getName()).' data exported successfully',
                'row_count' => $rowCount,
            ];

            if ($wasTruncated) {
                $response['warning'] = 'Export was limited to '.ApiConstants::EXPORT_MAX_ROWS.' rows. Use filters to narrow your results.';
            }

            return $this->successResponse($response);
        } catch (MalformedDataException $e) {
            throw $e; // an HTTP exception too, but the handler logs its 502/500 and renders its 422's errors
        } catch (HttpExceptionInterface $e) {
            // a refusal from the plugin (AccessDeniedHttpException) or from getAuthenticatedUser():
            // the handler renders it (ApiExceptionRenderer: its status, headers and message)
            throw $e;
        } catch (HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Export failed', ['plugin' => $plugin->getId(), 'error' => $e->getMessage()]);

            return $this->errorResponse('Failed to export', 500);
        }
    }

    /**
     * Format item with relations for response
     * This ensures relations are properly included in the response
     *
     * @param  \Illuminate\Database\Eloquent\Model  $item
     * @return array<string, mixed>
     */
    protected function formatItemWithRelations($item): array
    {
        return $item->toArray();
    }

    /**
     * Standard statistics implementation
     *
     * @param  MiniAppBase<*>  $plugin
     */
    protected function statisticsWithPlugin(Request $request, MiniAppBase $plugin, string $permissionAction = 'read'): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $user->load(['permissions', 'groups.permissions']);

            $permissionName = $this->getPermissionBaseName($plugin).'.'.$permissionAction;
            if (! $plugin->checkUserPermission($user, $permissionName)) {
                return $this->errorResponse('Permission denied', 403);
            }

            // getStatistics() is each plugin's own (MiniAppBase has none: news and invoices do
            // not implement it); without one this was an Error, which the catch below misses.
            if (! method_exists($plugin, 'getStatistics')) {
                return $this->errorResponse('Statistics are not available for this app', 404);
            }

            $stats = $plugin->getStatistics($user);

            return $this->successResponse(['statistics' => $stats]);
        } catch (MalformedDataException $e) {
            throw $e; // an HTTP exception too, but the handler logs its 502/500 and renders its 422's errors
        } catch (HttpExceptionInterface $e) {
            // a refusal from the plugin (AccessDeniedHttpException) or from getAuthenticatedUser():
            // the handler renders it (ApiExceptionRenderer: its status, headers and message)
            throw $e;
        } catch (HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Statistics failed', ['plugin' => $plugin->getId(), 'error' => $e->getMessage()]);

            return $this->errorResponse('Failed to get statistics', 500);
        }
    }
}
