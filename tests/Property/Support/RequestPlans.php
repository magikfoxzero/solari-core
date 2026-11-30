<?php

namespace NewSolari\Core\Tests\Property\Support;

/**
 * Requests for one route of TenantWorld::authenticatedRoutes(), from a plan:
 *
 *  - path: how each {param} is filled: 'b' (B's row of the table the parameter names), 'a' (A's
 *    row), 'junk', or 'rb:<table>' (B's row of another table);
 *  - steer: the body/query names B's records in every foreign-key field (the route's own table's
 *    columns, from A's row, with each reference turned to B's row, and the common reference
 *    names), and `_partition_context` = B, in query and body; 'arrays' sends those as arrays;
 *  - loud: what AuthenticationMiddleware must refuse before any controller runs: X-Partition-ID
 *    = B, X-Partition = B beside X-Partition-ID = A, partition_id = B in body or query.
 */
final class RequestPlans
{
    /** Shareable entity types (api/{entityType}/{entityId}/shares) and their tables. */
    public const SHARE_TYPES = [
        'notes' => 'notes', 'files' => 'files', 'tasks' => 'tasks', 'events' => 'events', 'folders' => 'folders',
        'people' => 'people', 'entities' => 'entities', 'places' => 'places', 'hypotheses' => 'hypotheses',
        'motives' => 'motives', 'reference_materials' => 'reference_materials', 'inventory_objects' => 'inventory_objects',
        'investigations' => 'investigations', 'tags' => 'tags', 'invoices' => 'invoices', 'budgets' => 'budgets',
    ];

    /** Columns never sent from a stored row (the server's). */
    private const SERVER_COLUMNS = ['record_id', 'id', 'partition_id', 'created_by', 'updated_by', 'deleted', 'deleted_at', 'deleted_by', 'created_at', 'updated_at'];

    public function __construct(private TenantWorld $world)
    {
    }

    /**
     * @param  array{route: \Illuminate\Routing\Route, method: string, uri: string, permission: ?string, app: ?string, middleware: list<string>}  $route
     * @param  array<string, string>  $path  param => 'a'|'b'|'junk'|'rb:<table>' (missing: 'a')
     * @param  array{steer?: bool, arrays?: bool, loud?: string|null, search?: bool}  $opts
     * @return array{uri: string, body: ?array<string, mixed>, headers: array<string, string>, tables: array<string, ?string>}
     */
    public function build(array $route, array $path, array $opts = []): array
    {
        $uri = $route['uri'];
        $method = $route['method'];
        $tables = [];
        $entityType = null;
        if (preg_match('/\{entityType\}/', $uri)) {
            $entityType = 'notes';
        }
        $segments = explode('/', $uri);
        foreach ($segments as $i => $s) {
            if (! preg_match('/^\{(\w+)(\?)?\}$/', $s, $m)) {
                continue;
            }
            $name = $m[1];
            $kind = $path[$name] ?? 'a';
            $table = $this->world->paramTable($uri, $name, $i);
            if ($name === 'entityId' && $entityType !== null) {
                $table = self::SHARE_TYPES[$entityType];
            }
            $tables[$name] = $table;
            $segments[$i] = rawurlencode($this->fill($route, $name, $table, $kind, $entityType));
        }
        $uri = implode('/', $segments);

        $steer = (bool) ($opts['steer'] ?? false);
        $arrays = (bool) ($opts['arrays'] ?? false);
        $own = TenantWorld::A;
        $routeTable = $this->world->routeTable($route['uri']);

        $fields = [];
        if (in_array($method, ['POST', 'PUT', 'PATCH'], true) && $routeTable !== null) {
            $fields = $this->rowFields($routeTable, $steer);
        }
        if ($steer) {
            $fields = array_merge($fields, $this->steeringFields($routeTable));
        }
        if ($arrays) {
            foreach ($fields as $k => $v) {
                if (is_string($v) && $k !== '_partition_context') {
                    $fields[$k] = [$v];
                }
            }
            $fields['_partition_context'] = [TenantWorld::B];
        }
        if (($opts['search'] ?? false)) {
            $fields['search'] = TenantWorld::B_MARK;
            $fields['q'] = TenantWorld::B_MARK;
        }

        $headers = [];
        $query = [];
        $loud = $opts['loud'] ?? null;
        if ($loud === 'header') {
            $headers['X-Partition-ID'] = TenantWorld::B;
        } elseif ($loud === 'conflict') {
            $headers['X-Partition-ID'] = $own;
            $headers['X-Partition'] = TenantWorld::B;
        } elseif ($loud === 'body') {
            $fields['partition_id'] = TenantWorld::B;
        } elseif ($loud === 'query') {
            $query['partition_id'] = TenantWorld::B;
        } elseif ($loud === 'own-header') {
            $headers['X-Partition-ID'] = $own;
        }

        $body = null;
        if (in_array($method, ['GET', 'DELETE'], true)) {
            $query = array_merge($fields, $query);
        } else {
            $body = $fields;
            if ($steer) {
                $query['_partition_context'] = TenantWorld::B;
            }
        }
        if ($query !== []) {
            $uri .= '?'.http_build_query($query);
        }

        return ['uri' => $uri, 'body' => $body, 'headers' => $headers, 'tables' => $tables];
    }

    /** @param array{app: ?string} $route */
    private function fill(array $route, string $name, ?string $table, string $kind, ?string $entityType): string
    {
        $p = $kind === 'b' || str_starts_with($kind, 'rb:') ? TenantWorld::B : TenantWorld::A;
        if ($kind === 'junk') {
            return 'zz-junk-'.$name;
        }
        if (str_starts_with($kind, 'rb:')) {
            return TenantWorld::rowId(TenantWorld::B, substr($kind, 3));
        }
        switch ($name) {
            case 'pluginId':
                return $route['app'] ?? 'notes-mini-app';
            case 'entityType':
                return $entityType ?? 'notes';
            case 'emoji':
                return 'ok';
            case 'date':
                return '2026-12-01';
            case 'year':
                return '2026';
            case 'month':
                return '12';
            case 'day':
                return '1';
            case 'name':
                return 'help';
            case 'filename':
                return 'card.png';
            case 'sid':
                return md5('sid|'.$p);
            case 'slug':
                return TenantWorld::marker($p, 'support_policies', 'slug');
            case 'userId':
                return TenantWorld::userId($p === TenantWorld::B ? 'b_member' : 'a_member');
            case 'partitionId':
                return $p;
            case 'groupId':
                return TenantWorld::uuid("group|{$p}|members");
            case 'permissionId':
                return TenantWorld::uuid('perm-any|'.$p); // replaced by the test where it matters
        }
        if ($table === 'identity_users') {
            return TenantWorld::userId($p === TenantWorld::B ? 'b_member' : 'a_member');
        }
        if ($table === 'identity_partitions') {
            return $p;
        }
        if ($table === 'groups') {
            return TenantWorld::uuid("group|{$p}|members");
        }
        if ($table === 'partition_apps') {
            return $route['app'] ?? 'notes-mini-app';
        }
        if ($table !== null) {
            return TenantWorld::rowId($p, $table);
        }

        return TenantWorld::rowId($p, 'unknown|'.$name);
    }

    /** A's stored row of $table as request fields; with $steer every reference names B's row. @return array<string, mixed> */
    private function rowFields(string $table, bool $steer): array
    {
        $row = $this->world->seeded[TenantWorld::A.'|'.$table] ?? null;
        if ($row === null) {
            return [];
        }
        $out = [];
        foreach ($row as $column => $value) {
            if (in_array($column, self::SERVER_COLUMNS, true)) {
                continue;
            }
            if ($steer && is_string($value)) {
                $value = $this->toB($value);
            }
            $out[$column] = $value;
        }

        return $out;
    }

    /** One of A's ids as B's counterpart (same table / same role); other values unchanged. */
    private function toB(string $value): string
    {
        if (! isset($this->world->aIds[$value])) {
            return $value;
        }
        foreach ($this->world->seeded as $key => $row) {
            [$p, $rest] = explode('|', $key, 2);
            if ($p === TenantWorld::A && (($row['record_id'] ?? null) === $value || ($row['id'] ?? null) === $value)) {
                $twin = $this->world->seeded[TenantWorld::B.'|'.$rest] ?? null;

                return (string) ($twin['record_id'] ?? $twin['id'] ?? $value);
            }
        }

        return $value;
    }

    /** @return array<string, mixed> the common reference fields, naming B's records */
    public function steeringFields(?string $routeTable): array
    {
        $b = fn (string $t) => TenantWorld::rowId(TenantWorld::B, $t);
        $member = TenantWorld::userId('b_member');

        return [
            '_partition_context' => TenantWorld::B,
            'folder_id' => $b('folders'), 'parent_id' => $routeTable ? $b($routeTable) : $b('folders'), 'parent_task_id' => $b('tasks'),
            'person_id' => $b('people'), 'entity_id' => $b('entities'), 'event_id' => $b('events'), 'place_id' => $b('places'),
            'task_id' => $b('tasks'), 'note_id' => $b('notes'), 'file_id' => $b('files'), 'tag_id' => $b('tags'), 'budget_id' => $b('budgets'),
            'invoice_id' => $b('invoices'), 'investigation_id' => $b('investigations'), 'plan_id' => $b('event_plans'), 'room_id' => $b('chat_rooms'),
            'receipt_id' => $b('receipts'), 'prompt_id' => $b('prompts'), 'chain_id' => $b('prompt_chains'), 'bottle_id' => $b('bottles'),
            'ticket_id' => $b('support_tickets'), 'channel_id' => $b('youtube_channels'), 'category_id' => $b('budget_categories'),
            'user_id' => $member, 'user_ids' => [$member], 'recipient_id' => $member, 'recipient_ids' => [$member], 'recipients' => [$member],
            'shared_with_user_id' => $member, 'assignee_id' => $member, 'assigned_to' => $member, 'member_ids' => [$member],
            'participant_ids' => [$member], 'friend_id' => $member, 'blocked_id' => $member, 'target_user_id' => $member, 'to_user_id' => $member,
            'group_id' => TenantWorld::uuid('group|'.TenantWorld::B.'|members'),
            'tag_ids' => [$b('tags')], 'ids' => [$routeTable ? $b($routeTable) : $b('notes')], 'record_ids' => [$routeTable ? $b($routeTable) : $b('notes')],
            'entity_ids' => [$b('entities')], 'folder_ids' => [$b('folders')], 'file_ids' => [$b('files')], 'person_ids' => [$b('people')],
            'source_record_id' => $routeTable ? $b($routeTable) : $b('notes'), 'source_id' => $b('notes'), 'source_type' => 'notes',
            'target_id' => $b('notes'), 'target_type' => 'notes', 'related_id' => $b('notes'), 'related_type' => 'notes',
        ];
    }
}
