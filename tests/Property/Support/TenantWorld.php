<?php

namespace NewSolari\Core\Tests\Property\Support;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Security\AuthenticationMiddleware;
use NewSolari\Core\Security\CheckPermission;

/**
 * Two tenants for the IAM route sweeps (TenantIsolationPropertyTest, PermissionMatrixPropertyTest,
 * AdminActionPropertyTest): partitions A and B, each with
 *
 *  - users: a member (a group of its partition holding every permission a route checks, except
 *    partitions.admin), a partition admin (a group of its partition with partitions.admin), an
 *    inactive member; A also has a "cross admin" (home A, member of B's admin group) and one
 *    system user (home A);
 *  - every app enabled (PartitionAppService::initializeDefaults);
 *  - one row of EVERY table that has a partition_id column, and one row of every child table
 *    (no partition_id; it belongs to its parent through a foreign key column), built from the
 *    schema: each text column holds a marker unique to its partition, table and column (B's start
 *    with B_MARK), foreign keys point at the same partition's row of the referenced table, owners
 *    are the partition's member.
 *
 * Foreign keys are enforced on the test connection (SQLite and MySQL), and nothing here turns them
 * off: Schema::disableForeignKeyConstraints() does nothing on SQLite inside RefreshDatabase's
 * transaction, and PRAGMA defer_foreign_keys would put the check off to a commit that never comes.
 * So the world is built as the app would have to build it: tables in the order their declared
 * foreign keys give (Schema::getForeignKeys: PRAGMA foreign_key_list, information_schema), every
 * declared foreign key column naming a seeded parent of the same partition (its auto-increment id
 * where the key is one), and a second row of the parent ("sibling") where one row names two
 * different rows of the same table (a dependency, a connection between two nodes). A row that
 * still cannot be inserted is a seed failure, which the world test reports by table.
 *
 * Every id is a UUID (the routes' {id}, {userId}, ... patterns require one), derived from the
 * partition and the table, so a test can name B's row of any table without a lookup.
 *
 * snapshot() reads tables back; diff() says which changed rows are B's (a write that landed in
 * B), which are other rows that now name one of B's ids (a cross-tenant reference), and which
 * changed at all (a refused request must change nothing).
 */
final class TenantWorld
{
    public const A = 'aaaaaaaa-1a1a-4a1a-8a1a-00000000000a';

    public const B = 'bbbbbbbb-2b2b-4b2b-8b2b-00000000000b';

    /** Every text value seeded in B contains this (lowercase, ASCII: survives JSON, case folding). */
    public const B_MARK = 'qqbmk';

    public const A_MARK = 'qqamk';

    /** A whole B marker (B_MARK and six hex digits): a request that searches for B_MARK itself gets an echo, not a match. */
    public const B_MARKER_PATTERN = '/qqbmk[0-9a-f]{6}/i';

    /** Tables not seeded generically: the identity tables built by hand below, and instance-wide ones. */
    private const NOT_GENERIC = [
        'migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions',
        'identity_partitions', 'identity_users', 'groups', 'permissions', 'group_permissions',
        'identity_user_groups', 'identity_user_permissions', 'identity_user_partitions', 'partition_apps',
        // instance-wide registries and logs (no tenant's data)
        'core_modules', 'entity_type_registry', 'relationship_type_registry', 'websocket_channels',
        'bottles_data_repairs', 'stripe_webhook_events', 'revenuecat_webhook_events',
    ];

    /**
     * Tables whose changes are bookkeeping of the request itself, not data: a refused request may
     * write them (rate-limit counters, cached sessions). Nothing here holds tenant records.
     */
    public const BOOKKEEPING = ['cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions'];

    /** Column names that hold a user's id (besides *_user_id). */
    private const USER_COLUMNS = [
        'created_by', 'updated_by', 'deleted_by', 'user_id', 'owner_id', 'sender_id', 'recipient_id',
        'author_id', 'creator_id', 'assignee_id', 'assigned_to', 'resolved_by', 'requester_id',
        'addressee_id', 'blocker_id', 'blocked_id', 'shared_by', 'invited_by', 'reporter_id',
        'moderator_id', 'reviewer_id', 'uploaded_by', 'member_id', 'friend_id', 'enabled_by',
        'disabled_by', 'archived_by', 'banned_by', 'lifted_by', 'responder_id', 'participant_user_id',
        'reviewed_by', 'approved_by', 'actor_id', 'target_user_id', 'from_user_id', 'to_user_id',
        'scope_id', 'initiator_id', 'receiver_id', 'host_id', 'finder_id', 'responded_by',
    ];

    /** Text columns whose values are a vocabulary, not free text: null (nullable) or the default. */
    private const VOCABULARY = '/(^|_)(status|type|kind|mode|role|state|priority|visibility|format|level|frequency|interval|currency|locale|language|timezone|platform|provider|direction|permission|action|scope|channel|unit|method|mime|extension|algorithm|tier|rarity|category_type|period|plan|reason|source|severity|result|outcome|sentiment|style|theme|layout|size|shape|variant|environment|transport|driver|gateway)$/';

    /** @var array<string, array{0: string, 1: string, 2: bool, 3: mixed}> per table: column => [type_name, type, nullable, default] */
    private array $columns = [];

    /** @var array<string, array<string, string>> table => column => cast */
    private array $casts = [];

    /** @var array<string, array<string, list<string>>> table => column => the values its CHECK (SQLite) allows */
    private array $enums = [];

    /** @var array<string, list<string>> table => encrypted columns */
    private array $encrypted = [];

    /** @var array<string, array<string, array{0: string, 1: string}>> table => column => [parent table, parent column], single-column keys the schema declares */
    private array $foreignKeys = [];

    /** @var array<string, int> "partition|table" => the auto-increment id its seeded row got */
    private array $intIds = [];

    /** @var array<string, array<string, mixed>> "partition|table" => the seeded row */
    public array $seeded = [];

    /** @var array<string, string> table => why its row could not be seeded */
    public array $seedFailures = [];

    /** @var array<string, string> user key => record id */
    public array $users = [];

    /** @var array<string, true> every id that names something of B's */
    public array $bIds = [];

    /** @var array<string, true> every id that names something of A's */
    public array $aIds = [];

    /** @var list<string> every permission name a route checks */
    public array $routePermissions = [];

    /** @var array<string, array<string, string>> partition => group key => group id */
    public array $groups = [];

    public static function uuid(string $seed): string
    {
        $h = md5('pbt-iam:'.$seed);

        return sprintf('%s-%s-4%s-8%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 17, 3), substr($h, 20, 12));
    }

    public static function rowId(string $partition, string $table): string
    {
        return self::uuid($partition.'|'.$table);
    }

    public static function marker(string $partition, string $table, string $column): string
    {
        return ($partition === self::B ? self::B_MARK : self::A_MARK).substr(md5($table.'.'.$column), 0, 6);
    }

    public static function userId(string $key): string
    {
        return self::uuid('user|'.$key);
    }

    public static function other(string $partition): string
    {
        return $partition === self::A ? self::B : self::A;
    }

    // ------------------------------------------------------------------ seeding

    public function seed(): void
    {
        $this->loadSchema();
        $this->routePermissions = self::routePermissionNames();

        $this->seedIdentity();
        foreach ($this->seedOrder() as $table) {
            foreach ([self::A, self::B] as $p) {
                $this->seedRow($table, $p);
            }
        }

        foreach ($this->seeded as $key => $row) {
            [$p] = explode('|', $key, 2);
            foreach ($row as $column => $value) {
                if (is_string($value) && self::looksLikeId($value) && ($column === 'record_id' || $column === 'id')) {
                    $this->markId($p, $value);
                }
            }
        }
    }

    /** @return list<string> */
    public function genericTables(): array
    {
        $out = [];
        foreach (array_keys($this->columns) as $table) {
            if (! in_array($table, self::NOT_GENERIC, true)) {
                $out[] = $table;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * The generic tables, parents before children: a table comes after every other generic table
     * its declared foreign keys name (a key naming its own table is left out: that column is null,
     * a row is not its own parent). Ties go alphabetically; a cycle, if a migration ever makes one,
     * is broken alphabetically too and shows up as seed failures.
     *
     * @return list<string>
     */
    public function seedOrder(): array
    {
        $tables = $this->genericTables();
        $generic = array_flip($tables);
        $needs = [];
        foreach ($tables as $table) {
            $needs[$table] = [];
            foreach ($this->foreignKeys[$table] ?? [] as [$parent]) {
                if ($parent !== $table && isset($generic[$parent])) {
                    $needs[$table][$parent] = true;
                }
            }
        }
        $order = [];
        while ($needs !== []) {
            $ready = array_keys(array_filter($needs, fn (array $parents) => $parents === []));
            if ($ready === []) {
                $ready = [array_key_first($needs)];
            }
            sort($ready);
            foreach ($ready as $table) {
                $order[] = $table;
                unset($needs[$table]);
                foreach ($needs as $child => $parents) {
                    unset($needs[$child][$table]);
                }
            }
        }

        return $order;
    }

    /**
     * Declared foreign keys of seeded rows that name the other partition's row: none, or a
     * cross-tenant reference the sweep reports would be the seeder's own.
     *
     * @return list<string>
     */
    public function crossPartitionParents(): array
    {
        $out = [];
        foreach ($this->seeded as $key => $row) {
            [$p, $table] = explode('|', $key.'|', 3);
            $theirs = $p === self::B ? $this->aIds : $this->bIds;
            foreach ($this->foreignKeys[$table] ?? [] as $column => [$parent]) {
                $value = $row[$column] ?? null;
                if ((is_string($value) && isset($theirs[$value])) || (is_int($value) && $value !== ($this->intIds[$p.'|'.$parent] ?? $value))) {
                    $out[] = "{$key}.{$column} -> {$parent} ".var_export($value, true);
                }
            }
        }

        return $out;
    }

    public function foreignKeyCount(): int
    {
        return array_sum(array_map('count', $this->foreignKeys));
    }

    private function markId(string $p, string $id): void
    {
        if ($p === self::B) {
            $this->bIds[$id] = true;
        } else {
            $this->aIds[$id] = true;
        }
    }

    public function hasPartitionColumn(string $table): bool
    {
        return isset($this->columns[$table]['partition_id']);
    }

    /** @return list<string> */
    public function tables(): array
    {
        return array_keys($this->columns);
    }

    private function loadSchema(): void
    {
        foreach (Schema::getTables() as $t) {
            $name = $t['name'];
            if (str_starts_with($name, 'sqlite_')) {
                continue;
            }
            foreach (Schema::getColumns($name) as $c) {
                // a generated column (MySQL: push_subscriptions.endpoint_hash) takes no value
                if (($c['generation'] ?? null) !== null) {
                    continue;
                }
                $this->columns[$name][$c['name']] = [strtolower((string) $c['type_name']), strtolower((string) $c['type']), (bool) $c['nullable'], $c['default']];
            }
            foreach (Schema::getForeignKeys($name) as $fk) {
                if (count($fk['columns']) === 1 && count($fk['foreign_columns']) === 1) {
                    $this->foreignKeys[$name][$fk['columns'][0]] = [(string) $fk['foreign_table'], (string) $fk['foreign_columns'][0]];
                }
            }
            // SQLite has no enum type: Laravel writes `check ("col" in ('a', 'b'))`
            if (DB::getDriverName() === 'sqlite') {
                $sql = (string) DB::table('sqlite_master')->where('type', 'table')->where('name', $name)->value('sql');
                if (preg_match_all('/check\s*\(\s*"(\w+)"\s+in\s*\(([^)]*)\)\s*\)/i', $sql, $mm, PREG_SET_ORDER)) {
                    foreach ($mm as [, $column, $list]) {
                        preg_match_all("/'((?:[^']|'')*)'/", $list, $vals);
                        $this->enums[$name][$column] = $vals[1];
                    }
                }
            }
        }
        foreach (self::modelClasses() as $class) {
            try {
                /** @var Model $m */
                $m = new $class;
                $table = $m->getTable();
                $this->casts[$table] = array_merge($this->casts[$table] ?? [], $m->getCasts());
                if (property_exists($m, 'encrypted')) {
                    $rp = new \ReflectionProperty($m, 'encrypted');
                    $enc = $rp->getValue($m);
                    if (is_array($enc) && $enc !== []) {
                        $this->encrypted[$table] = array_values(array_unique(array_merge($this->encrypted[$table] ?? [], $enc)));
                    }
                }
            } catch (\Throwable) {
                // a model of a package this app cannot construct: its table is seeded from the schema alone
            }
        }
    }

    private function seedIdentity(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        foreach ([self::A => 'A', self::B => 'B'] as $p => $label) {
            DB::table('identity_partitions')->insert([
                'record_id' => $p, 'name' => 'PBT-IAM partition '.$label,
                'description' => self::marker($p, 'identity_partitions', 'description'),
                'is_active' => true, 'deleted' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->seeded[$p.'|identity_partitions'] = ['record_id' => $p];
        }

        // permissions: what the seeders create (as on an install), plus any a route checks
        \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => \Database\Seeders\AllPermissionsSeeder::class, '--force' => true]);
        foreach ([...$this->routePermissions, 'partitions.admin'] as $name) {
            if (! DB::table('permissions')->where('name', $name)->exists()) {
                DB::table('permissions')->insert([
                    'record_id' => self::uuid('perm|'.$name), 'name' => $name, 'permission_type' => 'plugin',
                    'entity_type' => explode('.', $name)[0], 'deleted' => false, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        // what the seeders assigned to groups is not part of this world
        DB::table('group_permissions')->delete();
        DB::table('identity_user_permissions')->delete();
        DB::table('identity_user_groups')->delete();

        $all = DB::table('permissions')->where('deleted', false)->pluck('record_id', 'name')->all();
        $adminPermission = $all['partitions.admin'];
        $memberPermissions = array_values(array_diff_key($all, ['partitions.admin' => true]));

        foreach ([self::A => 'a', self::B => 'b'] as $p => $l) {
            $this->groups[$p]['members'] = $this->group($p, 'members', $memberPermissions);
            $this->groups[$p]['admins'] = $this->group($p, 'admins', [$adminPermission, ...$memberPermissions]);

            $this->user("{$l}_member", $p, ['members']);
            $this->user("{$l}_admin", $p, ['admins']);
            $this->user("{$l}_inactive", $p, ['members'], active: false);
        }
        // a member of A who administers B (B's admin group): an admin of B only, nowhere else
        $this->user('a_cross_admin', self::A, ['members']);
        DB::table('identity_user_groups')->insert(['user_id' => self::userId('a_cross_admin'), 'group_id' => $this->groups[self::B]['admins']]);
        $this->user('system', self::A, [], system: true);

        app(\NewSolari\Core\Contracts\PartitionAppServiceContract::class)->initializeDefaults(self::A, true);
        app(\NewSolari\Core\Contracts\PartitionAppServiceContract::class)->initializeDefaults(self::B, true);
        foreach ([self::A, self::B] as $p) {
            foreach (DB::table('partition_apps')->where('partition_id', $p)->get() as $row) {
                $this->seeded[$p.'|partition_apps|'.$row->plugin_id] = (array) $row;
            }
        }
    }

    /** @param list<string> $permissionIds */
    private function group(string $p, string $key, array $permissionIds): string
    {
        $id = self::uuid("group|{$p}|{$key}");
        $now = now()->format('Y-m-d H:i:s');
        DB::table('groups')->insert([
            'record_id' => $id, 'name' => self::marker($p, 'groups', $key), 'description' => self::marker($p, 'groups', $key.'.description'),
            'is_active' => true, 'partition_id' => $p, 'deleted' => false, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach (array_chunk($permissionIds, 200) as $chunk) {
            DB::table('group_permissions')->insert(array_map(fn ($pid) => ['group_id' => $id, 'permission_id' => $pid], $chunk));
        }
        $this->markId($p, $id);
        $this->seeded[$p.'|groups|'.$key] = ['record_id' => $id];

        return $id;
    }

    /** @param list<string> $groups */
    private function user(string $key, string $p, array $groups, bool $active = true, bool $system = false): void
    {
        $id = self::userId($key);
        $now = now()->format('Y-m-d H:i:s');
        $mark = self::marker($p, 'identity_users', $key);
        $row = [
            'record_id' => $id, 'partition_id' => $p, 'username' => $mark.'user', 'email' => $mark.'@example.com',
            'password_hash' => bcrypt('pbt-iam-password'), 'first_name' => $mark.'first', 'last_name' => $mark.'last',
            'is_active' => $active, 'is_system_user' => $system, 'deleted' => false, 'created_at' => $now, 'updated_at' => $now,
        ];
        foreach (array_keys($row) as $column) {
            if (! isset($this->columns['identity_users'][$column])) {
                unset($row[$column]);
            }
        }
        if (isset($this->columns['identity_users']['password_required'])) {
            $row['password_required'] = true;
        }
        DB::table('identity_users')->insert($row);
        DB::table('identity_user_partitions')->insert(['user_id' => $id, 'partition_id' => $p]);
        foreach ($groups as $g) {
            DB::table('identity_user_groups')->insert(['user_id' => $id, 'group_id' => $this->groups[$p][$g]]);
        }
        $this->users[$key] = $id;
        $this->markId($p, $id);
        $this->seeded[$p.'|identity_users|'.$key] = $row;
    }

    private function seedRow(string $table, string $p): void
    {
        $row = $this->rowFor($table, $p);
        try {
            if (! array_key_exists('id', $row) && isset($this->columns[$table]['id'])) {
                // an auto-increment key: a child's foreign key names the id this row gets
                $this->intIds[$p.'|'.$table] = (int) DB::table($table)->insertGetId($row);
            } else {
                DB::table($table)->insert($row);
            }
            $this->seeded[$p.'|'.$table] = $row;
        } catch (\Throwable $e) {
            $this->seedFailures[$table] = substr($e->getMessage(), 0, 300);
        }
    }

    /**
     * The value of a declared foreign key column: the same partition's seeded parent (a user
     * column names the partition's member, a partition column the partition, a group the members
     * group); a key naming its own table is null (no row is its own parent). A parent that is not
     * part of this world (an instance-wide table) is any row it has.
     */
    private function parentValue(string $table, string $column, bool $nullable, string $p): mixed
    {
        [$parent, $parentColumn] = $this->foreignKeys[$table][$column];
        if ($parent === 'identity_users') {
            return self::userId($p === self::B ? 'b_member' : 'a_member');
        }
        if ($parent === 'identity_partitions') {
            return $p;
        }
        if ($parent === 'groups') {
            return $this->groups[$p]['members'] ?? null;
        }
        if ($parent === $table) {
            return $nullable ? null : self::rowId($p, $table);
        }
        $seeded = $this->seeded[$p.'|'.$parent] ?? null;
        if ($seeded !== null) {
            return $seeded[$parentColumn] ?? $this->intIds[$p.'|'.$parent] ?? null;
        }
        if (in_array($parent, $this->genericTables(), true)) {
            // its row failed (reported as that table's seed failure): this one will fail too
            return $nullable ? null : self::rowId($p, $parent);
        }
        if ($nullable) {
            return null;
        }

        return DB::table($parent)->value($parentColumn);
    }

    /**
     * A second row of $table in partition $p (its seeded row with another id and its markers
     * suffixed), for a row that names two different rows of $table. Seeding only.
     */
    private function sibling(string $table, string $p): ?string
    {
        $key = $p.'|'.$table.'|sibling';
        if (isset($this->seeded[$key])) {
            return $this->seeded[$key]['record_id'];
        }
        $row = $this->seeded[$p.'|'.$table] ?? null;
        if ($row === null || ! isset($row['record_id'])) {
            return null;
        }
        $row['record_id'] = self::uuid($p.'|'.$table.'|sibling');
        foreach ($row as $column => $value) {
            if ($column !== 'record_id' && is_string($value)) {
                $row[$column] = preg_replace('/(qq[ab]mk[0-9a-f]{6})/', '${1}s', $value) ?? $value;
            }
        }
        try {
            DB::table($table)->insert($row);
            $this->seeded[$key] = $row;

            return $row['record_id'];
        } catch (\Throwable $e) {
            $this->seedFailures[$table.' (sibling)'] = substr($e->getMessage(), 0, 300);

            return null;
        }
    }

    /** @return array<string, mixed> */
    public function rowFor(string $table, string $p): array
    {
        $row = [];
        $casts = $this->casts[$table] ?? [];
        $encrypted = $this->encrypted[$table] ?? [];
        foreach ($this->columns[$table] as $column => [$typeName, $type, $nullable, $default]) {
            $value = $this->valueFor($table, $column, $typeName, $type, $nullable, $default, $p, $casts[$column] ?? null);
            if ($value === '__omit__') {
                continue;
            }
            $cast = is_string($casts[$column] ?? null) ? $casts[$column] : '';
            if (is_string($value) && (in_array($column, $encrypted, true) || str_starts_with($cast, 'encrypted'))) {
                $value = Crypt::encryptString(str_contains($cast, 'array') || str_contains($cast, 'json') || str_contains($cast, 'collection') || str_contains($cast, 'object') ? '[]' : $value);
            }
            $row[$column] = $value;
        }

        // No row references itself, and no two columns name the same row (a folder that is its own
        // parent, a task that depends on itself: hierarchy walks would loop on what the API's
        // NotCircularReference rules never let in).
        $seen = [$row['record_id'] ?? null => true];
        foreach ($row as $column => $value) {
            if ($column === 'record_id' || $column === 'id' || $column === 'partition_id' || ! is_string($value) || ! self::looksLikeId($value)) {
                continue;
            }
            if (in_array($column, self::USER_COLUMNS, true) || str_ends_with($column, '_user_id')) {
                continue;
            }
            if (isset($seen[$value])) {
                $parent = $this->foreignKeys[$table][$column][0] ?? null;
                if ($this->columns[$table][$column][2] ?? false) {
                    $row[$column] = null;
                } elseif ($parent !== null) {
                    // a declared key must name a real row: the parent's second row
                    $row[$column] = $this->sibling($parent, $p) ?? $value;
                } else {
                    $row[$column] = self::uuid("{$p}|{$table}|{$column}|other");
                }
            } else {
                $seen[$value] = true;
            }
        }

        return $row;
    }

    private function valueFor(string $table, string $column, string $typeName, string $type, bool $nullable, mixed $default, string $p, mixed $cast): mixed
    {
        $isText = in_array($typeName, ['varchar', 'text', 'char', 'longtext', 'mediumtext', 'tinytext', 'string', 'enum', 'json', 'set'], true);
        $castName = is_string($cast) ? strtolower(explode(':', $cast)[0]) : '';
        $now = '2026-11-29 12:00:00';
        $defaultValue = is_string($default) ? trim($default, "'\"") : $default;
        if (is_string($defaultValue) && (str_contains(strtolower($defaultValue), 'current_timestamp') || strtolower($defaultValue) === 'null')) {
            $defaultValue = null;
        }

        if ($column === 'record_id') {
            return self::rowId($p, $table);
        }
        $isInteger = in_array($typeName, ['integer', 'int', 'bigint', 'smallint', 'mediumint'], true);
        if ($column === 'id' || ($column === 'archive_id' && $isInteger)) {
            return $isText ? self::rowId($p, $table) : '__omit__';
        }
        if ($column === 'partition_id') {
            return $p;
        }
        // a partition's own settings (registry scope 'partition', its id)
        if ($table === 'registry_settings' && $column === 'scope') {
            return 'partition';
        }
        if ($table === 'registry_settings' && $column === 'scope_id') {
            return $p;
        }
        // an enum (MySQL type, SQLite CHECK): its default, else its first value
        $allowed = $this->enums[$table][$column] ?? (preg_match("/^enum\\((.*)\\)$/", $type, $em) && preg_match_all("/'((?:[^']|'')*)'/", $em[1], $ev) ? $ev[1] : null);
        if ($allowed !== null && $allowed !== []) {
            return is_string($defaultValue) && in_array($defaultValue, $allowed, true) ? $defaultValue : $allowed[0];
        }
        if ($column === 'deleted' || $column === 'is_deleted') {
            return 0;
        }
        if (in_array($column, ['deleted_at', 'deleted_by', 'archived_at', 'expires_at', 'revoked_at', 'locked_until', 'banned_until'], true) && $nullable) {
            return null;
        }
        // a declared foreign key: the parent the schema names (enforced, so it must exist)
        if (isset($this->foreignKeys[$table][$column])) {
            return $this->parentValue($table, $column, $nullable, $p);
        }
        if ($isInteger && str_ends_with($column, '_id')) {
            return $nullable ? null : 1;
        }
        // states the API never makes: a key on an unencrypted note or file (is_encrypted is 0
        // below); a storage disk that is no configured disk
        if ($column === 'encryption_key' && $nullable) {
            return null;
        }
        if ($column === 'disk' || $column === 'storage_disk') {
            return 'local';
        }
        if (str_ends_with($column, '_at') || in_array($typeName, ['datetime', 'timestamp'], true) || in_array($castName, ['datetime', 'immutable_datetime', 'timestamp'], true)) {
            return $nullable && ! in_array($column, ['created_at', 'updated_at'], true) && ! str_contains($column, 'start') ? $now : $now;
        }
        if ($typeName === 'date' || in_array($castName, ['date', 'immutable_date'], true)) {
            return '2026-12-01';
        }
        if ($typeName === 'time') {
            return '12:00:00';
        }
        // a user
        if (in_array($column, self::USER_COLUMNS, true) || str_ends_with($column, '_user_id')) {
            if ($column === 'scope_id' && $table !== 'registry_settings') {
                return $nullable ? null : self::uuid('scope|'.$p);
            }

            return self::userId($p === self::B ? 'b_member' : 'a_member');
        }
        // another row: the same partition's row of the referenced table
        if ((str_ends_with($column, '_id') || $column === 'parent') && $column !== 'record_id') {
            $target = $this->referencedTable($table, $column);
            if ($target !== null) {
                return self::rowId($p, $target);
            }
            if (in_array($column, ['source_record_id', 'original_record_id', 'shareable_id', 'source_id', 'target_id', 'entity_id', 'related_id', 'subject_id', 'notifiable_id', 'item_id', 'record_ref_id'], true)) {
                return self::rowId($p, $table.'.'.$column);
            }
            if ($nullable) {
                return null;
            }

            return self::uuid("{$p}|{$table}|{$column}");
        }
        if ($castName === 'boolean' || $castName === 'bool' || $type === 'tinyint(1)' || $typeName === 'boolean' || $typeName === 'bool') {
            if (preg_match('/^is_(public|active|current|published|visible|enabled|approved|verified|available|listed|shared)$/', $column)) {
                return 1;
            }
            if (preg_match('/^(is_|has_)?(encrypted|archived|hidden|blocked|banned|flagged|spam|draft|private|locked|muted|anonymous|test|system|admin_only|read_only)$/', $column)) {
                return 0;
            }

            return is_numeric($defaultValue) ? (int) $defaultValue : 0;
        }
        if (in_array($typeName, ['integer', 'int', 'bigint', 'smallint', 'mediumint', 'tinyint'], true) || in_array($castName, ['integer', 'int'], true)) {
            return is_numeric($defaultValue) ? (int) $defaultValue : 1;
        }
        if (in_array($typeName, ['numeric', 'decimal', 'float', 'double', 'real'], true) || in_array($castName, ['float', 'double', 'decimal', 'real'], true)) {
            return is_numeric($defaultValue) ? $defaultValue : 1;
        }
        if (in_array($castName, ['array', 'json', 'object', 'collection', 'asarrayobject', 'ascollection'], true) || $typeName === 'json'
            || (is_string($cast) && (str_contains($cast, 'AsArrayObject') || str_contains($cast, 'AsCollection')))) {
            if (is_string($defaultValue) && $defaultValue !== '' && json_decode($defaultValue) !== null) {
                return $defaultValue;
            }

            return $nullable ? null : '[]';
        }
        if (is_string($cast) && enum_exists($cast)) {
            $cases = $cast::cases();
            $first = $cases[0] ?? null;

            return $first instanceof \BackedEnum ? $first->value : ($first?->name ?? null);
        }
        if ($typeName === 'blob' || $typeName === 'binary' || $typeName === 'varbinary') {
            return $nullable ? null : 'x';
        }
        if ($isText) {
            // MySQL enum: its first value
            if (preg_match("/^enum\\('([^']*)'/", $type, $m)) {
                return $defaultValue ?? $m[1];
            }
            $mark = self::marker($p, $table, $column);
            if (preg_match('/(^|_)email$/', $column) || $column === 'email') {
                return $mark.'@example.com';
            }
            if (preg_match('/(url|link|website|endpoint|webhook)$/', $column)) {
                return $nullable ? null : 'https://example.com/'.$mark;
            }
            if (preg_match('/(^|_)(path|file_path|storage_path|stored_path|thumbnail_path|preview_path)$/', $column)) {
                return 'files/'.$p.'/'.$mark.'.txt';
            }
            if (preg_match('/(^|_)(color|colour)$/', $column)) {
                return $nullable ? null : '#123456';
            }
            if (preg_match('/(^|_)(phone|phone_number|mobile)$/', $column)) {
                return '+15550100';
            }
            if (preg_match('/(^|_)(ip|ip_address)$/', $column)) {
                return '127.0.0.1';
            }
            if (preg_match('/(^|_)(hash|checksum|fingerprint|signature|token|token_hash|secret|key_hash|endpoint_hash)$/', $column)) {
                return substr(hash('sha256', $p.$table.$column), 0, 40);
            }
            if (preg_match('/(^|_)(emoji|reaction)$/', $column)) {
                return 'ok';
            }
            if (preg_match(self::VOCABULARY, $column)) {
                if ($defaultValue !== null) {
                    return $defaultValue;
                }
                if ($nullable) {
                    return null;
                }
            }
            if (preg_match('/^varchar\((\d+)\)$|^char\((\d+)\)$/', $type, $m)) {
                $len = (int) ($m[1] !== '' ? $m[1] : $m[2]);
                if ($len < strlen($mark)) {
                    return $defaultValue ?? substr('x'.$mark, 0, $len);
                }
            }

            return $mark;
        }

        return $defaultValue ?? ($nullable ? null : $this->fallbackFor($p, $table, $column));
    }

    private function fallbackFor(string $p, string $table, string $column): string
    {
        return self::marker($p, $table, $column);
    }

    /**
     * The table a foreign key column names: the one whose name ends with the column's base in the
     * plural (plan_id -> event_plans from event_plan_nodes), preferring the longest shared prefix.
     */
    public function referencedTable(string $table, string $column): ?string
    {
        $base = preg_replace('/_id$/', '', $column) ?? $column;
        $explicit = [
            'parent_task_id' => 'tasks', 'dependent_task_id' => 'tasks', 'parent_id' => $table, 'room_id' => 'chat_rooms',
            'chain_id' => 'prompt_chains', 'message_id' => str_starts_with($table, 'chat_') ? 'chat_messages' : (str_starts_with($table, 'pen_pal') ? 'pen_pal_messages' : 'private_messages'),
            'ticket_id' => 'support_tickets', 'plan_id' => str_starts_with($table, 'seat_') ? 'seat_plans' : (str_starts_with($table, 'community_') ? 'community_plans' : 'event_plans'),
            'channel_id' => 'youtube_channels', 'video_id' => 'youtube_videos', 'design_id' => null, 'bottle_id' => 'bottles',
            'connection_id' => str_starts_with($table, 'pen_pal') ? 'pen_pal_connections' : null,
            'challenge_id' => 'pen_pal_challenges', 'achievement_id' => 'achievements', 'receipt_id' => 'receipts',
            'invoice_id' => 'invoices', 'budget_id' => 'budgets', 'category_id' => str_starts_with($table, 'budget') ? 'budget_categories' : null,
            'table_id' => 'seat_tables', 'node_id' => str_starts_with($table, 'investigation') ? 'investigation_nodes' : 'event_plan_nodes',
            'investigation_id' => 'investigations', 'folder_id' => 'folders', 'file_id' => 'files', 'person_id' => 'people',
            'entity_id' => 'entities', 'event_id' => 'events', 'task_id' => 'tasks', 'note_id' => 'notes', 'news_id' => 'news',
            'prompt_id' => 'prompts', 'version_id' => 'prompt_versions', 'place_id' => 'places', 'tag_id' => 'tags',
            'group_id' => null, 'permission_id' => null, 'pattern_id' => 'recurring_event_patterns', 'proposal_id' => 'community_proposals',
            'seasonal_event_id' => 'seasonal_events', 'theme_id' => 'bottle_weekly_themes', 'run_id' => 'bottle_distribution_runs',
            'subscription_id' => null, 'line_item_id' => null, 'execution_id' => 'prompt_chain_executions', 'response_id' => 'prompt_responses',
            'source_record_id' => null, 'original_record_id' => null, 'archive_id' => null,
        ];
        if (array_key_exists($column, $explicit)) {
            $t = $explicit[$column];

            return $t !== null && isset($this->columns[$t]) ? $t : null;
        }
        $plural = \Illuminate\Support\Str::plural($base);
        $best = null;
        $bestScore = -1;
        foreach (array_keys($this->columns) as $candidate) {
            if (str_ends_with($candidate, '_archive')) {
                continue;
            }
            if ($candidate === $plural || str_ends_with($candidate, '_'.$plural) || $candidate === $base) {
                $score = strlen(self::commonPrefix($candidate, $table));
                if ($score > $bestScore) {
                    $best = $candidate;
                    $bestScore = $score;
                }
            }
        }

        return $best;
    }

    private static function commonPrefix(string $a, string $b): string
    {
        $n = min(strlen($a), strlen($b));
        $i = 0;
        while ($i < $n && $a[$i] === $b[$i]) {
            $i++;
        }

        return substr($a, 0, $i);
    }

    public static function looksLikeId(string $v): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $v);
    }

    // ------------------------------------------------------------------ snapshots

    /**
     * Rows of the given tables (all of them by default), keyed by table and a row key.
     *
     * @param  list<string>|null  $tables
     * @return array<string, array<string, string>>
     */
    public function snapshot(?array $tables = null): array
    {
        $out = [];
        foreach ($tables ?? array_keys($this->columns) as $table) {
            if (! isset($this->columns[$table]) || in_array($table, self::BOOKKEEPING, true)) {
                continue;
            }
            $rows = [];
            foreach (DB::table($table)->get() as $i => $row) {
                $row = (array) $row;
                ksort($row);
                $key = isset($row['record_id']) ? (string) $row['record_id'] : (isset($row['id']) ? (string) $row['id'] : md5(json_encode($row)));
                $rows[$key] = json_encode($row);
            }
            $out[$table] = $rows;
        }

        return $out;
    }

    /** Is this stored row (JSON) B's? partition_id B, or (no partition column) naming one of B's ids. */
    public function isBRow(string $table, string $json): bool
    {
        $row = json_decode($json, true);
        if ($this->hasPartitionColumn($table)) {
            return ($row['partition_id'] ?? null) === self::B;
        }
        if ($table === 'identity_partitions') {
            return ($row['record_id'] ?? null) === self::B;
        }
        foreach ($row as $value) {
            if (is_string($value) && isset($this->bIds[$value])) {
                return true;
            }
        }

        return false;
    }

    /** B's ids a stored row (JSON) names in any column. @return list<string> */
    public function bIdsIn(string $json): array
    {
        $found = [];
        foreach (json_decode($json, true) as $column => $value) {
            if (is_string($value) && isset($this->bIds[$value])) {
                $found[] = "{$column}={$value}";
            }
            if (is_string($value) && str_contains($value, self::B)) {
                $found[] = "{$column}~B";
            }
        }

        return $found;
    }

    /**
     * What changed between two snapshots: [table, key, before|null, after|null] per changed row.
     *
     * @param  array<string, array<string, string>>  $before
     * @param  array<string, array<string, string>>  $after
     * @return list<array{0: string, 1: string, 2: ?string, 3: ?string}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $table => $rows) {
            $old = $before[$table] ?? [];
            foreach ($rows as $key => $json) {
                if (! array_key_exists($key, $old)) {
                    $changes[] = [$table, $key, null, $json];
                } elseif ($old[$key] !== $json) {
                    $changes[] = [$table, $key, $old[$key], $json];
                }
            }
            foreach ($old as $key => $json) {
                if (! array_key_exists($key, $rows)) {
                    $changes[] = [$table, $key, $json, null];
                }
            }
        }

        return $changes;
    }

    // ------------------------------------------------------------------ routes

    /** @return list<string> every permission:<name> a route checks */
    public static function routePermissionNames(): array
    {
        $names = [];
        foreach (app(Router::class)->getRoutes()->getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $m) {
                if (is_string($m) && str_starts_with($m, 'permission:')) {
                    $names[substr($m, 11)] = true;
                }
            }
        }
        ksort($names);

        return array_keys($names);
    }

    /**
     * Every authenticated route: "METHOD uri" => [route, method, middleware aliases,
     * permission|null, partition-app plugin|null], from core's live router and the route
     * inventory (verification/smt/inventory/routes/core.json, `route:list` of the running core:
     * refresh.sh). A route counts as authenticated when either has AuthenticationMiddleware on it,
     * and keeps the inventory's permission and app where the code has none: a route that loses
     * its auth or permission middleware stays in the sweeps (and fails them) instead of dropping
     * out of a list the code itself produces.
     *
     * @return array<string, array{route: Route, method: string, uri: string, permission: ?string, app: ?string, middleware: list<string>}>
     */
    public static function authenticatedRoutes(): array
    {
        app()->make(HttpKernel::class); // gives the router bootstrap/app.php's aliases
        $router = app(Router::class);
        $inventory = self::inventoryRoutes();
        $out = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $resolved = [];
            foreach ($router->gatherRouteMiddleware($route) as $m) {
                if (is_string($m)) {
                    $resolved[] = explode(':', $m, 2)[0];
                }
            }
            $methods = array_values(array_diff($route->methods(), ['HEAD']));
            $method = $methods[0];
            $key = $method.' '.$route->uri();
            $listed = $inventory[$key] ?? null;
            if (! in_array(AuthenticationMiddleware::class, $resolved, true) && ! ($listed['auth'] ?? false)) {
                continue;
            }
            $aliases = array_values(array_filter($route->gatherMiddleware(), 'is_string'));
            $permission = null;
            $app = null;
            foreach ($aliases as $m) {
                if (str_starts_with($m, 'permission:')) {
                    $permission = substr($m, 11);
                }
                if (str_starts_with($m, 'partition.app:')) {
                    $app = substr($m, 14);
                }
            }
            $out[$key] = ['route' => $route, 'method' => $method, 'uri' => $route->uri(),
                'permission' => $permission ?? ($listed['permission'] ?? null), 'app' => $app ?? ($listed['app'] ?? null), 'middleware' => $aliases];
        }
        ksort($out);

        return $out;
    }

    /**
     * core's routes as the inventory lists them: "METHOD uri" => [auth, permission, app]. Empty
     * when the inventory is not there.
     *
     * @return array<string, array{auth: bool, permission: ?string, app: ?string}>
     */
    public static function inventoryRoutes(): array
    {
        $file = base_path('../verification/smt/inventory/routes/core.json');
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $out = [];
        foreach (is_array($data) ? ($data['routes'] ?? []) : [] as $route) {
            $methods = array_values(array_diff($route['methods'] ?? [], ['HEAD']));
            if ($methods === []) {
                continue;
            }
            $entry = ['auth' => false, 'permission' => null, 'app' => null];
            foreach ($route['middleware'] ?? [] as $m) {
                $entry['auth'] = $entry['auth'] || $m === 'auth.api';
                if (str_starts_with($m, 'permission:')) {
                    $entry['permission'] = substr($m, 11);
                }
                if (str_starts_with($m, 'partition.app:')) {
                    $entry['app'] = substr($m, 14);
                }
            }
            $out[$methods[0].' '.$route['uri']] = $entry;
        }

        return $out;
    }

    /**
     * The table a route works on: its last {param}'s (or, without one, its last literal
     * segment's) table. Null when none is recognised.
     */
    public function routeTable(string $uri): ?string
    {
        $segments = explode('/', $uri);
        $params = [];
        foreach ($segments as $i => $s) {
            if (preg_match('/^\{(\w+)\??\}$/', $s, $m)) {
                $params[] = [$i, $m[1]];
            }
        }
        if ($params !== []) {
            [$i, $name] = end($params);
            $t = $this->paramTable($uri, $name, $i);
            if ($t !== null) {
                return $t;
            }
        }
        for ($i = count($segments) - 1; $i >= 1; $i--) {
            if (str_contains($segments[$i], '{')) {
                continue;
            }
            $t = $this->segmentTable($segments, $i);
            if ($t !== null) {
                return $t;
            }
        }

        return null;
    }

    /** The table a route parameter names an id of (null: not a table's id). */
    public function paramTable(string $uri, string $name, ?int $position = null): ?string
    {
        $segments = explode('/', $uri);
        if ($position === null) {
            foreach ($segments as $i => $s) {
                if ($s === '{'.$name.'}' || $s === '{'.$name.'?}') {
                    $position = $i;
                }
            }
        }
        $fixed = [
            'userId' => 'identity_users', 'partitionId' => 'identity_partitions', 'groupId' => 'groups', 'permissionId' => 'permissions',
            'edge_id' => 'friend_edges', 'block_id' => 'user_blocks', 'roomId' => 'chat_rooms', 'messageId' => null, 'entityId' => null,
        ];
        if (array_key_exists($name, $fixed)) {
            if ($name === 'messageId') {
                return str_contains($uri, '/chat/') ? 'chat_messages' : (str_contains($uri, 'pen-pal') ? 'pen_pal_messages' : 'private_messages');
            }
            if ($name === 'entityId') {
                return null; // shares: the entity type segment decides (see fill)
            }

            return $fixed[$name];
        }
        if ($name === 'id' && $position !== null) {
            // the literal segment before it: api/notes/{id}, api/event-plans/{planId}/nodes/{id}
            for ($i = $position - 1; $i >= 1; $i--) {
                if (! str_contains($segments[$i], '{')) {
                    return $this->segmentTable($segments, $i);
                }
            }

            return null;
        }
        $snake = \Illuminate\Support\Str::snake(preg_replace('/Id$/', '', $name) ?? $name);
        $guess = $this->referencedTable($this->segmentTable($segments, 1) ?? '', $snake.'_id');
        if ($guess !== null) {
            return $guess;
        }

        return null;
    }

    /** @param list<string> $segments */
    private function segmentTable(array $segments, int $i): ?string
    {
        $module = $segments[1] ?? '';
        $s = str_replace('-', '_', $segments[$i]);
        $mod = str_replace('-', '_', $module);
        $special = [
            'users' => 'identity_users', 'partitions' => 'identity_partitions', 'event_plans' => 'event_plans', 'support' => 'support_tickets',
            'tickets' => 'support_tickets', 'faq' => 'support_faq', 'feedback' => 'support_feedback', 'policies' => 'support_policies',
            'chat' => 'chat_rooms', 'rooms' => 'chat_rooms', 'friends' => 'friend_edges', 'user_blocks' => 'user_blocks', 'push' => 'push_subscriptions',
            'registry' => 'registry_settings', 'settings' => $mod === 'registry' ? 'registry_settings' : null, 'youtube_transcripts' => 'youtube_videos',
            'videos' => 'youtube_videos', 'channels' => 'youtube_channels', 'stripe' => 'stripe_subscriptions', 'soft_ban' => 'user_soft_bans',
            'notifications' => 'notifications', 'shares' => 'record_shares', 'apps' => 'partition_apps', 'items' => $mod === 'budgets' ? 'budget_items' : null,
            'categories' => $mod === 'budgets' ? 'budget_categories' : null, 'nodes' => $mod === 'investigations' ? 'investigation_nodes' : 'event_plan_nodes',
            'connections' => $mod === 'investigations' ? 'investigation_connections' : ($mod === 'bottles' ? 'pen_pal_connections' : 'event_plan_connections'),
            'drawings' => $mod === 'investigations' ? 'investigation_drawings' : 'event_plan_drawings', 'responses' => $mod === 'support' ? 'support_ticket_responses' : 'prompt_responses',
            'versions' => $mod === 'files' ? 'file_versions' : 'prompt_versions', 'executions' => 'prompt_chain_executions', 'steps' => 'prompt_chain_steps',
            'line_items' => $mod === 'receipts' ? 'receipt_line_items' : 'invoice_line_items', 'payments' => 'invoice_payments', 'checklists' => 'task_checklists',
            'dependencies' => 'task_dependencies', 'addresses' => $mod === 'people' ? 'person_addresses' : 'entity_addresses', 'contacts' => 'entity_contacts',
            'emails' => 'person_emails', 'phones' => 'person_phones', 'participants' => 'event_participants', 'patterns' => 'recurring_event_patterns',
            'seat_plans' => 'seat_plans', 'tables' => 'seat_tables', 'assignments' => 'seat_assignments', 'members' => 'chat_room_members',
            'prompt_chains' => 'prompt_chains', 'messages' => $mod === 'chat' ? 'chat_messages' : ($mod === 'bottles' ? 'pen_pal_messages' : 'private_messages'),
            'designs' => 'bottle_designs', 'gift_codes' => 'bottle_gift_codes', 'shelves' => 'bottle_shelves', 'challenges' => 'pen_pal_challenges',
            'achievements' => 'achievements', 'proposals' => 'community_proposals', 'resources' => 'mental_health_resources', 'moderation' => 'moderation_queue',
            'seasonal_events' => 'seasonal_events', 'prompts' => $mod === 'bottles' ? 'bottle_prompts' : 'prompts', 'tide' => 'tide_schedules',
            'pen_pals' => 'pen_pal_connections', 'leaderboard' => 'bottle_leaderboard_cache', 'themes' => 'bottle_weekly_themes',
            'groups' => 'groups', 'permissions' => 'permissions', 'banners' => 'login_banners',
        ];
        if (array_key_exists($s, $special) && $special[$s] !== null && isset($this->columns[$special[$s]])) {
            return $special[$s];
        }
        foreach ([$s, $mod.'_'.$s, \Illuminate\Support\Str::singular($mod).'_'.$s, $mod] as $candidate) {
            if ($candidate !== '' && isset($this->columns[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ models

    /** @return list<class-string<Model>> every concrete Eloquent model in the NewSolari packages and the app */
    public static function modelClasses(): array
    {
        $loader = require base_path('vendor/autoload.php');
        $found = [];
        foreach ($loader->getPrefixesPsr4() as $prefix => $dirs) {
            if (! str_starts_with($prefix, 'NewSolari\\') && $prefix !== 'App\\') {
                continue;
            }
            foreach ($dirs as $dir) {
                $dir = realpath($dir);
                if ($dir === false || str_contains($dir, '/database') || str_contains($dir, '/tests')) {
                    continue;
                }
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
                foreach ($files as $file) {
                    if ($file->getExtension() !== 'php' || ! str_contains($file->getPathname(), '/Models/')) {
                        continue;
                    }
                    $relative = substr($file->getPathname(), strlen($dir) + 1, -4);
                    $class = $prefix.str_replace('/', '\\', $relative);
                    try {
                        if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new \ReflectionClass($class))->isAbstract()) {
                            $found[$class] = true;
                        }
                    } catch (\Throwable) {
                        continue;
                    }
                }
            }
        }
        ksort($found);

        return array_keys($found);
    }
}
