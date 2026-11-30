<?php

namespace NewSolari\Core\Tests\Unit\Validation;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use NewSolari\Core\Validation\ReadableRecord;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ReadableRecord accepts the id as stored, not another spelling of it. MySQL's
 * utf8mb4_unicode_ci compares case- and trailing-space-insensitively, so the rule's
 * `where(record_id, $value)` found 'abc-0001' for 'ABC-0001' (or 'abc-0001 ') and the request
 * stored that spelling as its reference, which PHP's === (and SQLite) never match. Found by
 * RecordAccessPropertyTest under `solari test-backend core --db=mysql`; on SQLite this passed.
 */
class ReadableRecordExactIdTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function only_the_stored_spelling_of_an_id_is_accepted(): void
    {
        $partition = IdentityPartition::create(['record_id' => 'rr-exact-partition', 'name' => 'Exact']);
        $user = IdentityUser::create([
            'record_id' => 'rr-exact-user', 'partition_id' => $partition->record_id, 'username' => 'rrexact',
            'email' => 'rrexact@example.test', 'password_hash' => 'password', 'is_active' => true,
        ]);
        DB::table('notes')->insert([
            'record_id' => 'rr-exact-note-0001', 'partition_id' => $partition->record_id, 'title' => 'Mine',
            'content' => 'x', 'created_by' => $user->record_id, 'is_public' => false, 'deleted' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $rule = fn () => ReadableRecord::table('notes', $user->fresh(), $partition->record_id, ['note', 'notes']);

        $this->assertTrue(Validator::make(['id' => 'rr-exact-note-0001'], ['id' => [$rule()]])->passes(), 'the stored id');
        foreach (['RR-EXACT-NOTE-0001', 'Rr-Exact-Note-0001', 'rr-exact-note-0001 '] as $spelling) {
            $this->assertTrue(Validator::make(['id' => $spelling], ['id' => [$rule()]])->fails(), var_export($spelling, true));
        }
    }
}
