<?php

namespace NewSolari\Core\Tests\Property;

require_once __DIR__.'/Support/PropertyTestCase.php';

use Carbon\Carbon;
use Eris\Generator;
use Eris\Generators;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use NewSolari\Core\Contracts\ConstrainsRecordAccess;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Core\Validation\ReadableRecord;
use NewSolari\Core\Validation\UnlessUnchanged;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;

/**
 * Record-level access, four ways that must agree, over generated users, records and shares:
 *
 *  - each plugin's own checkDataAccess($record, $user, 'read'|'update') (MiniAppBase /
 *    MetaAppBase and overrides: BlockNotePlugin), for every type the relationship routes serve;
 *  - RecordAccess::canRead / canUpdate (relationship ends, ReadableRecord, meta-app linked
 *    entities: code that holds the record but not its plugin), including the model's own
 *    ConstrainsRecordAccess rule;
 *  - RecordAccess::canReadRow on the same record as a raw row (ReadableRecord::table), given the
 *    table's aliases in either order or only one of them: canRead without the model's rule;
 *  - an independent model of the documented rules (RecordAccess's docblock): a system user may do
 *    anything; anyone else only in their own partition, and there as partition admin, owner, for
 *    reading a public record, or through a live share (not deleted, not expired; any share grants
 *    read, a write share grants update) stored under the record's morph class; an old blocknote
 *    version (is_current false) is readable by its owner, partition admins and system users only;
 *    a deleted record is no one's, system users included. Plugins never meet a deleted record
 *    (their lookups filter it), so for one the plugin comparison is left out.
 *
 * Found 2026-11-29: canReadRow counted a share stored under any alias it was given, so a share
 * under the plural alias ('notes') passed the row check while every plugin and canRead refused
 * it (a_share_under_another_alias_grants_nothing_on_a_raw_row_either); and canRead / canUpdate /
 * canReadRow granted a deleted record (a_deleted_record_is_no_ones).
 *
 * Then ReadableRecord (a foreign key in a request) accepts exactly the ids of records that are in
 * the request's partition (or the caller's home partition with alsoInHomePartition()), not
 * deleted, and readable per RecordAccess (ownedBy() columns, where() conditions); and
 * UnlessUnchanged skips its rules exactly when the sent id is the stored one.
 *
 * Users: system user (home P1 and P2), partition admin, owner, another member, an inactive
 * member, a P1 member who administers P2, a P2 member and a P2 admin. Records: P1 / P2 / no
 * partition, any owner (or none, or a deleted user), is_public / is_current / deleted in every raw
 * form a database driver returns (bool, int, '0'/'1', null). Shares: none or several, for any
 * user, read / write / other permission strings, expired (also by one second), due exactly now,
 * revoked, under the canonical morph alias, the plural alias, the class name or another type's
 * alias, on this record or another.
 */
class RecordAccessPropertyTest extends PropertyTestCase
{
    use RefreshDatabase;

    private const P1 = 'part-pbt-ra-0000-0000-000000000001';

    private const P2 = 'part-pbt-ra-0000-0000-000000000002';

    private const NOW = '2026-11-29 12:00:00';

    private const RECORD_ID = 'pbt-ra-record-0000-000000000001';

    private const OTHER_RECORD_ID = 'pbt-ra-record-0000-000000000002';

    /** a user id that no longer exists */
    private const GONE = 'pbt-ra-user-gone-0000-000000000000';

    /** type => [plugin class, model class]: every type the relationship routes serve */
    private const TYPES = [
        'notes' => [\NewSolari\Notes\NotesPlugin::class, \NewSolari\Notes\Models\Note::class],
        'people' => [\NewSolari\People\PeoplePlugin::class, \NewSolari\People\Models\Person::class],
        'places' => [\NewSolari\Places\PlacesPlugin::class, \NewSolari\Places\Models\Place::class],
        'events' => [\NewSolari\Events\EventsPlugin::class, \NewSolari\Events\Models\Event::class],
        'entities' => [\NewSolari\Entities\EntitiesPlugin::class, \NewSolari\Entities\Models\Entity::class],
        'tasks' => [\NewSolari\Tasks\TasksPlugin::class, \NewSolari\Tasks\Models\Task::class],
        'files' => [\NewSolari\Files\FilesPlugin::class, \NewSolari\Files\Models\File::class],
        'folders' => [\NewSolari\Folders\FoldersPlugin::class, \NewSolari\Folders\Models\Folder::class],
        'blocknotes' => [\NewSolari\BlockNotes\BlockNotePlugin::class, \NewSolari\BlockNotes\Models\BlockNote::class],
        'receipts' => [\NewSolari\Receipts\ReceiptsPlugin::class, \NewSolari\Receipts\Models\Receipt::class],
        'prompts' => [\NewSolari\Prompts\PromptsPlugin::class, \NewSolari\Prompts\Models\Prompt::class],
        'hypotheses' => [\NewSolari\Hypotheses\HypothesesPlugin::class, \NewSolari\Hypotheses\Models\Hypothesis::class],
        'motives' => [\NewSolari\Motives\MotivesPlugin::class, \NewSolari\Motives\Models\Motive::class],
        'reference-materials' => [\NewSolari\ReferenceMaterials\ReferenceMaterialsPlugin::class, \NewSolari\ReferenceMaterials\Models\ReferenceMaterial::class],
        'inventory-objects' => [\NewSolari\InventoryObjects\InventoryObjectsPlugin::class, \NewSolari\InventoryObjects\Models\InventoryObject::class],
        // also served by RelationshipControllerTrait
        'budgets' => [\NewSolari\Budgets\BudgetsPlugin::class, \NewSolari\Budgets\Models\Budget::class],
        'invoices' => [\NewSolari\Invoices\InvoicesPlugin::class, \NewSolari\Invoices\Models\Invoice::class],
        'investigations' => [\NewSolari\Investigations\InvestigationsPlugin::class, \NewSolari\Investigations\Models\Investigation::class],
        'event-planning' => [\NewSolari\EventPlanning\EventPlanningPlugin::class, \NewSolari\EventPlanning\Models\EventPlan::class],
    ];

    /** user key => [home partition, system user, partitions it administers, active] */
    private const USERS = [
        'system' => [self::P1, true, [], true],
        'system_p2' => [self::P2, true, [], true],
        'admin' => [self::P1, false, [self::P1], true],
        'owner' => [self::P1, false, [], true],
        'member' => [self::P1, false, [], true],
        'inactive' => [self::P1, false, [], false],
        'cross_admin' => [self::P1, false, [self::P2], true], // a P1 member in P2's admin group
        'outsider' => [self::P2, false, [], true],
        'outside_admin' => [self::P2, false, [self::P2], true],
    ];

    /** raw boolean values as drivers return them (sqlite/mysqlnd ints, PDO strings, casts) */
    private const RAW_BOOLS = [false, true, 0, 1, '0', '1', null];

    /** @var array<string, IdentityUser> */
    private array $users = [];

    /** @var array<string, object> */
    private array $plugins = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW));

        IdentityPartition::create(['record_id' => self::P1, 'name' => 'PBT One']);
        IdentityPartition::create(['record_id' => self::P2, 'name' => 'PBT Two']);
        $permission = Permission::create(['record_id' => 'perm-pbt-ra-partitions-admin', 'name' => 'partitions.admin',
            'permission_type' => 'system', 'entity_type' => 'partitions']);
        $groups = [];
        foreach ([self::P1, self::P2] as $partition) {
            $groups[$partition] = Group::create(['record_id' => 'group-pbt-ra-admins-'.substr($partition, -1),
                'name' => 'Admins '.substr($partition, -1), 'partition_id' => $partition, 'is_active' => true]);
            $groups[$partition]->assignPermission($permission->record_id);
        }

        foreach (self::USERS as $key => [$home, $system, $adminOf, $active]) {
            $user = IdentityUser::create([
                'record_id' => self::userId($key), 'partition_id' => $home, 'username' => 'pbt_ra_'.$key,
                'email' => "pbt_ra_{$key}@example.com", 'password_hash' => 'password', 'is_active' => $active,
            ]);
            if ($system) {
                $user->setSystemUser(true);
            }
            foreach ($adminOf as $partition) {
                $groups[$partition]->addUser($user->record_id);
            }
            $user->load('groups.permissions');
            $this->users[$key] = $user;
        }

        // a user that no longer exists: a deleted account (the row stays, soft-deleted, so the
        // shares made to it satisfy record_shares' foreign keys to identity_users, which the test
        // database enforces since 2026-11-30 on SQLite and MySQL alike; no lookup finds it)
        IdentityUser::create([
            'record_id' => self::GONE, 'partition_id' => self::P1, 'username' => 'pbt_ra_gone',
            'email' => 'pbt_ra_gone@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        DB::table('identity_users')->where('record_id', self::GONE)->update(['deleted' => true]);

        foreach (self::TYPES as $type => [$pluginClass]) {
            $this->plugins[$type] = new $pluginClass;
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private static function userId(string $key): string
    {
        return 'pbt-ra-user-'.str_pad($key, 23, '-');
    }

    // ---------------------------------------------------------------- property 1

    #[Test]
    public function record_access_agrees_with_every_plugins_check_data_access(): void
    {
        $this->assertSame(0, DB::table('record_shares')->count());
        $this->property(150)
            ->forAll(self::asker(), self::recordSpec(), self::shares(), Generators::elements(['aliases', 'reversed', 'plural', 'canonical']))
            ->then(function (string $userKey, array $spec, array $shares, string $rowTypes): void {
                $shares = self::forAsker($shares, $userKey);
                $user = $this->users[$userKey];
                foreach (self::TYPES as $type => [, $modelClass]) {
                    $record = (new $modelClass)->newFromBuilder(self::attributes($type, $spec));
                    $this->insertShares($record, $shares);
                    // the read rules on the raw row (ReadableRecord::table), no model rule
                    $types = self::rowTypes($record, $rowTypes);
                    $seen = [];
                    foreach (['read', 'update'] as $action) {
                        $seen[$action] = [
                            $this->plugins[$type]->checkDataAccess($record, $user, $action),
                            $action === 'read' ? RecordAccess::canRead($record, $user) : RecordAccess::canUpdate($record, $user),
                            $action === 'read' ? RecordAccess::canReadRow($record->getAttributes(), $types, $user) : null,
                            ! $record instanceof ConstrainsRecordAccess || $record->allowsRecordAccess($user, $action),
                            // a file also names its owner in uploaded_by (ReadableRecord's ownedBy())
                            $type !== 'files' ? null : ($action === 'read'
                                ? [RecordAccess::canRead($record, $user, ['uploaded_by', 'created_by']), RecordAccess::canReadRow($record->getAttributes(), $types, $user, ['uploaded_by'])]
                                : [RecordAccess::canUpdate($record, $user, ['uploaded_by', 'created_by']), null]),
                        ];
                    }
                    DB::table('record_shares')->delete();

                    foreach ($seen as $action => [$plugin, $access, $row, $modelAllows, $byUploader]) {
                        $case = "{$type}: {$userKey} {$action}s record ".self::show($spec).' with shares '.self::show($shares);
                        $documented = self::documented($type, $record, $spec, $shares, $userKey, $action);
                        if (! self::isDeleted($spec)) {
                            $this->assertSame($plugin, $access, "RecordAccess disagrees with {$type}'s checkDataAccess ("
                                .var_export($plugin, true).") — {$case}");
                        }
                        $this->assertSame($documented, $access, 'RecordAccess disagrees with the documented rules ('
                            .var_export($documented, true).") — {$case}");
                        if ($access) {
                            $this->assertTrue($modelAllows, "the model's rule only takes access away — {$case}");
                        }
                        if ($row !== null) {
                            $case .= ', row types '.self::show($types);
                            $rowDocumented = self::documented($type, $record, $spec, $shares, $userKey, $action, false);
                            $this->assertSame($rowDocumented, $row, 'canReadRow disagrees with the documented rules ('
                                .var_export($rowDocumented, true).") — {$case}");
                            $this->assertSame($row && $modelAllows, $access, "canRead disagrees with canReadRow and the model's rule — {$case}");
                        }
                        if ($byUploader !== null) {
                            [$byEither, $rowByUploader] = $byUploader;
                            $this->assertSame(self::documented($type, $record, $spec, $shares, $userKey, $action, true, ['uploaded_by', 'created_by']), $byEither,
                                "RecordAccess with owner columns uploaded_by, created_by — {$case}");
                            if ($rowByUploader !== null) {
                                $this->assertSame(self::documented($type, $record, $spec, $shares, $userKey, $action, false, ['uploaded_by']), $rowByUploader,
                                    "canReadRow with owner column uploaded_by — {$case}");
                            }
                        }
                    }
                }
            });
    }

    /**
     * Found by the property above (2026-11-29), shrunk: a member's live write share of a private
     * note of the system user's, stored under the plural alias 'notes'. Every plugin and canRead
     * refuse it (Shareable::userHasShareAccess compares the morph class 'note' alone; shareWith()
     * stores only that), but canReadRow counted a share under any alias it was given, so
     * ReadableRecord::table accepted the record.
     */
    #[Test]
    public function a_share_under_another_alias_grants_nothing_on_a_raw_row_either(): void
    {
        $member = $this->users['member'];
        foreach (['plural' => false, 'class' => false, 'other_type' => false, 'canonical' => true] as $aliasKind => $grants) {
            $note = (new \NewSolari\Notes\Models\Note)->newFromBuilder(self::attributes('notes', [self::P1, 'system', 0, 1, 0]));
            $this->insertShares($note, [['member', 'write', 'none', false, $aliasKind, 'this']]);
            $case = 'share under '.self::alias($note, $aliasKind);
            $this->assertSame($grants, $this->plugins['notes']->checkDataAccess($note, $member, 'read'), "plugin read: {$case}");
            $this->assertSame($grants, $this->plugins['notes']->checkDataAccess($note, $member, 'update'), "plugin update: {$case}");
            $this->assertSame($grants, RecordAccess::canRead($note, $member), "canRead: {$case}");
            $this->assertSame($grants, RecordAccess::canUpdate($note, $member), "canUpdate: {$case}");
            foreach ([['note', 'notes'], ['notes', 'note'], ['notes'], ['note']] as $types) {
                $this->assertSame($grants, RecordAccess::canReadRow($note->getAttributes(), $types, $member),
                    'canReadRow '.self::show($types).": {$case}");
            }
            DB::table('record_shares')->delete();
        }
    }

    /**
     * The same shrunk record, deleted (as the property first shrank it): canRead and canUpdate
     * granted it to the member through her live write share, and to its owner, an admin and a
     * system user. A deleted record is no one's (RecordAccess's docblock); it is live again when
     * `deleted` is any of the raw "no" forms.
     */
    #[Test]
    public function a_deleted_record_is_no_ones(): void
    {
        foreach ([1, true, '1', 0, false, '0', null] as $deleted) {
            $note = (new \NewSolari\Notes\Models\Note)->newFromBuilder(self::attributes('notes', [self::P1, 'system', 0, 1, $deleted]));
            $this->insertShares($note, [['member', 'write', 'none', false, 'canonical', 'this']]);
            $live = ! in_array($deleted, [1, true, '1'], true);
            foreach (['member', 'system', 'admin'] as $userKey) {
                $user = $this->users[$userKey];
                $case = "{$userKey}, record deleted ".self::show($deleted);
                $this->assertSame($live, RecordAccess::canRead($note, $user), "canRead: {$case}");
                $this->assertSame($live, RecordAccess::canUpdate($note, $user), "canUpdate: {$case}");
                $this->assertSame($live, RecordAccess::canReadRow($note->getAttributes(), ['note', 'notes'], $user), "canReadRow: {$case}");
            }
            DB::table('record_shares')->delete();
        }
    }

    /**
     * The morph class is the one share type also for a model without Shareable (RecordAccess
     * looks its shares up itself) and for a table this app's morph map does not know (the first
     * type given: receipts names ['file', 'files'] without loading the files package).
     */
    #[Test]
    public function only_the_morph_class_grants_for_unshareable_models_and_unmapped_tables(): void
    {
        $member = $this->users['member'];
        $row = ['record_id' => self::RECORD_ID, 'partition_id' => self::P1, 'created_by' => self::userId('owner'), 'is_public' => 0];
        $saved = Relation::$morphMap;
        try {
            Relation::morphMap(['pbt_unshareable' => PbtUnshareableRecord::class, 'pbt_unshareables' => PbtUnshareableRecord::class]);
            $model = (new PbtUnshareableRecord)->newFromBuilder($row);
            $this->assertSame('pbt_unshareable', $model->getMorphClass());
            foreach (['pbt_unshareables' => false, PbtUnshareableRecord::class => false, 'pbt_unshareable' => true] as $type => $grants) {
                $this->shareUnder($type);
                $this->assertSame($grants, RecordAccess::canRead($model, $member), "canRead, share under {$type}");
                $this->assertSame($grants, RecordAccess::canUpdate($model, $member), "canUpdate, write share under {$type}");
                $this->assertSame($grants, RecordAccess::canReadRow($row, ['pbt_unshareables', 'pbt_unshareable'], $member),
                    "canReadRow, share under {$type}");
                DB::table('record_shares')->delete();
            }
        } finally {
            Relation::$morphMap = $saved;
        }

        foreach (['pbt_things' => false, 'pbt_thing' => true] as $type => $grants) {
            $this->shareUnder($type);
            $this->assertSame($grants, RecordAccess::canReadRow($row, ['pbt_thing', 'pbt_things'], $member), "unmapped table, share under {$type}");
            DB::table('record_shares')->delete();
        }
    }

    /** A live write share of RECORD_ID for the member, under $type. */
    private function shareUnder(string $type): void
    {
        DB::table('record_shares')->insert([
            'record_id' => 'pbt-ra-share-alias-0000-000000000000', 'shareable_type' => $type, 'shareable_id' => self::RECORD_ID,
            'shared_with_user_id' => self::userId('member'), 'permission' => 'write', 'shared_by' => self::userId('owner'),
            'expires_at' => null, 'partition_id' => self::P1, 'created_by' => self::userId('owner'), 'deleted' => false,
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** who asks: often the member most shares are for (and the inactive one), else anyone */
    private static function asker(): Generator
    {
        return Generators::elements(['member', 'member', 'member', 'inactive', ...array_keys(self::USERS)]);
    }

    /**
     * One generated integer decoded into a tuple: one list of choices per field (repeated
     * choices weight it; the first of each is what shrinking moves towards). Eris 1.3 shrinks a
     * tuple through the cartesian product of every field's options, which for a list of tuples
     * ran out of 4 GB on the first failure; an integer shrinks alone.
     *
     * @param  list<list<mixed>>  $fields
     */
    private static function encoded(array $fields): Generator
    {
        $size = array_product(array_map('count', $fields));

        return Generators::map(static function (int $n) use ($fields): array {
            $decoded = [];
            foreach ($fields as $choices) {
                $decoded[] = $choices[$n % count($choices)];
                $n = intdiv($n, count($choices));
            }

            return $decoded;
        }, Generators::choose(0, $size - 1));
    }

    /** [partition, owner key|gone|null, is_public raw, is_current raw, deleted raw, uploaded_by key|same|null (files)] */
    private static function recordSpec(): Generator
    {
        return self::encoded([
            [self::P1, self::P1, self::P1, self::P1, self::P1, self::P1, self::P2, self::P2, null],
            ['owner', 'owner', 'owner', 'owner', ...array_keys(self::USERS), 'gone', null],
            self::RAW_BOOLS,
            [true, 1, '1', false, 0, '0', null],
            [0, 0, false, '0', null, 1, true, '1'],
            ['same', 'same', 'member', 'member', ...array_keys(self::USERS), null],
        ]);
    }

    /**
     * Up to four shares: [with user key|asker|gone, permission, expiry, deleted, alias kind,
     * this|other record]. A share row's partition is the record's (shareWith() refuses anyone
     * outside it), so record_shares_unique allows one row per type, record and user.
     */
    private static function shares(): Generator
    {
        $share = self::encoded([
            ['asker', 'asker', 'asker', 'asker', 'asker', 'asker', 'member', 'member', ...array_keys(self::USERS), 'gone'],
            ['read', 'read', 'read', 'write', 'write', 'write', 'admin', '', 'WRITE', 'view'],
            ['none', 'past', 'just_past', 'now', 'now', 'just_future', 'future'],
            [false, false, true],
            ['canonical', 'canonical', 'canonical', 'canonical', 'canonical', 'plural', 'class', 'other_type'],
            ['this', 'this', 'this', 'this', 'this', 'this', 'other'],
        ]);

        return Generators::map(static fn (array $s): array => array_slice($s, 0, 4), Generators::seq($share));
    }

    /** A share generated "with the asker" names whoever asks in this case. */
    private static function forAsker(array $shares, string $userKey): array
    {
        return array_map(static fn (array $share): array => [$share[0] === 'asker' ? $userKey : $share[0], ...array_slice($share, 1)], $shares);
    }

    /** The record's raw attributes, as a database row hydrates them. */
    private static function attributes(string $type, array $spec): array
    {
        [$partition, $owner, $public, $current, $deleted] = $spec;
        $attributes = [
            'record_id' => self::RECORD_ID,
            'partition_id' => $partition,
            'created_by' => match ($owner) {
                null => null,
                'gone' => self::GONE,
                default => self::userId($owner),
            },
            'is_public' => $public,
            'deleted' => $deleted,
            'title' => 'pbt',
        ];
        if ($type === 'blocknotes') {
            $attributes['is_current'] = $current;
        }
        if ($type === 'files') {
            $uploader = self::uploader($spec);
            $attributes['uploaded_by'] = match ($uploader) {
                null => null,
                'gone' => self::GONE,
                default => self::userId($uploader),
            };
        }

        return $attributes;
    }

    /** Is the generated record deleted (its raw `deleted` 1 or true)? */
    private static function isDeleted(array $spec): bool
    {
        return in_array($spec[4] ?? 0, [1, true, '1'], true);
    }

    /** A file's uploaded_by key: its own, or the owner's ('same'). */
    private static function uploader(array $spec): ?string
    {
        $uploader = $spec[5] ?? 'same';

        return $uploader === 'same' ? $spec[1] : $uploader;
    }

    /** Every morph alias kind, for a record of this class. */
    private static function alias(Model $record, string $kind): string
    {
        $canonical = $record->getMorphClass();
        $class = get_class($record);

        return match ($kind) {
            'canonical' => $canonical,
            'class' => $class,
            'plural' => array_values(array_filter(array_keys(array_filter(Relation::morphMap(), fn ($c) => $c === $class)),
                fn ($alias) => $alias !== $canonical))[0] ?? $canonical.'s',
            'other_type' => $canonical === 'note' ? 'person' : 'note',
        };
    }

    /**
     * The types a caller of canReadRow names: every alias (as morphAliases lists them), reversed,
     * or one (a model outside the morph map, e.g. Prompt, has only its class name).
     */
    private static function rowTypes(Model $record, string $kind): array
    {
        $aliases = RecordAccess::morphAliases($record);
        $others = array_values(array_diff($aliases, [$record->getMorphClass()]));

        return match ($kind) {
            'aliases' => $aliases,
            'reversed' => array_reverse($aliases),
            'plural' => $others === [] ? $aliases : [$others[0]],
            'canonical' => [$record->getMorphClass()],
        };
    }

    private static function expiry(string $kind): ?string
    {
        $now = Carbon::parse(self::NOW);

        return match ($kind) {
            'none' => null,
            'past' => $now->copy()->subDay()->format('Y-m-d H:i:s'),
            'just_past' => $now->copy()->subSecond()->format('Y-m-d H:i:s'),
            'now' => $now->format('Y-m-d H:i:s'),
            'just_future' => $now->copy()->addSecond()->format('Y-m-d H:i:s'),
            'future' => $now->copy()->addDay()->format('Y-m-d H:i:s'),
        };
    }

    /**
     * record_shares rows for the generated shares; a second share with the same unique key
     * (type, record, user, partition: record_shares_unique) is left out, as the database would.
     *
     * @return list<array<string, mixed>> the rows inserted
     */
    private function insertShares(Model $record, array $shares): array
    {
        $rows = [];
        foreach ($shares as $i => [$with, $permission, $expiry, $deleted, $aliasKind, $on]) {
            $row = [
                'record_id' => sprintf('pbt-ra-share-%04d-0000-000000000000', $i),
                'shareable_type' => self::alias($record, $aliasKind),
                'shareable_id' => $on === 'this' ? self::RECORD_ID : self::OTHER_RECORD_ID,
                'shared_with_user_id' => $with === 'gone' ? self::GONE : self::userId($with),
                'permission' => $permission,
                'shared_by' => self::userId('owner'),
                'expires_at' => self::expiry($expiry),
                'partition_id' => $record->getAttribute('partition_id') ?? self::P1,
                'created_by' => self::userId('owner'),
                'deleted' => $deleted,
                'created_at' => self::NOW,
                'updated_at' => self::NOW,
            ];
            $key = $row['shareable_type']."\0".$row['shareable_id']."\0".$row['shared_with_user_id']."\0".$row['partition_id'];
            if (! isset($rows[$key])) {
                $rows[$key] = $row;
            }
        }
        if ($rows !== []) {
            // every user a share names is an identity_users row ('gone' a deleted one: setUp), so
            // the rows satisfy record_shares' foreign keys; they went in with the checks off,
            // which SQLite ignores inside the test's transaction - a share to a user who never
            // existed cannot be stored, foreign keys on
            DB::table('record_shares')->insert(array_values($rows));
        }

        return array_values($rows);
    }

    /**
     * The documented rules, from the generated spec alone (no database, no RecordAccess). A share
     * counts only under the record's morph class; $modelRule false leaves out the model's own rule
     * (canReadRow: a raw row has no model); $ownerColumns name the owner (created_by, uploaded_by).
     *
     * @param  list<string>  $ownerColumns
     */
    private static function documented(string $type, Model $record, array $spec, array $shares, string $userKey, string $action,
        bool $modelRule = true, array $ownerColumns = ['created_by']): bool
    {
        [$partition, $owner, $public, $current] = $spec;
        [$home, $system, $adminOf] = self::USERS[$userKey];
        if (self::isDeleted($spec)) {
            return false; // no one's, system users included
        }
        if ($system) {
            return true;
        }
        if ($partition === null || $partition !== $home) {
            return false;
        }
        if (in_array($partition, $adminOf, true)) {
            return true;
        }
        $owners = array_map(static fn (string $column): ?string => $column === 'uploaded_by' ? self::uploader($spec) : $owner, $ownerColumns);
        $isOwner = in_array($userKey, $owners, true);
        if ($modelRule && $type === 'blocknotes' && $action === 'read' && in_array($current, [false, 0, '0'], true)) {
            return $isOwner; // an old version: owner, partition admins, system users only
        }
        if ($isOwner) {
            return true;
        }
        if ($action === 'read' && in_array($public, [true, 1, '1'], true)) {
            return true;
        }

        $now = Carbon::parse(self::NOW)->format('Y-m-d H:i:s');
        $seen = [];
        foreach ($shares as [$with, $permission, $expiry, $deleted, $aliasKind, $on]) {
            $alias = self::alias($record, $aliasKind);
            $key = $alias."\0".$on."\0".$with;
            if (isset($seen[$key])) {
                continue; // not inserted (unique key)
            }
            $seen[$key] = true;
            $expires = self::expiry($expiry);
            if ($alias === $record->getMorphClass() && $on === 'this' && $with === $userKey && ! $deleted
                && ($expires === null || $expires > $now)
                && ($action === 'read' || $permission === 'write')) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------- property 2: ReadableRecord

    /** table => [model class, morph aliases]; files are also checked owned by uploaded_by */
    private const READABLE_TABLES = [
        'notes' => [\NewSolari\Notes\Models\Note::class, ['note', 'notes']],
        'blocknotes' => [\NewSolari\BlockNotes\Models\BlockNote::class, ['blocknote', 'blocknotes']],
        'files' => [\NewSolari\Files\Models\File::class, ['file', 'files']],
    ];

    /** record ids, including a numeric one (an int in the request must find it as text) */
    private const IDS = ['pbt-rr-0000-0000-0000-000000000001', 'pbt-rr-0000-0000-0000-000000000002', '7', 'pbt-rr-0000-0000-0000-000000000004'];

    #[Test]
    public function readable_record_accepts_exactly_the_readable_records_of_the_request_partition(): void
    {
        // three generators, not seven: Eris 1.3 shrinks forAll's tuple through the cartesian
        // product of every argument's options, which with seven ran out of 4 GB
        $this->property(300)
            ->forAll(self::storedRecords(), self::shares(), self::readableScenario())
            ->then(function (array $records, array $shares, array $scenario): void {
                [$table, $userKey, $requestPartition, $mode, $homeToo, $owners, $extra, $value] = $scenario;
                [$modelClass, $aliases] = self::READABLE_TABLES[$table];
                $shares = self::forAsker($shares, $userKey);
                $records = array_map(static fn (array $r): array => array_map(static fn ($v) => $v === 'asker' ? $userKey : $v, $r), $records);
                $this->storeRecords($table, $records);
                $this->pointSharesAt($records, $shares, $modelClass);

                $user = $this->users[$userKey];
                if ($table !== 'files') {
                    $owners = ['created_by'];
                }
                $rule = $mode === 'table'
                    ? ReadableRecord::table($table, $user, $requestPartition, $aliases)
                    : new ReadableRecord($modelClass, $user, $requestPartition);
                if ($owners !== ['created_by']) {
                    $rule->ownedBy(...$owners);
                }
                if ($homeToo) {
                    $rule->alsoInHomePartition();
                }
                $notPublic = fn ($record) => ! (bool) ($record->is_public ?? false);
                if ($extra) {
                    $rule->where($notPublic);
                }
                if ($mode === 'plugin') {
                    $plugin = $this->plugins[$table];
                    $rule->readableWhen(fn ($record, $u) => $plugin->checkDataAccess($record, $u, 'read'));
                }
                // a type's own rule instead of RecordAccess's (private messages: their sender and
                // recipients, never because is_public, an admin role or a share says so)
                $senderOnly = fn ($record, $u) => ($record->created_by ?? null) === $u->record_id;
                if ($mode === 'when') {
                    $rule->readableWhen($senderOnly);
                }

                // the model: the stored rows, filtered here (not by ReadableRecord's query)
                $expect = function (mixed $value) use ($table, $modelClass, $aliases, $user, $requestPartition, $mode, $homeToo, $owners, $extra, $notPublic, $senderOnly): bool {
                    if ($value === null || $value === '') {
                        return true; // left to nullable / required
                    }
                    if (! is_string($value) && ! is_int($value)) {
                        return false;
                    }
                    $partitions = array_values(array_unique(array_filter([$requestPartition, $homeToo ? $user->partition_id : null])));
                    if ($partitions === [] && ! $user->is_system_user) {
                        return false;
                    }
                    foreach (DB::table($table)->get() as $row) {
                        if ($row->record_id !== (string) $value || (int) $row->deleted !== 0
                            || ($partitions !== [] && ! in_array($row->partition_id, $partitions, true))) {
                            continue;
                        }
                        $record = (new $modelClass)->newFromBuilder((array) $row);
                        $readable = match ($mode) {
                            'model' => RecordAccess::canRead($record, $user, $owners),
                            'table' => RecordAccess::canReadRow($row, $aliases, $user, $owners),
                            'plugin' => $this->plugins[$table]->checkDataAccess($record, $user, 'read'),
                            'when' => $senderOnly($record, $user),
                        };
                        if ($readable && (! $extra || $notPublic($record))) {
                            return true;
                        }
                    }

                    return false;
                };

                // the generated value, then every stored record's id
                $outcomes = [];
                foreach ([self::resolveValue($value), ...array_slice(self::IDS, 0, count($records))] as $sent) {
                    $passes = Validator::make(['id' => $sent], ['id' => [$rule]])->passes();
                    // called directly too (ReadableFile does), where no validator skips '' first
                    $direct = true;
                    $rule->validate('id', $sent, function () use (&$direct): void {
                        $direct = false;
                    });
                    $outcomes[] = [$sent, $expect($sent), $passes, $direct];
                }
                DB::table('record_shares')->delete();
                DB::table($table)->delete();

                $case = "{$mode} rule on {$table} (owners ".implode(',', $owners).($homeToo ? ', also home partition' : '')
                    .($extra ? ', where not public' : '').") for {$userKey} in request partition ".self::show($requestPartition)
                    .'; records '.self::show($records).'; shares '.self::show($shares);
                foreach ($outcomes as [$sent, $expected, $passes, $direct]) {
                    $this->assertSame($expected, $passes, 'ReadableRecord '.($passes ? 'accepted' : 'refused').' '.self::show($sent)." — {$case}");
                    $this->assertSame($expected, $direct, 'ReadableRecord::validate() '.($direct ? 'accepted' : 'refused').' '.self::show($sent)." — {$case}");
                }
            });
    }

    /** up to four stored rows: [partition, owner key|asker, is_public, is_current, deleted, uploaded_by key|same|asker] */
    private static function storedRecords(): Generator
    {
        $record = self::encoded([
            [self::P1, self::P1, self::P2],
            ['owner', 'owner', 'owner', 'asker', 'asker', ...array_keys(self::USERS)],
            [0, 1],
            [1, 0],
            [0, 0, 0, 0, 1],
            ['same', 'same', 'asker', 'asker', ...array_keys(self::USERS)],
        ]);

        return Generators::map(static fn (array $r): array => array_slice($r, 0, count(self::IDS)), Generators::seq($record));
    }

    /**
     * [table, asker, request partition, mode model|table|plugin (readableWhen checkDataAccess)|
     * when (readableWhen sender only), alsoInHomePartition, owner columns (files), extra where(),
     * the sent value: ['id', n] (a stored record's id, as sent) or a literal]
     */
    private static function readableScenario(): Generator
    {
        $ids = array_map(static fn (int $i): array => ['id', $i], array_keys(self::IDS));

        return self::encoded([
            ['notes', 'blocknotes', 'files', 'files'],
            ['member', 'member', 'member', 'inactive', ...array_keys(self::USERS)],
            [self::P1, self::P1, self::P1, self::P1, self::P2, self::P2, null],
            ['model', 'table', 'plugin', 'when'],
            [false, false, false, true],
            [['created_by'], ['uploaded_by', 'created_by'], ['uploaded_by'], ['uploaded_by']],
            [false, false, false, false, true],
            [...$ids, ...$ids, ...$ids, ...$ids,
                ['int', 7], ['int', 8], ['literal', '07'], ['literal', 'missing-id'], ['upper', 0],
                ['literal', null], ['literal', ''], ['literal', ['x']], ['literal', 7.0], ['literal', true]],
        ]);
    }

    private static function resolveValue(array $value): mixed
    {
        return match ($value[0]) {
            'id' => self::IDS[$value[1]],
            'upper' => strtoupper(self::IDS[$value[1]]),
            'int', 'literal' => $value[1],
        };
    }

    /** Insert the generated rows, filling the table's other NOT NULL columns. */
    private function storeRecords(string $table, array $records): void
    {
        $required = [];
        foreach (Schema::getColumns($table) as $column) {
            if (! $column['nullable'] && $column['default'] === null && ! $column['auto_increment']) {
                $required[$column['name']] = $column['type_name'];
            }
        }
        foreach ($records as $i => [$partition, $owner, $public, $current, $deleted, $uploader]) {
            $row = [
                'record_id' => self::IDS[$i], 'partition_id' => $partition, 'created_by' => self::userId($owner),
                'is_public' => $public, 'deleted' => $deleted, 'created_at' => self::NOW, 'updated_at' => self::NOW,
            ];
            if ($table === 'blocknotes') {
                $row['is_current'] = $current;
            }
            if ($table === 'files') {
                $row['uploaded_by'] = self::userId($uploader === 'same' ? $owner : $uploader);
            }
            foreach ($required as $name => $type) {
                if (! array_key_exists($name, $row)) {
                    $row[$name] = preg_match('/int|bool|real|num|dec|float|double/i', $type) ? 0 : "pbt-{$name}-{$i}";
                }
            }
            DB::table($table)->insert($row);
        }
    }

    /**
     * Shares of the stored records: a generated share applies to record 0 ('this') or record 1
     * ('other'; a record that does not exist when only one is stored).
     */
    private function pointSharesAt(array $records, array $shares, string $modelClass): void
    {
        $record = (new $modelClass)->newFromBuilder(['record_id' => self::RECORD_ID, 'partition_id' => $records[0][0] ?? self::P1]);
        foreach ($this->insertShares($record, $shares) as $row) {
            DB::table('record_shares')->where('record_id', $row['record_id'])->update(['shareable_id' => $row['shareable_id'] === self::RECORD_ID
                ? self::IDS[0]
                : (count($records) > 1 ? self::IDS[1] : 'pbt-rr-no-such-record')]);
        }
    }

    // ---------------------------------------------------------------- property 2: UnlessUnchanged

    private const ID_VALUES = [null, '', ' ', '0', 0, '00', '1', 1, '01', ' 1', '1 ', '+1', '-1', -1, '1.0', 1.0, '1e3', 1000, '1000',
        true, false, [], ['1'], 'abc', 'ABC', 'abc ', PHP_INT_MAX, '9223372036854775807', '9223372036854775808',
        'pbt-rr-0000-0000-0000-000000000001', 'PBT-RR-0000-0000-0000-000000000001'];

    #[Test]
    public function unless_unchanged_skips_the_rules_exactly_when_the_id_is_the_stored_one(): void
    {
        $value = Generators::elements(self::ID_VALUES);
        $pair = Generators::frequency(
            [3, Generators::tuple($value, $value)],
            [1, Generators::map(static fn ($v) => [$v, $v], $value)],
            // the same id as the other type: an int column read back vs the string sent, and back
            [2, Generators::map(static fn ($v) => [$v, match (true) {
                is_int($v) => (string) $v,
                is_string($v) && is_numeric($v) => (int) $v,
                default => $v,
            }], $value)],
            // nearly the same id: another case, padded, zero-prefixed, as a float (all changed)
            [2, Generators::map(static fn (array $p) => [$p[0], match ($p[1]) {
                'upper' => is_string($p[0]) ? strtoupper($p[0]) : $p[0],
                'lower' => is_string($p[0]) ? strtolower($p[0]) : $p[0],
                'padded' => is_array($p[0]) ? $p[0] : ' '.$p[0].' ',
                'zero' => is_array($p[0]) ? $p[0] : '0'.$p[0],
                'float' => is_numeric($p[0]) ? (float) $p[0] : $p[0],
            }], Generators::tuple($value, Generators::elements(['upper', 'lower', 'padded', 'zero', 'float'])))],
        );
        $this->property(300)
            ->forAll($pair)
            ->then(function (array $pair): void {
                [$value, $current] = $pair;
                $calls = 0;
                $inner = function (string $attribute, mixed $v, \Closure $fail) use (&$calls): void {
                    $calls++;
                    $fail('inner rule ran');
                };
                $rules = UnlessUnchanged::rules($value, $current, $inner, 'string');
                $unchanged = self::sameId($value, $current);
                $case = 'value '.self::show($value).', stored '.self::show($current);

                $this->assertSame($unchanged, UnlessUnchanged::same($value, $current), "same() — {$case}");
                $this->assertSame($unchanged ? [] : [$inner, 'string'], $rules, "rules() — {$case}");

                // in a validator: the inner rule runs for every changed value Laravel validates at all
                // (it skips null under 'nullable', and '' / blank strings for non-implicit rules)
                Validator::make(['id' => $value], ['id' => ['nullable', ...$rules]])->passes();
                $runs = ! $unchanged && $value !== null && ! (is_string($value) && trim($value) === '');
                $this->assertSame($runs ? 1 : 0, $calls, "inner rule calls — {$case}");
            });
    }

    /** An id as stored text: ints and non-empty strings only; null, '', floats, bools, arrays are none. */
    private static function sameId(mixed $value, mixed $current): bool
    {
        $text = static fn (mixed $x): ?string => match (true) {
            is_int($x) => (string) $x,
            is_string($x) && $x !== '' => $x,
            default => null,
        };

        return $text($value) !== null && $text($current) !== null && strcmp($text($value), $text($current)) === 0;
    }
}

/** A record model without Shareable: RecordAccess looks up its shares itself. */
final class PbtUnshareableRecord extends Model
{
    protected $table = 'pbt_unshareable_records';

    protected $primaryKey = 'record_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];
}
