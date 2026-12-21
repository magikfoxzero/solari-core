<?php

namespace NewSolari\Core\Tests\Support;

require_once __DIR__.'/ContractUser.php';

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Notes\Models\Note;

/**
 * The records core's write-lock probes act on, in the probe's SQLite file (SqliteWriteWindow: call
 * openSqliteWindow() first, which makes that file's connection the default): one partition, its owner
 * (a system user: every permission, as folders' probe) and a second member, and notes of the owner.
 * Notes, because a note uses HasUnifiedRelationships and Shareable, whose 'deleting' listeners read before
 * the delete writes (the core paths these probes pin), and because 'notes' is a type RecentlyDeleted lists.
 */
trait WindowWorld
{
    private const WINDOW_PARTITION = 'p-window';

    private const WINDOW_OWNER = 'u-window-owner';

    private const WINDOW_MEMBER = 'u-window-member';

    private function windowWorld(): IdentityUser
    {
        IdentityPartition::create(['record_id' => self::WINDOW_PARTITION, 'name' => 'Window', 'is_active' => true]);
        $users = [];
        foreach ([self::WINDOW_OWNER, self::WINDOW_MEMBER] as $id) {
            $users[$id] = IdentityUser::create([
                'record_id' => $id, 'partition_id' => self::WINDOW_PARTITION, 'username' => str_replace('-', '_', substr($id, 2)),
                'email' => $id.'@example.com', 'password_hash' => 'password', 'is_active' => true,
            ]);
        }
        $owner = $users[self::WINDOW_OWNER];
        $owner->setSystemUser(true);

        return $owner;
    }

    private function windowNote(string $title = 'Window'): Note
    {
        $note = new Note;
        $note->forceFill([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::WINDOW_PARTITION, 'created_by' => self::WINDOW_OWNER,
            'title' => $title, 'content' => 'body', 'is_public' => false,
        ])->save();

        return $note;
    }

    private function windowOwner(): ContractUser
    {
        return new ContractUser(self::WINDOW_OWNER, self::WINDOW_PARTITION);
    }

    private function windowMember(): ContractUser
    {
        return new ContractUser(self::WINDOW_MEMBER, self::WINDOW_PARTITION);
    }

    /** The window opens after the first read inside a transaction (whatever it reads). */
    private static function firstRead(): \Closure
    {
        return static fn (QueryExecuted $query): bool => str_starts_with($query->sql, 'select');
    }
}
