<?php

namespace NewSolari\Core\Tests\Unit\Entity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * '' for a date or date-time attribute is stored as null. Eloquent formats a date attribute only
 * when the value is truthy, so '' was written as it is: MySQL refuses it ("Incorrect datetime
 * value: ''", a 500), SQLite stored the empty string. HTTP input is converted to null before it
 * gets here (ConvertEmptyStringsToNull); a writer outside a request (a command, a job, a service
 * call) was not. Run on MySQL too: `docker/bin/solari test-backend core --db=mysql`.
 */
class EmptyDateAttributeTest extends TestCase
{
    use RefreshDatabase;

    private IdentityUser $user;

    protected function setUp(): void
    {
        parent::setUp();

        $partition = IdentityPartition::create(['record_id' => 'partition-empty-date', 'name' => 'Empty Date']);
        $this->user = IdentityUser::create([
            'record_id' => 'user-empty-date',
            'partition_id' => $partition->record_id,
            'username' => 'emptydate',
            'email' => 'emptydate@example.com',
            'password_hash' => 'password',
            'is_active' => true,
            'locked_until' => '2026-12-01 10:00:00',
        ]);
    }

    public function test_an_empty_string_datetime_is_stored_as_null(): void
    {
        $this->user->locked_until = '';
        $this->user->save();

        $this->assertNull($this->user->fresh()?->getRawOriginal('locked_until'));
        $this->assertNull($this->user->fresh()?->locked_until);
    }

    public function test_an_empty_string_datetime_given_to_update_is_stored_as_null(): void
    {
        $this->user->update(['locked_until' => '', 'last_failed_login_at' => '']);

        $fresh = $this->user->fresh();
        $this->assertNull($fresh?->getRawOriginal('locked_until'));
        $this->assertNull($fresh?->getRawOriginal('last_failed_login_at'));
    }

    public function test_an_empty_string_calendar_date_is_stored_as_null(): void
    {
        $asDate = new class extends IdentityUser
        {
            /** @var array<string, string> */
            protected $casts = ['locked_until' => 'date'];
        };
        $row = $asDate->newQuery()->withoutGlobalScopes()->where('record_id', $this->user->record_id)->firstOrFail();

        $row->locked_until = '';
        $row->save();

        $this->assertNull($this->user->fresh()?->getRawOriginal('locked_until'));
    }

    public function test_a_real_date_and_a_non_date_empty_string_are_unchanged(): void
    {
        $this->user->locked_until = '2026-12-24 08:30:00';
        $this->user->first_name = ''; // not a date: stored as given
        $this->user->save();

        $fresh = $this->user->fresh();
        $this->assertSame('2026-12-24 08:30:00', $fresh?->locked_until?->format('Y-m-d H:i:s'));
        $this->assertSame('', $fresh?->getRawOriginal('first_name'));
    }
}
