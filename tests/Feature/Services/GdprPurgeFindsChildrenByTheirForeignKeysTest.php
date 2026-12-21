<?php

namespace NewSolari\Core\Tests\Feature\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Services\ArchiveService;
use NewSolari\Core\Services\GdprPurgeResult;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A GDPR purge finds a record's children by the child's foreign keys to it too, not by the naming rule
 * (<parent singular>_id) alone: on the suite's real tables, with webos/config/archive.php's own cascades
 * (W8A CORE-GDPR, 2026-12-21; lane CORE-MUT2 found it):
 *
 * - people cascades to person_addresses, person_emails and person_phones, which name a person by person_id,
 *   a foreign key to people.record_id (the people module's create_people_tables migration). The naming rule
 *   spells it people_id, so the details were skipped and the key refused the person's delete (SQLite
 *   "FOREIGN KEY constraint failed", MySQL 1451): no person with a detail could be erased, by id or with
 *   the user who made them (unless that user had made every detail too);
 * - task_dependencies names a task by task_id and by dependent_task_id, both foreign keys to tasks: the
 *   purge deleted the rows naming it by task_id only, so a task another task depended on could not be erased.
 *
 * That every configured cascade is found this way: GdprCascadesFindTheirChildrenTest.
 */
class GdprPurgeFindsChildrenByTheirForeignKeysTest extends TestCase
{
    use RefreshDatabase;

    private const PARTITION = 'part-gdpr-fk-0000-0000-000000000001';

    private const ADDRESS = ['partition_id' => self::PARTITION, 'address_type' => 'home', 'street_address' => '1 Street',
        'city' => 'City', 'state' => 'State', 'postal_code' => '1', 'country' => 'X'];

    private function person(string $id, string $createdBy): void
    {
        DB::table('people')->insert(['record_id' => $id, 'first_name' => 'Ada', 'last_name' => $id,
            'partition_id' => self::PARTITION, 'created_by' => $createdBy]);
    }

    private function address(string $id, string $person, string $createdBy): void
    {
        DB::table('person_addresses')->insert(['record_id' => $id, 'person_id' => $person, 'created_by' => $createdBy] + self::ADDRESS);
    }

    private function email(string $id, string $person, string $createdBy): void
    {
        DB::table('person_emails')->insert(['record_id' => $id, 'person_id' => $person, 'created_by' => $createdBy,
            'email_type' => 'home', 'email_address' => "{$id}@example.com"]);
    }

    private function phone(string $id, string $person, string $createdBy): void
    {
        DB::table('person_phones')->insert(['record_id' => $id, 'person_id' => $person, 'created_by' => $createdBy,
            'phone_type' => 'home', 'phone_number' => '555-0100']);
    }

    /** @return array<string, string> a task_dependencies row's columns but its key */
    private static function dependency(string $task, string $dependent): array
    {
        return ['task_id' => $task, 'dependent_task_id' => $dependent, 'dependency_type' => 'finish_to_start', 'created_by' => 'gp-u1'];
    }

    /** @return array<string, list<string>> each table's ids, in order (original_record_id in an archive) */
    private static function left(string ...$tables): array
    {
        $out = [];
        foreach ($tables as $table) {
            $key = str_ends_with($table, '_archive') ? 'original_record_id' : 'record_id';
            $out[$table] = array_map('strval', DB::table($table)->orderBy($key)->pluck($key)->all());
        }

        return $out;
    }

    /** @return array{bool, int, int, int, string} */
    private static function answer(GdprPurgeResult $result): array
    {
        return [$result->success, $result->mainDeleted, $result->archiveDeleted, $result->cascadeDeleted, $result->message];
    }

    private const PEOPLE = ['people', 'person_addresses', 'person_emails', 'person_phones', 'people_archive', 'person_addresses_archive'];

    #[Test]
    public function test_a_persons_purge_takes_their_addresses_emails_phones_and_archived_addresses(): void
    {
        $this->person('gp-p1', 'gp-u1');
        $this->person('gp-p2', 'gp-u1');
        $this->address('gp-a1', 'gp-p1', 'gp-u2');
        $this->address('gp-a9', 'gp-p2', 'gp-u2');
        $this->email('gp-e1', 'gp-p1', 'gp-u2');
        $this->email('gp-e9', 'gp-p2', 'gp-u2');
        $this->phone('gp-h1', 'gp-p1', 'gp-u2');
        DB::table('people_archive')->insert(['original_record_id' => 'gp-p1', 'first_name' => 'Ada', 'last_name' => 'old',
            'partition_id' => self::PARTITION, 'created_by' => 'gp-u1']);
        // gp-a1's archive copy, an address of gp-p1's archived before (no longer in person_addresses), gp-p2's
        DB::table('person_addresses_archive')->insert([
            ['original_record_id' => 'gp-a1', 'person_id' => 'gp-p1', 'created_by' => 'gp-u2'] + self::ADDRESS,
            ['original_record_id' => 'gp-a5', 'person_id' => 'gp-p1', 'created_by' => 'gp-u2'] + self::ADDRESS,
            ['original_record_id' => 'gp-a8', 'person_id' => 'gp-p2', 'created_by' => 'gp-u2'] + self::ADDRESS,
        ]);

        $result = app(ArchiveService::class)->gdprPurge('people', 'gp-p1');

        // children: the address's copy, the archived address, the address, the email, the phone
        $this->assertSame([true, 1, 1, 5, 'GDPR purge completed successfully'], self::answer($result));
        $this->assertSame([
            'people' => ['gp-p2'], 'person_addresses' => ['gp-a9'], 'person_emails' => ['gp-e9'], 'person_phones' => [],
            'people_archive' => [], 'person_addresses_archive' => ['gp-a8'],
        ], self::left(...self::PEOPLE));
    }

    #[Test]
    public function test_a_users_purge_takes_the_details_of_their_people_whoever_made_them(): void
    {
        $this->person('gp-p1', 'gp-u1'); // the user's, with details another user made
        $this->person('gp-p2', 'gp-u2'); // another user's, with a phone the user made
        $this->address('gp-a1', 'gp-p1', 'gp-u2');
        $this->email('gp-e1', 'gp-p1', 'gp-u2');
        $this->phone('gp-h2', 'gp-p2', 'gp-u1');
        $this->phone('gp-h9', 'gp-p2', 'gp-u2');

        $result = app(ArchiveService::class)->gdprPurgeByUser('gp-u1');

        // the user's rows gp-h2 and gp-p1, and gp-p1's two details
        $this->assertSame([true, 2, 0, 2, 'GDPR purge by user completed successfully'], self::answer($result));
        $this->assertSame([
            'people' => ['gp-p2'], 'person_addresses' => [], 'person_emails' => [], 'person_phones' => ['gp-h9'],
            'people_archive' => [], 'person_addresses_archive' => [],
        ], self::left(...self::PEOPLE));
    }

    #[Test]
    public function test_a_tasks_purge_takes_the_dependencies_naming_it_either_way(): void
    {
        foreach (['gp-t1', 'gp-t2', 'gp-t3'] as $task) {
            DB::table('tasks')->insert(['record_id' => $task, 'title' => $task, 'partition_id' => self::PARTITION, 'created_by' => 'gp-u1']);
        }
        DB::table('task_dependencies')->insert([
            ['record_id' => 'gp-d1'] + self::dependency('gp-t1', 'gp-t2'), // gp-t1 depends on gp-t2
            ['record_id' => 'gp-d2'] + self::dependency('gp-t3', 'gp-t1'), // gp-t3 on gp-t1
            ['record_id' => 'gp-d9'] + self::dependency('gp-t2', 'gp-t3'),
        ]);
        // archived before (no longer in task_dependencies): one naming gp-t1 each way, one not
        DB::table('task_dependencies_archive')->insert([
            ['original_record_id' => 'gp-d4'] + self::dependency('gp-t1', 'gp-t3'),
            ['original_record_id' => 'gp-d5'] + self::dependency('gp-t2', 'gp-t1'),
            ['original_record_id' => 'gp-d8'] + self::dependency('gp-t2', 'gp-t3'),
        ]);

        $result = app(ArchiveService::class)->gdprPurge('tasks', 'gp-t1');

        // children: the two archived dependencies, the two dependencies
        $this->assertSame([true, 1, 0, 4, 'GDPR purge completed successfully'], self::answer($result));
        $this->assertSame(['tasks' => ['gp-t2', 'gp-t3'], 'task_dependencies' => ['gp-d9'], 'task_dependencies_archive' => ['gp-d8']],
            self::left('tasks', 'task_dependencies', 'task_dependencies_archive'));
    }
}
