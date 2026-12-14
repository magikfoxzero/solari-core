<?php

namespace NewSolari\Core\Tests\Feature\Http;

require_once __DIR__.'/../../Support/ContractUser.php';

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Entity\Models\RecordShare;
use NewSolari\Core\Http\BaseController;
use NewSolari\Core\Http\Traits\RelationshipControllerTrait;
use NewSolari\Core\Tests\Support\ContractUser;
use NewSolari\Folders\Models\Folder;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;
use Tests\TestCase;

/**
 * What each relationship route decides and answers, exactly (MUT8-CORE, 2026-12-08: the survivors of
 * RelationshipControllerTrait were answers whose body or code no test read, the folder rules for a
 * system user, a partition admin and a write-share holder, the list's directions and filters, and
 * what create, update and sync store). Called on a controller that uses the trait over real notes
 * and folders, as a user that is only the contract:
 *
 *  - a folder's links are listed to its owner, a partition admin, a system user, or anyone if it is
 *    public; a read share is not enough ("cannot view this folder"); a note's links by type are
 *    listed to a reader through a share;
 *  - the list holds each link once, from both directions by default, with both ends loaded, as a
 *    list; as_source / as_target / relationship_type narrow it, and the type is validated;
 *  - by type: grouped, with the number of types and of links;
 *  - an end the caller may not read is nulled on either side, the link kept;
 *  - writing needs read, then write access to the record ("cannot view" / "cannot modify this
 *    record"); a target must be a type with a model, exist in the record's partition, not be deleted
 *    and be readable ("Target not found"); a table without a deleted column is looked up without
 *    one; the same id twice is one target; create_inverse needs write access to the target;
 *  - a folder's links are written by its owner, a partition admin or a system user only (a write
 *    share is not enough), and adding to a folder needs the same of the folder;
 *  - create stores the metadata, priority, primary flag and subtype asked (0 / false by default) and
 *    answers 201 with the target; update changes only what it names and answers with the target;
 *    delete removes; sync stores the metadata and answers what it attached, detached and updated;
 *  - a relationship is found in the record's own partition only, and must involve the record;
 *  - the read and write rules are the controller's (canReadRelationshipRecord() and
 *    canUpdateRelationshipRecord(), the trait's documented extension points), but a deleted record
 *    is never a target.
 */
class RelationshipRouteDecisionsTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'p-relroute-a';

    private const Q = 'p-relroute-b';

    private const OWNER = 'u-relroute-owner';

    private const OTHER = 'u-relroute-other';

    private const ADMIN = 'u-relroute-admin';

    private const SYS = 'u-relroute-system';

    private const B_MEMBER = 'u-relroute-b-member';

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => self::P, 'name' => 'Relationship routes A']);
        IdentityPartition::create(['record_id' => self::Q, 'name' => 'Relationship routes B']);
        // rows for the users' ids only (entity_relationships.created_by / updated_by are keys)
        $users = [self::OWNER => self::P, self::OTHER => self::P, self::ADMIN => self::P, self::SYS => self::P, self::B_MEMBER => self::Q];
        foreach ($users as $id => $partition) {
            IdentityUser::create([
                'record_id' => $id,
                'partition_id' => $partition,
                'username' => str_replace('-', '_', substr($id, 2)),
                'email' => $id.'@example.com',
                'password_hash' => 'password',
                'is_active' => true,
            ]);
        }
    }

    public function test_a_folders_links_are_listed_to_its_owner_an_admin_or_a_system_user_not_a_share_holder(): void
    {
        $folder = $this->folder('Private shelf');
        $this->link($folder, $this->note('On the shelf', true));
        $this->share($folder, self::OTHER, 'read');
        $cannotView = ['value' => false, 'result' => 'Permission denied: cannot view this folder', 'code' => 403];

        foreach (['listRelationships', 'listRelationshipsByType'] as $action) {
            $this->assertAnswer(403, $cannotView, $this->answer($action, $this->other(), [], $folder->record_id), "$action: a read share");
            $this->assertAnswer(403, $cannotView, $this->answer($action, new ContractUser('u-relroute-stranger', self::P), [], $folder->record_id), "$action: a member");
            foreach (['system user' => $this->system(), 'partition admin' => $this->admin(), 'owner' => $this->owner()] as $who => $user) {
                $response = $this->answer($action, $user, [], $folder->record_id);
                $this->assertSame(200, $response->getStatusCode(), "$action: the $who");
                $this->assertTrue($response->getData(true)['value'], "$action: the $who");
            }
        }

        $public = $this->folder('Open shelf', true);
        $this->assertSame(200, $this->answer('listRelationshipsByType', $this->other(), [], $public->record_id)->getStatusCode());
    }

    public function test_a_notes_links_by_type_are_listed_to_a_reader_through_a_share(): void
    {
        $note = $this->note('Shared for reading');
        $this->link($note, $this->note('Linked', true));
        $this->share($note, self::OTHER, 'read');

        $response = $this->answer('listRelationshipsByType', $this->other(), [], $note->record_id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $response->getData(true)['result']['total_relationships']);
    }

    public function test_the_list_holds_each_link_once_from_both_directions_with_both_ends(): void
    {
        [$a, $links] = $this->noteWithFourLinks();
        $cases = [
            'both directions, every type' => [[], fn () => true, true, true],
            'one type' => [['relationship_type' => 'related_to'], fn ($s, $t, $type) => $type === 'related_to', true, true],
            'as target only' => [['as_source' => '0'], fn ($s, $t) => $t === $a, false, true],
            'as source only' => [['as_target' => '0'], fn ($s) => $s === $a, true, false],
            'one type, as target' => [['as_source' => '0', 'relationship_type' => 'cites'], fn ($s, $t, $type) => $t === $a && $type === 'cites', false, true],
        ];

        foreach ($cases as $case => [$query, $keep, $asSource, $asTarget]) {
            $response = $this->answer('listRelationships', $this->owner(), $query, $a);
            $data = $response->getData(true);
            $expected = $this->only($links, $keep);

            $this->assertSame(200, $response->getStatusCode(), $case);
            $this->assertSame(['value', 'result', 'code'], array_keys($data), $case);
            $this->assertTrue($data['value'], $case);
            $this->assertSame(200, $data['code'], $case);
            $this->assertSame(['relationships', 'total', 'as_source', 'as_target'], array_keys($data['result']), $case);
            $this->assertTrue(array_is_list($data['result']['relationships']), "$case: a list, not keyed by id");
            $this->assertSame($expected, $this->ends($data['result']['relationships']), $case);
            $this->assertSame(count($expected), $data['result']['total'], $case);
            $this->assertSame($asSource, $data['result']['as_source'], $case);
            $this->assertSame($asTarget, $data['result']['as_target'], $case);
        }
    }

    public function test_the_lists_relationship_type_is_validated(): void
    {
        [$a] = $this->noteWithFourLinks();

        foreach (['too long' => str_repeat('t', 65), 'a list' => ['cites']] as $case => $type) {
            try {
                $this->answer('listRelationships', $this->owner(), ['relationship_type' => $type], $a);
                $this->fail("$case: listed");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('relationship_type', $e->errors(), $case);
            }
        }
    }

    public function test_links_by_type_are_grouped_and_counted_with_both_ends(): void
    {
        [$a, $links] = $this->noteWithFourLinks();
        $cases = [
            'both directions' => [[], fn () => true],
            'as target only' => [['as_source' => '0'], fn ($s, $t) => $t === $a],
            'as source only' => [['as_target' => '0'], fn ($s) => $s === $a],
        ];

        foreach ($cases as $case => [$query, $keep]) {
            $response = $this->answer('listRelationshipsByType', $this->owner(), $query, $a);
            $data = $response->getData(true);
            $expected = $this->only($links, $keep);
            $byType = [];
            foreach ($links as $id => [, , $type]) {
                if (isset($expected[$id])) {
                    $byType[$type][$id] = $expected[$id];
                }
            }
            ksort($byType);
            $grouped = $data['result']['relationships_by_type'];
            ksort($grouped);

            $this->assertSame(200, $response->getStatusCode(), $case);
            $this->assertSame(['value', 'result', 'code'], array_keys($data), $case);
            $this->assertTrue($data['value'], $case);
            $this->assertSame(200, $data['code'], $case);
            $this->assertSame(['relationships_by_type', 'total_types', 'total_relationships'], array_keys($data['result']), $case);
            $this->assertSame(array_keys($byType), array_keys($grouped), $case);
            foreach ($byType as $type => $ends) {
                $this->assertSame($this->sorted($ends), $this->ends($grouped[$type]), "$case: $type");
            }
            $this->assertSame(count($byType), $data['result']['total_types'], $case);
            $this->assertSame(count($expected), $data['result']['total_relationships'], $case);
        }
    }

    public function test_an_end_the_caller_may_not_read_is_nulled_on_either_side_and_the_link_kept(): void
    {
        $mine = $this->note('Mine');
        $linkingToMine = $this->note('Theirs, linking to mine', false, self::OTHER);
        $linkedFromMine = $this->note('Theirs, linked from mine', false, self::OTHER);
        $in = $this->link($linkingToMine, $mine, 'related_to', self::OTHER);
        $out = $this->link($mine, $linkedFromMine, 'related_to', self::OTHER);
        $expected = $this->sorted([$in => [null, $mine->record_id], $out => [$mine->record_id, null]]);

        $list = $this->answer('listRelationships', $this->owner(), [], $mine->record_id)->getData(true)['result']['relationships'];
        $byType = $this->answer('listRelationshipsByType', $this->owner(), [], $mine->record_id)->getData(true)['result']['relationships_by_type']['related_to'];

        foreach (['list' => $list, 'by type' => $byType] as $case => $relationships) {
            $this->assertSame($expected, $this->ends($relationships), $case);
            foreach ($relationships as $rel) {
                $this->assertArrayHasKey('source', $rel, "$case: nulled, not left unloaded");
                $this->assertArrayHasKey('target', $rel, "$case: nulled, not left unloaded");
            }
        }
    }

    public function test_writing_a_records_links_needs_read_then_write_access_to_it(): void
    {
        $private = $this->note('Owner only');
        $public = $this->note('Anyone may read', true);
        $target = $this->note('A readable target', true);
        $cannotView = ['value' => false, 'result' => 'Permission denied: cannot view this record', 'code' => 403];
        $cannotModify = ['value' => false, 'result' => 'Permission denied: cannot modify this record', 'code' => 403];
        $create = ['target_type' => 'notes', 'target_id' => $target->record_id, 'relationship_type' => 'related_to'];
        $sync = ['target_type' => 'notes', 'entities' => [$target->record_id], 'relationship_type' => 'related_to'];

        $this->assertAnswer(403, $cannotView, $this->answer('createRelationship', $this->other(), $create, $private->record_id));
        $this->assertAnswer(403, $cannotModify, $this->answer('createRelationship', $this->other(), $create, $public->record_id));
        $this->assertAnswer(403, $cannotView, $this->answer('syncRelationships', $this->other(), $sync, $private->record_id));
        $this->assertAnswer(403, $cannotModify, $this->answer('syncRelationships', $this->other(), $sync, $public->record_id));
        $this->assertSame(0, EntityRelationship::count());
    }

    public function test_a_request_that_fails_validation_is_answered_422_with_its_first_problem(): void
    {
        $note = $this->note('A');
        $required = fn (string $field): string => 'Validation failed: '.Validator::make([], [$field => 'required'])->errors()->first($field);

        $this->assertAnswer(422, ['value' => false, 'result' => $required('target_type'), 'code' => 422],
            $this->answer('createRelationship', $this->owner(), [], $note->record_id));
        $this->assertAnswer(422, ['value' => false, 'result' => $required('entities'), 'code' => 422],
            $this->answer('syncRelationships', $this->owner(), ['target_type' => 'notes', 'relationship_type' => 'related_to'], $note->record_id));
        $this->assertSame(0, EntityRelationship::count());
    }

    public function test_a_target_must_be_a_type_with_a_model_and_a_live_readable_record_of_the_partition(): void
    {
        $a = $this->note('A');
        $b = $this->note('B');
        $unknown = ['value' => false, 'result' => 'Validation failed: unknown target_type', 'code' => 422];
        $notFound = ['value' => false, 'result' => 'Target not found', 'code' => 404];
        $create = fn (string $type, string $id): JsonResponse => $this->answer('createRelationship', $this->owner(),
            ['target_type' => $type, 'target_id' => $id, 'relationship_type' => 'related_to'], $a->record_id);

        $this->assertAnswer(422, $unknown, $create('no_such_type', $b->record_id), 'not in the morph map');
        $map = Relation::morphMap();
        Relation::morphMap(['relroute_ghost' => __NAMESPACE__.'\\RelRouteNoSuchModel']);
        try {
            $this->assertAnswer(422, $unknown, $create('relroute_ghost', $b->record_id), 'mapped to a class that does not exist');
        } finally {
            Relation::morphMap($map, false);
        }

        $deleted = $this->note('Deleted');
        DB::table('notes')->where('record_id', $deleted->record_id)->update(['deleted' => true]);
        $this->assertAnswer(404, $notFound, $create('notes', (string) Str::uuid()), 'no such record');
        $this->assertAnswer(404, $notFound, $create('notes', $this->note('In B', true, self::B_MEMBER, self::Q)->record_id), 'another partition');
        $this->assertAnswer(404, $notFound, $create('notes', $this->note('Private, not mine', false, self::OTHER)->record_id), 'unreadable');
        $this->assertAnswer(404, $notFound, $create('notes', $deleted->record_id), 'deleted');
        $this->assertSame(0, EntityRelationship::count());

        // the same id twice is one target
        $response = $this->answer('syncRelationships', $this->owner(),
            ['target_type' => 'notes', 'entities' => [$b->record_id, $b->record_id], 'relationship_type' => 'related_to'], $a->record_id);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(1, EntityRelationship::where('source_id', $a->record_id)->where('target_id', $b->record_id)->count());
    }

    public function test_a_target_table_without_a_deleted_column_is_looked_up_without_one(): void
    {
        $note = $this->note('A');
        // a core table with a record_id (the relation's key) and neither partition_id nor deleted
        DB::table('idempotency_keys')->insert([
            'record_id' => 'relroute-probe', 'idempotency_key' => 'k', 'user_id' => self::OWNER, 'request_path' => '/x',
            'request_method' => 'POST', 'request_path_hash' => str_repeat('0', 64), 'request_hash' => str_repeat('0', 64),
            'response_status' => 200, 'response_body' => '{}', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $map = Relation::morphMap();
        Relation::morphMap(['relroute_plain' => RelRoutePlainRow::class]);
        try {
            $response = $this->answer('createRelationship', $this->system(),
                ['target_type' => 'relroute_plain', 'target_id' => 'relroute-probe', 'relationship_type' => 'related_to'], $note->record_id);

            $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $this->assertSame('relroute-probe', $response->getData(true)['result']['target']['record_id']);
        } finally {
            Relation::morphMap($map, false);
        }
    }

    public function test_create_inverse_needs_write_access_to_the_target(): void
    {
        $mine = $this->note('Mine');
        $theirs = $this->note('Theirs, public', true, self::OTHER);

        $this->assertAnswer(403, ['value' => false, 'result' => 'Permission denied: create_inverse needs edit access to the target', 'code' => 403],
            $this->answer('createRelationship', $this->owner(),
                ['target_type' => 'notes', 'target_id' => $theirs->record_id, 'relationship_type' => 'related_to', 'create_inverse' => true], $mine->record_id));
        $this->assertSame(0, EntityRelationship::count());
    }

    public function test_a_folders_links_are_written_by_its_owner_an_admin_or_a_system_user_and_so_are_its_items(): void
    {
        $folder = $this->folder('Private shelf');
        $this->share($folder, self::OTHER, 'write');
        $theirFolder = $this->folder('Gallery', true, self::OTHER);
        $create = fn (string $targetType, string $targetId): array => ['target_type' => $targetType, 'target_id' => $targetId, 'relationship_type' => 'related_to'];

        // a write share passes the record rule, not the folder rule
        $this->assertAnswer(403, ['value' => false, 'result' => 'Permission denied: cannot modify this folder', 'code' => 403],
            $this->answer('createRelationship', $this->other(), $create('notes', $this->note('Public', true)->record_id), $folder->record_id));
        foreach (['system user' => $this->system(), 'partition admin' => $this->admin()] as $who => $user) {
            $response = $this->answer('createRelationship', $user, $create('notes', $this->note("For the $who")->record_id), $folder->record_id);
            $this->assertSame(201, $response->getStatusCode(), "the $who: ".$response->getContent());
        }

        // adding to a folder someone else owns
        $note = $this->note('Mine');
        $this->assertAnswer(403, ['value' => false, 'result' => 'Permission denied: cannot add items to this folder', 'code' => 403],
            $this->answer('createRelationship', $this->owner(), $create('folders', $theirFolder->record_id), $note->record_id));
        $response = $this->answer('createRelationship', $this->system(), $create('folders', $theirFolder->record_id), $note->record_id);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    }

    public function test_create_stores_what_was_asked_and_answers_201_with_the_target(): void
    {
        $a = $this->note('A');
        $b = $this->note('B');
        $c = $this->note('C');

        $response = $this->answer('createRelationship', $this->owner(), [
            'target_type' => 'notes', 'target_id' => $b->record_id, 'relationship_type' => 'cites',
            'metadata' => ['why' => 'quoted'], 'priority' => 5, 'is_primary' => true, 'relationship_subtype' => 'quote',
        ], $a->record_id);
        $data = $response->getData(true);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['value', 'result', 'code'], array_keys($data));
        $this->assertTrue($data['value']);
        $this->assertSame(201, $data['code']);
        $this->assertSame($b->record_id, $data['result']['target']['record_id']);
        $row = EntityRelationship::findOrFail($data['result']['record_id']);
        $this->assertSame([['why' => 'quoted'], 5, true, 'quote', self::OWNER], [$row->metadata, $row->priority, $row->is_primary, $row->relationship_subtype, $row->created_by]);

        // nothing optional asked: no metadata, priority 0, not primary
        $response = $this->answer('createRelationship', $this->owner(), ['target_type' => 'notes', 'target_id' => $c->record_id, 'relationship_type' => 'cites'], $a->record_id);
        $this->assertSame(201, $response->getStatusCode());
        $row = EntityRelationship::findOrFail($response->getData(true)['result']['record_id']);
        $this->assertSame([[], 0, false, null], [$row->metadata, $row->priority, $row->is_primary, $row->relationship_subtype]);
    }

    public function test_update_changes_only_what_it_names_and_answers_with_the_target(): void
    {
        $a = $this->note('A');
        $b = $this->note('B');
        $rel = $this->link($a, $b);

        $response = $this->answer('updateRelationship', $this->owner(),
            ['metadata' => ['why' => 'quoted'], 'priority' => 7, 'is_primary' => true, 'relationship_subtype' => 'quote'], $a->record_id, $rel);
        $data = $response->getData(true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['value', 'result', 'code'], array_keys($data));
        $this->assertTrue($data['value']);
        $this->assertSame(200, $data['code']);
        $this->assertSame($b->record_id, $data['result']['target']['record_id']);
        $this->assertSame([['why' => 'quoted'], 7, true, 'quote', self::OWNER], $this->fields($rel));

        $this->assertSame(200, $this->answer('updateRelationship', $this->owner(), ['priority' => 2], $a->record_id, $rel)->getStatusCode());
        $this->assertSame([['why' => 'quoted'], 2, true, 'quote', self::OWNER], $this->fields($rel));
    }

    public function test_a_relationship_is_found_in_the_records_partition_only_and_must_involve_the_record(): void
    {
        $a = $this->note('A');
        $b = $this->note('B');
        $c = $this->note('C');
        $notTheirs = $this->link($b, $c);
        $notFound = ['value' => false, 'result' => 'Relationship not found', 'code' => 404];
        $notInvolved = ['value' => false, 'result' => 'Relationship does not belong to this entity', 'code' => 404];

        // a row of partition A naming a record of partition B (what a system user could write before CORE-REL)
        $inB = $this->note('In B', false, self::B_MEMBER, self::Q);
        $crossing = $b->attachEntity($inB->record_id, 'related_to', [], ['target_type' => 'notes', 'created_by' => self::OWNER])->record_id;

        foreach (['updateRelationship' => ['priority' => 1], 'deleteRelationship' => []] as $action => $input) {
            $this->assertAnswer(404, $notFound, $this->answer($action, $this->owner(), $input, $a->record_id, (string) Str::uuid()), "$action: no such id");
            $this->assertAnswer(404, $notFound, $this->answer($action, $this->bMember(), $input, $inB->record_id, $crossing), "$action: a row of another partition");
            $this->assertAnswer(404, $notInvolved, $this->answer($action, $this->owner(), $input, $a->record_id, $notTheirs), "$action: not the record's");
        }
        $this->assertTrue($this->live($notTheirs));
        $this->assertTrue($this->live($crossing));
        $this->assertSame([[], 0, false, null, null], $this->fields($crossing));
    }

    public function test_update_needs_the_linked_record_to_be_readable(): void
    {
        $mine = $this->note('Mine');
        $rel = $this->link($mine, $this->note('Theirs, private', false, self::OTHER), 'related_to', self::OTHER);

        $this->assertAnswer(403, ['value' => false, 'result' => 'Permission denied: cannot view the linked record', 'code' => 403],
            $this->answer('updateRelationship', $this->owner(), ['priority' => 3], $mine->record_id, $rel));
        $this->assertSame(0, $this->fields($rel)[1]);
    }

    public function test_a_write_share_holder_writes_a_notes_links(): void
    {
        $note = $this->note('Shared for writing');
        $this->share($note, self::OTHER, 'write');
        $public = $this->note('Public', true);
        $rel = $this->link($note, $public);

        $this->assertSame(200, $this->answer('updateRelationship', $this->other(), ['priority' => 3], $note->record_id, $rel)->getStatusCode());
        $this->assertSame(3, $this->fields($rel)[1]);
        $response = $this->answer('syncRelationships', $this->other(),
            ['target_type' => 'notes', 'entities' => [$public->record_id], 'relationship_type' => 'cites'], $note->record_id);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    public function test_delete_removes_the_link_and_says_so(): void
    {
        $a = $this->note('A');
        $rel = $this->link($a, $this->note('B'));

        $this->assertAnswer(200, ['value' => true, 'result' => 'Relationship deleted successfully', 'code' => 200],
            $this->answer('deleteRelationship', $this->owner(), [], $a->record_id, $rel));
        $this->assertFalse($this->live($rel));
    }

    public function test_sync_stores_the_metadata_and_answers_what_it_attached_detached_and_updated(): void
    {
        $a = $this->note('A');
        $b = $this->note('B');
        $c = $this->note('C');

        $response = $this->answer('syncRelationships', $this->owner(), [
            'target_type' => 'notes', 'entities' => [$b->record_id, $c->record_id], 'relationship_type' => 'related_to', 'metadata' => ['batch' => 'x'],
        ], $a->record_id);
        $data = $response->getData(true);
        $rows = EntityRelationship::where('source_id', $a->record_id)->get();
        $ids = $rows->pluck('record_id')->all();
        sort($ids);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['value', 'result', 'code'], array_keys($data));
        $this->assertTrue($data['value']);
        $this->assertSame(200, $data['code']);
        $this->assertSame(['attached', 'detached', 'updated', 'attached_count', 'detached_count', 'updated_count'], array_keys($data['result']));
        $attached = $data['result']['attached'];
        sort($attached);
        $this->assertSame($ids, $attached);
        $this->assertSame([[], [], 2, 0, 0], [$data['result']['detached'], $data['result']['updated'],
            $data['result']['attached_count'], $data['result']['detached_count'], $data['result']['updated_count']]);
        $this->assertSame([['batch' => 'x'], ['batch' => 'x']], $rows->pluck('metadata')->all());
    }

    public function test_sync_adds_to_a_folder_only_for_its_owner_an_admin_or_a_system_user(): void
    {
        $note = $this->note('Mine');
        $gallery = $this->folder('Gallery', true, self::OTHER);
        $input = ['target_type' => 'folders', 'entities' => [$gallery->record_id], 'relationship_type' => 'related_to'];

        $this->assertAnswer(403, ['value' => false, 'result' => 'Permission denied: cannot add items to folder Gallery', 'code' => 403],
            $this->answer('syncRelationships', $this->owner(), $input, $note->record_id));
        $this->assertSame(0, EntityRelationship::count());

        $response = $this->answer('syncRelationships', $this->system(), $input, $note->record_id);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(1, $response->getData(true)['result']['attached_count']);
    }

    public function test_the_controllers_own_read_and_write_rules_decide_but_a_deleted_record_is_never_a_target(): void
    {
        $private = $this->note('Owner only');
        $this->link($private, $this->note('Also owner only'));
        // the trait's own rules first (the controller it is used in): no read of a private note, and
        // no write on a public one
        $base = new RelRouteProbe;
        $this->assertSame(403, $this->answerOn($base, 'listRelationships', $this->other(), [], $private->record_id)->getStatusCode());
        $this->assertSame(403, $this->answerOn($base, 'createRelationship', $this->other(),
            ['target_type' => 'notes', 'target_id' => $this->note('Target', true)->record_id, 'relationship_type' => 'cites'],
            $this->note('Public', true)->record_id)->getStatusCode());
        // a controller extending it decides with its own
        $open = new RelRouteOpenProbe;

        $response = $this->answerOn($open, 'listRelationships', $this->other(), [], $private->record_id);
        $this->assertSame(200, $response->getStatusCode(), 'its read rule');
        $this->assertSame(1, $response->getData(true)['result']['total']);

        $create = fn (string $targetId): JsonResponse => $this->answerOn($open, 'createRelationship', $this->other(),
            ['target_type' => 'notes', 'target_id' => $targetId, 'relationship_type' => 'cites'], $private->record_id);
        $this->assertSame(201, $create($this->note('Third')->record_id)->getStatusCode(), 'its write rule');

        $deleted = $this->note('Deleted');
        DB::table('notes')->where('record_id', $deleted->record_id)->update(['deleted' => true]);
        $this->assertAnswer(404, ['value' => false, 'result' => 'Target not found', 'code' => 404], $create($deleted->record_id));
    }

    private function owner(): ContractUser
    {
        return new ContractUser(self::OWNER, self::P);
    }

    private function other(): ContractUser
    {
        return new ContractUser(self::OTHER, self::P);
    }

    private function admin(): ContractUser
    {
        return new ContractUser(self::ADMIN, self::P, adminOf: [self::P]);
    }

    private function system(): ContractUser
    {
        return new ContractUser(self::SYS, null, system: true);
    }

    private function bMember(): ContractUser
    {
        return new ContractUser(self::B_MEMBER, self::Q);
    }

    private function note(string $title, bool $public = false, string $by = self::OWNER, string $partition = self::P): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $partition,
            'created_by' => $by,
            'title' => $title,
            'content' => $title.' body',
            'is_public' => $public,
        ])->save();

        return $note->fresh() ?? $note;
    }

    private function folder(string $name, bool $public = false, string $by = self::OWNER): Folder
    {
        $folder = new Folder;
        $folder->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::P,
            'created_by' => $by,
            'name' => $name,
            'path' => '/'.$name,
            'is_public' => $public,
        ])->save();

        return $folder->fresh() ?? $folder;
    }

    private function share(Note|Folder $record, string $with, string $permission): void
    {
        RecordShare::create([
            'record_id' => (string) Str::uuid(),
            'shareable_type' => $record->getMorphClass(),
            'shareable_id' => $record->getKey(),
            'shared_with_user_id' => $with,
            'permission' => $permission,
            'shared_by' => self::OWNER,
            'partition_id' => self::P,
            'created_by' => self::OWNER,
        ]);
    }

    private function link(Note|Folder $from, Note|Folder $to, string $type = 'related_to', string $by = self::OWNER): string
    {
        return $from->attachEntity($to, $type, [], ['created_by' => $by])->record_id;
    }

    /**
     * Note A and four links: A cites B, C related_to A, A related_to D, E cites A.
     *
     * @return array{0: string, 1: array<string, array{0: string, 1: string, 2: string}>} A's id; link id => [source, target, type]
     */
    private function noteWithFourLinks(): array
    {
        [$a, $b, $c, $d, $e] = array_map(fn (string $title): Note => $this->note($title), ['A', 'B', 'C', 'D', 'E']);
        $links = [];
        foreach ([[$a, $b, 'cites'], [$c, $a, 'related_to'], [$a, $d, 'related_to'], [$e, $a, 'cites']] as [$from, $to, $type]) {
            $links[$this->link($from, $to, $type)] = [$from->record_id, $to->record_id, $type];
        }

        return [$a->record_id, $links];
    }

    /**
     * @param  array<string, array{0: string, 1: string, 2: string}>  $links
     * @return array<string, array{0: string, 1: string}>
     */
    private function only(array $links, callable $keep): array
    {
        $kept = [];
        foreach ($links as $id => [$source, $target, $type]) {
            if ($keep($source, $target, $type)) {
                $kept[$id] = [$source, $target];
            }
        }

        return $this->sorted($kept);
    }

    /**
     * Each listed relationship's id => [its source's record_id, its target's record_id] as the
     * answer carries them (null: that end is null or not there).
     *
     * @param  array<int|string, array<string, mixed>>  $relationships
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function ends(array $relationships): array
    {
        $ends = [];
        foreach ($relationships as $rel) {
            $ends[(string) $rel['record_id']] = [$rel['source']['record_id'] ?? null, $rel['target']['record_id'] ?? null];
        }

        return $this->sorted($ends);
    }

    /**
     * @template T
     *
     * @param  array<string, T>  $byId
     * @return array<string, T>
     */
    private function sorted(array $byId): array
    {
        ksort($byId);

        return $byId;
    }

    /** @return array{0: mixed, 1: mixed, 2: mixed, 3: mixed, 4: mixed} metadata, priority, is_primary, subtype, updated_by */
    private function fields(string $relationshipId): array
    {
        $row = EntityRelationship::findOrFail($relationshipId);

        return [$row->metadata, $row->priority, $row->is_primary, $row->relationship_subtype, $row->updated_by];
    }

    private function live(string $relationshipId): bool
    {
        return DB::table('entity_relationships')->where('record_id', $relationshipId)->where('deleted', false)->exists();
    }

    /** @param  array<string, mixed>  $input */
    private function answer(string $action, IdentityUserContract $user, array $input, string ...$ids): JsonResponse
    {
        return $this->answerOn(new RelRouteProbe, $action, $user, $input, ...$ids);
    }

    /** @param  array<string, mixed>  $input */
    private function answerOn(RelRouteProbe $controller, string $action, IdentityUserContract $user, array $input, string ...$ids): JsonResponse
    {
        $request = Request::create('/api/relroute-probe', str_starts_with($action, 'list') ? 'GET' : 'POST', $input);
        $request->attributes->set('authenticated_user', $user);

        $response = $controller->{$action}($request, ...$ids);
        $this->assertInstanceOf(JsonResponse::class, $response);

        return $response;
    }

    /** @param  array<string, mixed>  $body */
    private function assertAnswer(int $status, array $body, JsonResponse $response, string $case = ''): void
    {
        $this->assertSame($status, $response->getStatusCode(), $case);
        $this->assertSame($body, $response->getData(true), $case);
    }
}

/** A controller using the trait over notes and folders. */
class RelRouteProbe extends BaseController
{
    use RelationshipControllerTrait;

    protected function findEntity(string $id): ?Model
    {
        return Note::withoutGlobalScopes()->find($id) ?? Folder::withoutGlobalScopes()->find($id);
    }
}

/** A controller whose own rules let anyone read and change any record (the extension points). */
class RelRouteOpenProbe extends RelRouteProbe
{
    protected function canReadRelationshipRecord($record, $user): bool
    {
        return $record instanceof Model;
    }

    protected function canUpdateRelationshipRecord($record, $user): bool
    {
        return $record instanceof Model;
    }
}

/** A target type over a table without partition_id or deleted columns. */
class RelRoutePlainRow extends Model
{
    protected $table = 'idempotency_keys';

    protected $primaryKey = 'record_id';

    protected $keyType = 'string';

    public $incrementing = false;
}
