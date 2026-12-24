<?php

namespace NewSolari\Core\Tests\Feature\Deletion;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Notes\Models\Note;
use NewSolari\Notes\NotesPlugin;
use Tests\TestCase;

/**
 * A case deleted with the records made from it while another request deletes one of them (INVS-41).
 * The note's own delete writes its shares, then the note; the case's delete locks the note, then
 * writes its shares: a deadlock, whose victim MySQL rolls back whole. Until 2026-12-24 Shareable
 * caught that error and went on, so the case's delete committed the rest one by one, outside any
 * transaction, and answered an error. Now the error leaves the transaction, which runs again.
 *
 * The other request is a forked process on its own connection. The rows are committed (this test's
 * connection is not the one RefreshDatabase wraps) and deleted afterwards. Run with
 * `docker/bin/solari test-backend core --db=mysql`.
 */
class DeletedCaseLosesADeadlockMySqlTest extends TestCase
{
    use RefreshDatabase;

    private const CONNECTION = 'case_deadlock';

    private const NOTES = ['cdl-note-1', 'cdl-note-2', 'cdl-note-3'];

    private string $default = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql' || ! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('needs MySQL row locks and a second process: run `docker/bin/solari test-backend core --db=mysql`');
        }
        $this->default = DB::getDefaultConnection();
        config(['database.connections.'.self::CONNECTION => config("database.connections.{$this->default}")]);
        DB::setDefaultConnection(self::CONNECTION);

        $made = ['partition_id' => 'cdl-part', 'created_by' => 'cdl-user', 'source_plugin' => 'investigations-meta-app', 'source_record_id' => 'cdl-case'];
        IdentityPartition::create(['record_id' => 'cdl-part', 'name' => 'cdl', 'description' => 't']);
        IdentityUser::create(['record_id' => 'cdl-user', 'partition_id' => 'cdl-part', 'username' => 'cdluser', 'email' => 'cdl@example.com',
            'password_hash' => 'password', 'is_active' => true]);
        DB::table('identity_users')->where('record_id', 'cdl-user')->update(['is_system_user' => true]);
        Investigation::create(['record_id' => 'cdl-case', 'title' => 'x', 'case_number' => 'cdl', 'partition_id' => 'cdl-part', 'created_by' => 'cdl-user']);
        foreach (self::NOTES as $id) {
            (new Note)->forceFill(['record_id' => $id, 'title' => 'x', 'content' => 'x'] + $made)->save();
        }
        // enough shares that the note's own delete has changed more rows: InnoDB rolls back the other one
        $user = (array) DB::table('identity_users')->where('record_id', 'cdl-user')->first();
        foreach (range(1, 30) as $i) {
            DB::table('identity_users')->insert(['record_id' => "cdl-with-{$i}", 'username' => "cdlwith{$i}", 'email' => "cdl{$i}@example.com"] + $user);
            DB::table('record_shares')->insert(['record_id' => "cdl-share-{$i}", 'shareable_type' => 'note', 'shareable_id' => 'cdl-note-1',
                'shared_with_user_id' => "cdl-with-{$i}", 'shared_by' => 'cdl-user', 'permission' => 'read', 'partition_id' => 'cdl-part',
                'created_by' => 'cdl-user', 'deleted' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function tearDown(): void
    {
        if ($this->default !== '') {
            foreach (['record_shares', 'notes', 'investigations', 'identity_users'] as $table) {
                DB::table($table)->where('partition_id', 'cdl-part')->delete();
            }
            DB::table('identity_partitions')->where('record_id', 'cdl-part')->delete();
            DB::table(DeletionLedger::TABLE)->where('member_id', 'like', 'cdl-%')->delete();
            DB::purge(self::CONNECTION);
            DB::setDefaultConnection($this->default);
        }
        parent::tearDown();
    }

    public function test_a_deletion_that_loses_a_deadlock_is_undone_and_done_again_whole(): void
    {
        $signal = tempnam(sys_get_temp_dir(), 'cdl');
        $this->assertIsString($signal);
        DB::purge(self::CONNECTION);
        $child = pcntl_fork();
        if ($child === 0) {
            try {
                $this->deleteTheNoteSlowly($signal);
            } finally {
                posix_kill(getmypid(), SIGKILL); // no shutdown: it would close the parent's connections
            }
        }
        for ($i = 0; $i < 200 && file_get_contents($signal) === ''; $i++) {
            usleep(50_000);
        }
        $this->assertSame('shares written', file_get_contents($signal));

        $deadlocks = 0;
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$deadlocks): void {
            $deadlocks += (int) (is_string($log->context['error'] ?? null) && str_contains($log->context['error'], 'Deadlock found'));
        });
        try {
            $answer = (new InvestigationsPlugin)->deleteContainerItem(Investigation::findOrFail('cdl-case'), IdentityUser::findOrFail('cdl-user'), true);
        } catch (\Exception $e) {
            $answer = $e->getMessage();
        }
        pcntl_waitpid($child, $status);
        $other = file_get_contents($signal);
        unlink($signal);

        $this->assertSame('note deleted', $other, 'the other request won');
        $this->assertSame(1, $deadlocks, 'this one was the deadlock\'s victim, once');
        $this->assertSame(['deleted' => 2, 'kept' => 0], $answer, 'the first note went by the other request');
        $this->assertSame([], DB::table('notes')->where('partition_id', 'cdl-part')->where('deleted', false)->pluck('record_id')->all());
        $this->assertSame(1, DB::table('investigations')->where('record_id', 'cdl-case')->where('deleted', true)->count());
        $this->assertSame(30, DB::table('record_shares')->where('partition_id', 'cdl-part')->where('deleted', true)->count());
        // one deletion took the case and the two notes; the other the first note
        $batch = DB::table(DeletionLedger::TABLE)->where('member_id', 'cdl-case')->value('batch_id');
        $this->assertSame(['cdl-case', 'cdl-note-2', 'cdl-note-3'], DB::table(DeletionLedger::TABLE)->where('batch_id', $batch)->orderBy('member_id')->pluck('member_id')->all());
    }

    /** The other request: it deletes the first note, and waits between the note's shares and the note until the case's delete has the note. */
    private function deleteTheNoteSlowly(string $signal): void
    {
        DB::purge(self::CONNECTION);
        DB::listen(function (QueryExecuted $query) use ($signal): void {
            if (str_starts_with($query->sql, 'update `record_shares`') && file_get_contents($signal) === '') {
                file_put_contents($signal, 'shares written');
                usleep(2_000_000);
            }
        });
        try {
            (new NotesPlugin)->deleteDataItem(Note::findOrFail('cdl-note-1'), IdentityUser::findOrFail('cdl-user'));
            file_put_contents($signal, 'note deleted');
        } catch (\Throwable $e) {
            file_put_contents($signal, $e->getMessage());
        }
    }
}
