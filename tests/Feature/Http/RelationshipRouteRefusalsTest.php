<?php

namespace NewSolari\Core\Tests\Feature\Http;

require_once __DIR__.'/../../Support/ContractUser.php';

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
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
 * The refusals of the relationship routes that no test reached (MUT8-CORE, 2026-12-08: the lines a
 * coverage run of core's suite left unrun, which mutation testing now counts). Called on a
 * controller that uses the trait over real notes and folders, as a user that is only the contract:
 *
 *  - a record of a partition the caller cannot reach is "Entity not found" (404) in all six
 *    actions, for a member and for an admin of another partition, and nothing is written;
 *  - a folder's links are changed (update, delete, sync) by its owner, a partition admin or a
 *    system user only: a write share passes the record rule, not the folder rule ("cannot modify
 *    this folder");
 *  - adding to a folder that the partition the caller works in does not show is "Target folder
 *    not found" (create, and sync naming the folder), for a system user too;
 *  - update answers 422 with the first problem of what it is sent, and changes nothing;
 *  - a delete by a caller without a user id is refused (400: the audit trail needs one);
 *  - the trait's default read and write rules refuse anything that is not a record; an end of a
 *    relationship that was not loaded is left as it is and the other end still redacted;
 *  - create_inverse refuses an unknown target type, and a target that does not exist, itself,
 *    whatever the controller's own target check let through.
 */
class RelationshipRouteRefusalsTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'p-relrefuse-a';

    private const Q = 'p-relrefuse-b';

    private const OWNER = 'u-relrefuse-owner';

    private const OTHER = 'u-relrefuse-other';

    private const ADMIN = 'u-relrefuse-admin';

    private const SYS = 'u-relrefuse-system';

    private const B_MEMBER = 'u-relrefuse-b-member';

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => self::P, 'name' => 'Relationship refusals A']);
        IdentityPartition::create(['record_id' => self::Q, 'name' => 'Relationship refusals B']);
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

    public function test_a_record_of_a_partition_the_caller_cannot_reach_is_not_found_in_every_action(): void
    {
        $note = $this->note('In A');
        $public = $this->note('Public in A', true);
        $rel = $this->link($note, $public);
        $notFound = ['value' => false, 'result' => 'Entity not found', 'code' => 404];
        $actions = [
            'listRelationships' => [[], [$note->record_id]],
            'listRelationshipsByType' => [[], [$note->record_id]],
            'createRelationship' => [['target_type' => 'notes', 'target_id' => $public->record_id, 'relationship_type' => 'cites'], [$note->record_id]],
            'updateRelationship' => [['priority' => 5], [$note->record_id, $rel]],
            'deleteRelationship' => [[], [$note->record_id, $rel]],
            'syncRelationships' => [['target_type' => 'notes', 'entities' => [$public->record_id], 'relationship_type' => 'cites'], [$note->record_id]],
        ];
        $callers = ['a member of B' => $this->bMember(), 'an admin of B' => new ContractUser('u-relrefuse-b-admin', self::Q, adminOf: [self::Q])];

        foreach ($callers as $who => $user) {
            foreach ($actions as $action => [$input, $ids]) {
                $this->assertAnswer(404, $notFound, $this->answer($action, $user, $input, ...$ids), "$action: $who");
            }
        }

        $this->assertSame([$rel], DB::table('entity_relationships')->pluck('record_id')->all());
        $this->assertTrue($this->live($rel));
        $this->assertSame(0, $this->priority($rel));
    }

    public function test_a_folders_links_are_changed_by_its_owner_an_admin_or_a_system_user_not_a_write_share_holder(): void
    {
        $folder = $this->folder('Private shelf');
        $this->share($folder, self::OTHER, 'write');
        $rel = $this->link($folder, $this->note('On the shelf', true));
        $cannotModify = ['value' => false, 'result' => 'Permission denied: cannot modify this folder', 'code' => 403];
        $sync = fn (string $title): array => ['target_type' => 'notes', 'entities' => [$this->note($title, true)->record_id], 'relationship_type' => 'cites'];

        // a write share passes the record rule (it writes a note's links), not the folder rule
        $this->assertAnswer(403, $cannotModify, $this->answer('updateRelationship', $this->other(), ['priority' => 7], $folder->record_id, $rel), 'update');
        $this->assertAnswer(403, $cannotModify, $this->answer('deleteRelationship', $this->other(), [], $folder->record_id, $rel), 'delete');
        $this->assertAnswer(403, $cannotModify, $this->answer('syncRelationships', $this->other(), $sync('Not added'), $folder->record_id), 'sync');
        $this->assertSame([$rel], DB::table('entity_relationships')->pluck('record_id')->all());
        $this->assertSame(0, $this->priority($rel));

        $priority = 0;
        foreach (['system user' => $this->system(), 'partition admin' => $this->admin(), 'owner' => $this->owner()] as $who => $user) {
            $priority++;
            $response = $this->answer('updateRelationship', $user, ['priority' => $priority], $folder->record_id, $rel);
            $this->assertSame(200, $response->getStatusCode(), "update by the $who: ".$response->getContent());
            $this->assertSame($priority, $this->priority($rel), "update by the $who");

            $shelved = $this->link($folder, $this->note("Shelved for the $who", true));
            $this->assertAnswer(200, ['value' => true, 'result' => 'Relationship deleted successfully', 'code' => 200],
                $this->answer('deleteRelationship', $user, [], $folder->record_id, $shelved), "delete by the $who");
            $this->assertFalse($this->live($shelved), "delete by the $who");

            $response = $this->answer('syncRelationships', $user, $sync("Synced by the $who"), $folder->record_id);
            $this->assertSame(200, $response->getStatusCode(), "sync by the $who: ".$response->getContent());
            $this->assertSame(1, $response->getData(true)['result']['attached_count'], "sync by the $who");
        }
    }

    public function test_adding_to_a_folder_the_partition_the_caller_works_in_does_not_show_is_target_folder_not_found(): void
    {
        $note = $this->note('Mine');
        $folder = $this->folder('Shelf in A');
        $create = ['target_type' => 'folders', 'target_id' => $folder->record_id, 'relationship_type' => 'related_to'];
        $sync = ['target_type' => 'folders', 'entities' => [$folder->record_id], 'relationship_type' => 'related_to'];

        // a system user working in partition B (the partition its queries are scoped to)
        Context::add('partition_id', self::Q);
        try {
            $this->assertAnswer(404, ['value' => false, 'result' => 'Target folder not found', 'code' => 404],
                $this->answer('createRelationship', $this->system(), $create, $note->record_id), 'create');
            $this->assertAnswer(404, ['value' => false, 'result' => 'Target folder not found: '.$folder->record_id, 'code' => 404],
                $this->answer('syncRelationships', $this->system(), $sync, $note->record_id), 'sync');
        } finally {
            Context::forget('partition_id');
        }
        $this->assertSame(0, DB::table('entity_relationships')->count());

        // working in partition A, the same requests add the note to the folder
        Context::add('partition_id', self::P);
        try {
            $created = $this->answer('createRelationship', $this->system(), $create, $note->record_id);
            $this->assertSame(201, $created->getStatusCode(), (string) $created->getContent());
            $synced = $this->answer('syncRelationships', $this->system(), $sync, $note->record_id);
            $this->assertSame(200, $synced->getStatusCode(), (string) $synced->getContent());
        } finally {
            Context::forget('partition_id');
        }
        $this->assertSame(1, DB::table('entity_relationships')->where('deleted', false)->count());
    }

    public function test_update_answers_422_with_the_first_problem_of_what_it_is_sent_and_changes_nothing(): void
    {
        $note = $this->note('A');
        $rel = $this->link($note, $this->note('B'));
        $problem = fn (string $field, mixed $value, string $rule): string => 'Validation failed: '.Validator::make([$field => $value], [$field => $rule])->errors()->first($field);
        $cases = [
            [['priority' => -1], $problem('priority', -1, 'integer|min:0')],
            [['priority' => 'high'], $problem('priority', 'high', 'integer')],
            [['is_primary' => 'perhaps'], $problem('is_primary', 'perhaps', 'boolean')],
            [['relationship_subtype' => str_repeat('x', 65)], $problem('relationship_subtype', str_repeat('x', 65), 'string|max:64')],
            [['metadata' => 'not an object'], $problem('metadata', 'not an object', 'array')],
        ];

        foreach ($cases as [$input, $message]) {
            $this->assertAnswer(422, ['value' => false, 'result' => $message, 'code' => 422],
                $this->answer('updateRelationship', $this->owner(), $input, $note->record_id, $rel), (string) json_encode($input));
        }

        $row = EntityRelationship::findOrFail($rel);
        $this->assertSame([[], 0, false, null, null], [$row->metadata, $row->priority, $row->is_primary, $row->relationship_subtype, $row->updated_by]);
    }

    public function test_a_delete_by_a_caller_without_a_user_id_is_refused_for_the_audit_trail(): void
    {
        $note = $this->note('A');
        $rel = $this->link($note, $this->note('B'));

        // a partition admin may otherwise delete it (every check before the audit trail passes)
        $this->assertAnswer(400, ['value' => false, 'result' => 'Cannot delete: User ID required for audit trail', 'code' => 400],
            $this->answer('deleteRelationship', new ContractUser('', self::P, adminOf: [self::P]), [], $note->record_id, $rel));
        $this->assertTrue($this->live($rel));
    }

    public function test_the_default_rules_refuse_anything_that_is_not_a_record(): void
    {
        $probe = new RelRefusalProbe;
        $note = $this->note('Mine');

        $this->assertSame([true, true], [$probe->readable($note, $this->owner()), $probe->writable($note, $this->owner())]);
        foreach (['null' => null, 'its id' => $note->record_id, 'its attributes' => $note->getAttributes()] as $what => $notARecord) {
            // even for a system user, who may read and change every record
            $this->assertSame([false, false], [$probe->readable($notARecord, $this->system()), $probe->writable($notARecord, $this->system())], $what);
        }
    }

    public function test_an_end_that_was_not_loaded_is_left_as_it_is_and_the_other_end_still_redacted(): void
    {
        $mine = $this->note('Mine');
        $theirs = $this->note('Theirs, private', false, self::OTHER);
        $this->link($mine, $theirs, 'related_to');
        $this->link($theirs, $mine, 'cites');
        $probe = new RelRefusalProbe;
        $withTarget = fn (): Collection => EntityRelationship::where('source_id', $mine->record_id)->with('target')->get();
        $withSource = fn (): Collection => EntityRelationship::where('target_id', $mine->record_id)->with('source')->get();

        $out = $probe->redact($withTarget(), $mine, $this->owner())->sole();
        $this->assertInstanceOf(EntityRelationship::class, $out);
        $this->assertFalse($out->relationLoaded('source'), 'the end not loaded is left as it is');
        $this->assertTrue($out->relationLoaded('target'));
        $this->assertNull($out->getRelation('target'), 'their private note is redacted');

        $in = $probe->redact($withSource(), $mine, $this->owner())->sole();
        $this->assertInstanceOf(EntityRelationship::class, $in);
        $this->assertNull($in->getRelation('source'), 'their private note is redacted');
        $this->assertFalse($in->relationLoaded('target'), 'the end not loaded is left as it is');

        // an end the caller may read is kept
        $kept = $probe->redact($withTarget(), $mine, $this->other())->sole();
        $this->assertInstanceOf(EntityRelationship::class, $kept);
        $target = $kept->getRelation('target');
        $this->assertInstanceOf(Note::class, $target);
        $this->assertSame($theirs->record_id, $target->record_id);
    }

    public function test_create_inverse_refuses_an_unknown_type_or_a_missing_target_whatever_the_target_check_let_through(): void
    {
        $note = $this->note('Mine');
        $lenient = new RelRefusalLenientProbe;
        $ask = fn (string $targetType): array => [
            'target_type' => $targetType, 'target_id' => (string) Str::uuid(), 'relationship_type' => 'related_to', 'create_inverse' => true,
        ];

        $this->assertAnswer(422, ['value' => false, 'result' => 'Validation failed: unknown target_type', 'code' => 422],
            $this->answerOn($lenient, 'createRelationship', $this->owner(), $ask('no-such-type'), $note->record_id), 'unknown type');
        // a system user may change every record, but there is no record to change
        $this->assertAnswer(403, ['value' => false, 'result' => 'Permission denied: create_inverse needs edit access to the target', 'code' => 403],
            $this->answerOn($lenient, 'createRelationship', $this->system(), $ask('notes'), $note->record_id), 'no such note');
        $this->assertSame(0, DB::table('entity_relationships')->count());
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

    private function note(string $title, bool $public = false, string $by = self::OWNER): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::P,
            'created_by' => $by,
            'title' => $title,
            'content' => $title.' body',
            'is_public' => $public,
        ])->save();

        return $note->fresh() ?? $note;
    }

    private function folder(string $name): Folder
    {
        $folder = new Folder;
        $folder->forceFill([
            'record_id' => (string) Str::uuid(),
            'partition_id' => self::P,
            'created_by' => self::OWNER,
            'name' => $name,
            'path' => '/'.$name,
            'is_public' => false,
        ])->save();

        return $folder->fresh() ?? $folder;
    }

    private function share(Folder $record, string $with, string $permission): void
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

    private function link(Note|Folder $from, Note|Folder $to, string $type = 'related_to'): string
    {
        return $from->attachEntity($to, $type, [], ['created_by' => self::OWNER])->record_id;
    }

    private function priority(string $relationshipId): mixed
    {
        return EntityRelationship::findOrFail($relationshipId)->priority;
    }

    private function live(string $relationshipId): bool
    {
        return DB::table('entity_relationships')->where('record_id', $relationshipId)->where('deleted', false)->exists();
    }

    /** @param  array<string, mixed>  $input */
    private function answer(string $action, IdentityUserContract $user, array $input, string ...$ids): JsonResponse
    {
        return $this->answerOn(new RelRefusalProbe, $action, $user, $input, ...$ids);
    }

    /** @param  array<string, mixed>  $input */
    private function answerOn(RelRefusalProbe $controller, string $action, IdentityUserContract $user, array $input, string ...$ids): JsonResponse
    {
        $request = Request::create('/api/relrefuse-probe', str_starts_with($action, 'list') ? 'GET' : 'POST', $input);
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

/** A controller using the trait over notes and folders, with its protected rules callable. */
class RelRefusalProbe extends BaseController
{
    use RelationshipControllerTrait;

    protected function findEntity(string $id): ?Model
    {
        return Note::withoutGlobalScopes()->find($id) ?? Folder::withoutGlobalScopes()->find($id);
    }

    public function readable(mixed $record, IdentityUserContract $user): bool
    {
        return $this->canReadRelationshipRecord($record, $user);
    }

    public function writable(mixed $record, IdentityUserContract $user): bool
    {
        return $this->canUpdateRelationshipRecord($record, $user);
    }

    /**
     * @param  Collection<int, EntityRelationship>  $relationships
     * @return Collection<int, EntityRelationship>
     */
    public function redact(Collection $relationships, Model $entity, IdentityUserContract $user): Collection
    {
        return $this->redactUnreadableRelationshipEnds($relationships, $entity, $user);
    }
}

/** A controller whose own target check lets every target through. */
class RelRefusalLenientProbe extends RelRefusalProbe
{
    protected function validateRelationshipTargets(string $targetType, array $targetIds, $entity, $user): ?JsonResponse
    {
        return null;
    }
}
