<?php

namespace NewSolari\Core\Tests\Unit\Validation;

require_once __DIR__.'/../../Support/RefreshDatabaseWithProbeTables.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use NewSolari\Core\Tests\Support\RefreshDatabaseWithProbeTables;
use NewSolari\Core\Validation\ReadableRecord;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * How ReadableRecord refuses, and what it compares:
 *  - one message per refusal: a caller that is no user, or has no partition to look in, gets
 *    "The selected :attribute is invalid." once and nothing is looked up;
 *  - a table this service does not have is named in the message;
 *  - the value is matched as text against the column as stored, and only an id read back as text
 *    or an integer counts: another spelling of an integer key ('01', '1.0') is refused, and a
 *    value the column holds as a float is no id. (MySQL compares a text column with an int
 *    numerically - 7 matches '07' and '7abc' - so the value is bound as text; a BLOB key, which
 *    SQLite does not convert either, shows the same on SQLite.)
 */
class ReadableRecordRefusalTest extends TestCase
{
    use RefreshDatabaseWithProbeTables;

    private const P = 'part-rr-refusal-0000-000000000001';

    private const TABLE = 'coresup_rr_rows';

    private IdentityUser $owner;

    private IdentityUser $member;

    protected function probeTables(): array
    {
        return [self::TABLE => function (Blueprint $table) {
            $table->increments('id');
            $table->string('record_id');
            $table->binary('code')->nullable();
            $table->float('score')->nullable();
            $table->string('partition_id');
            $table->string('created_by')->nullable();
            $table->boolean('is_public')->default(false);
            $table->boolean('deleted')->default(false);
        }];
    }

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::P, 'name' => 'Refusals']);
        $this->owner = $this->user('rr_ref_owner');
        $this->member = $this->user('rr_ref_member');

        DB::table(self::TABLE)->insert([
            'record_id' => 'row-1', 'code' => '7', 'score' => 5.5, 'partition_id' => self::P,
            'created_by' => $this->owner->record_id, 'is_public' => false, 'deleted' => false,
        ]);
        DB::table('notes')->insert([
            'record_id' => 'rr-ref-private-note', 'partition_id' => self::P, 'title' => 'Private',
            'content' => 'x', 'created_by' => $this->owner->record_id, 'is_public' => false, 'deleted' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function user(string $name): IdentityUser
    {
        return IdentityUser::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::P, 'username' => $name,
            'email' => "{$name}@example.test", 'password_hash' => 'password', 'is_active' => true,
        ])->fresh();
    }

    /** @return list<string> the messages for 'id' */
    private static function errors(mixed $value, ReadableRecord $rule): array
    {
        return Validator::make(['id' => $value], ['id' => [$rule]])->errors()->get('id');
    }

    private function row(string $column): ReadableRecord
    {
        return ReadableRecord::table(self::TABLE, $this->owner, self::P, ['coresup_rr_row'])->column($column);
    }

    /**
     * The statements of the query log that read the notes table: the record lookup.
     *
     * @return list<string>
     */
    private static function recordLookups(): array
    {
        return array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $sql) => preg_match('/["`]notes["`]/', $sql) === 1,
        ));
    }

    #[Test]
    public function test_a_caller_who_is_no_user_is_refused_once(): void
    {
        DB::enableQueryLog();
        foreach (['no one' => null, 'not a user' => new \stdClass] as $case => $caller) {
            foreach (['rr-ref-private-note', 'rr-ref-missing'] as $id) {
                DB::flushQueryLog();
                $this->assertSame(
                    ['The selected id is invalid.'],
                    self::errors($id, ReadableRecord::table('notes', $caller, self::P, ['note', 'notes'])),
                    "{$case}, {$id}",
                );
                $this->assertSame([], self::recordLookups(), "{$case}, {$id}: nothing is looked up");
            }
        }
    }

    #[Test]
    public function test_a_caller_with_no_partition_to_look_in_is_refused_once(): void
    {
        DB::enableQueryLog();
        foreach (['rr-ref-private-note', 'rr-ref-missing'] as $id) {
            DB::flushQueryLog();
            $this->assertSame(['The selected id is invalid.'], self::errors($id, ReadableRecord::table('notes', $this->member, null, ['note', 'notes'])), $id);
            $this->assertSame([], self::recordLookups(), "{$id}: nothing is looked up");
        }
        // the control: with a partition the record is looked up
        DB::flushQueryLog();
        self::errors('rr-ref-private-note', ReadableRecord::table('notes', $this->member, self::P, ['note', 'notes']));
        $this->assertNotSame([], self::recordLookups(), 'the lookup this test watches for');
    }

    #[Test]
    public function test_a_table_this_service_does_not_have_is_named(): void
    {
        $this->assertSame(
            ['The id cannot be verified: the coresup_no_such_table table is not available to this service.'],
            self::errors('x-1', ReadableRecord::table('coresup_no_such_table', $this->owner, self::P)),
        );
    }

    #[Test]
    public function test_an_integer_key_matches_its_digits_only(): void
    {
        $this->assertSame([], self::errors(1, $this->row('id')), 'the int');
        $this->assertSame([], self::errors('1', $this->row('id')), 'its digits');
        foreach (['01', '1.0', '+1'] as $spelling) {
            $this->assertSame(['The selected id is invalid.'], self::errors($spelling, $this->row('id')), $spelling);
        }
    }

    #[Test]
    public function test_the_value_is_matched_as_text(): void
    {
        $this->assertSame([], self::errors('7', $this->row('code')), 'the stored text');
        $this->assertSame([], self::errors(7, $this->row('code')), 'an int names the id that is its digits');
        $this->assertSame(['The selected id is invalid.'], self::errors('07', $this->row('code')));
    }

    #[Test]
    public function test_a_value_read_back_as_a_float_is_no_id(): void
    {
        $this->assertSame(['The selected id is invalid.'], self::errors('5.5', $this->row('score')));
    }
}
