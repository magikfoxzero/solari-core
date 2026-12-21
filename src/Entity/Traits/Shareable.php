<?php

namespace NewSolari\Core\Entity\Traits;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Core\Entity\Models\RecordShare;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Shareable trait for entities that can be shared with specific users.
 *
 * This trait provides record sharing functionality, allowing users to share
 * private records with specific users in their partition without making
 * them fully public.
 *
 * Usage:
 * 1. Add the trait to your model: use Shareable;
 * 2. Ensure your model has partition_id and created_by fields
 *
 * Those two are declared below for every model that uses the trait (PHPStan applies a trait's
 * property tags to its users); tests/Unit/Entity/BaseEntityCommonColumnsTest checks each user's
 * table has them (created_by is nullable in entities, inventory_objects, investigations and
 * places: a record without an owner is shared by admins only).
 *
 * @property string $partition_id
 * @property string|null $created_by
 */
trait Shareable
{
    /**
     * Boot the Shareable trait.
     * Cleans up shares when entity is deleted.
     */
    public static function bootShareable(): void
    {
        static::deleting(function ($model) {
            // Broadcast access revocation to all shared users before deleting shares
            $channelInfo = $model->getBroadcastChannelInfo();
            if ($channelInfo) {
                // shared_with_user_id is a string column: pluck()'s values are typed mixed
                $sharedUserIds = $model->activeShares()->pluck('shared_with_user_id')
                    ->filter(fn ($id): bool => is_string($id))->values()->all();
                foreach ($sharedUserIds as $sharedUserId) {
                    static::dispatchChannelAccessRevoked($sharedUserId, $channelInfo, 'resource_deleted');
                }
            }

            // Soft delete all shares for this entity
            // In CLI context (artisan commands, queue jobs), Auth::id() returns null
            // Fall back to model's created_by, then to 'system' to maintain audit trail
            $userId = Auth::id();
            if ($userId === null) {
                // Log CLI context deletion for audit purposes
                $userId = $model->created_by ?? 'system';
                if (app()->runningInConsole()) {
                    \Log::info('Shareable: Deleting shares in CLI context', [
                        'model_type' => get_class($model),
                        'model_id' => $model->getKey(),
                        'deleted_by' => $userId,
                    ]);
                }
            }

            // Update shares - the operation is already within the model's transaction context
            // Avoid nesting DB::transaction() to prevent SQLite issues
            // The live shares (the relation's notDeleted scope): a share revoked before keeps its
            // revoker and is not taken. Those soft-deleted here are recorded as taken by this
            // record's deletion (DeletionLedger, 2026-12-06): its restore brings them back.
            $taken = [];
            try {
                $shareIds = [];
                foreach ($model->shares()->pluck('record_id') as $shareId) {
                    if (is_string($shareId)) {
                        $shareIds[] = $shareId;
                    }
                }
                if ($shareIds !== []) {
                    RecordShare::withoutGlobalScopes()->whereIn('record_id', $shareIds)->update([
                        'deleted' => true,
                        'deleted_by' => $userId,
                    ]);
                    $taken = $shareIds;
                }
            } catch (\Exception $e) {
                \Log::warning('Failed to soft delete shares during model deletion', [
                    'model_type' => get_class($model),
                    'model_id' => $model->getKey(),
                    'error' => $e->getMessage(),
                ]);
            }
            // outside the catch: a deletion that cannot record what it took fails (a restore would
            // not bring it back)
            DeletionLedger::taken($model, DeletionLedger::SHARES, $taken, RecordShare::class);
        });
    }

    /**
     * Get all shares for this entity.
     *
     * @return MorphMany<RecordShare, $this>
     */
    public function shares(): MorphMany
    {
        return $this->morphMany(
            RecordShare::class,
            'shareable',
            'shareable_type',
            'shareable_id',
            $this->getKeyName()
        );
    }

    /**
     * Get active (non-expired, non-deleted) shares.
     *
     * @return MorphMany<RecordShare, $this>
     */
    public function activeShares(): MorphMany
    {
        return $this->shares()->active();
    }

    /**
     * Get the shareable type key for polymorphic queries.
     */
    public function getShareableType(): string
    {
        // Use the morph class (respects the morphMap in AppServiceProvider)
        return $this->getMorphClass();
    }

    /**
     * Share this record with a user, or change the share they have: the share ends up exactly as
     * given (permission, message, expiry — none if null), live.
     *
     * record_shares_unique allows ONE row per (type, id, user, partition), revoked rows included,
     * so an existing row — live, expired or revoked — is updated in place. This used to
     * soft-delete it and insert a new one, which the index refused: sharing again with someone who
     * had (or once had) a share answered 201 with the user under "failed" ("Database error
     * occurred") and changed nothing, so a read share could not be upgraded to write (nor a write
     * share downgraded, nor a revoked one given back) — reproduced 2026-11-29. Rows under another
     * morph alias of this model (older data) are revoked, so they cannot keep granting what they
     * said. Access checks read record_shares on every request (nothing caches them), so the change
     * applies to the recipient's next request.
     *
     * SECURITY: Uses transaction with pessimistic locking to prevent TOCTOU race conditions.
     * All checks (permission, existing share lookup, update or create) happen atomically.
     *
     * @throws \InvalidArgumentException
     */
    public function shareWith(
        IdentityUserContract $recipient,
        IdentityUserContract $sharer,
        string $permission = 'read',
        ?string $message = null,
        ?\DateTimeInterface $expiresAt = null
    ): RecordShare {
        // Validate: Cannot share with self
        if ($recipient->getRecordId() === $sharer->getRecordId()) {
            throw new \InvalidArgumentException('Cannot share a record with yourself');
        }

        // Validate: Recipient must be in same partition
        if ($recipient->getPartitionId() !== $this->partition_id) {
            throw new \InvalidArgumentException('Cannot share with users outside your partition');
        }

        // Validate: Sharer must have permission (owner or admin)
        if (!$this->canUserShare($sharer)) {
            throw new \InvalidArgumentException('You do not have permission to share this record');
        }

        // Use lockForUpdate only on databases that support it (not SQLite)
        $useLocking = config('database.default') !== 'sqlite';

        // ATOMIC OPERATION: Wrap all operations in a transaction with pessimistic locking
        return \NewSolari\Core\Database\WriteLock::transaction(RecordShare::class, function () use ($recipient, $sharer, $permission, $message, $expiresAt, $useLocking) {
            // Every row this user has on the record, revoked and expired ones included (the
            // global scopes would hide revoked rows, which the unique index still counts), locked
            $existingQuery = RecordShare::withoutGlobalScopes()
                ->where('shareable_id', $this->getKey())
                ->whereIn('shareable_type', \NewSolari\Core\Security\RecordAccess::morphAliases($this))
                ->where('shared_with_user_id', $recipient->getRecordId())
                ->where('partition_id', $this->partition_id);

            if ($useLocking) {
                $existingQuery->lockForUpdate();
            }

            $existingShares = $existingQuery->get();
            $share = $existingShares->firstWhere('shareable_type', $this->getShareableType());

            foreach ($existingShares as $other) {
                if ($other !== $share && ! $other->deleted) {
                    $other->deleted = true;
                    $other->deleted_by = $sharer->getRecordId();
                    $other->save();
                }
            }

            $attributes = [
                'shareable_type' => $this->getShareableType(),
                'shareable_id' => $this->getKey(),
                'shared_with_user_id' => $recipient->getRecordId(),
                'permission' => $permission,
                'shared_by' => $sharer->getRecordId(),
                'share_message' => $message,
                'expires_at' => $expiresAt,
                'partition_id' => $this->partition_id,
                'created_by' => $share->created_by ?? $sharer->getRecordId(),
            ];

            if (! $share) {
                return RecordShare::createWithValidation($attributes);
            }

            $share->updateWithValidation($attributes + [
                'deleted' => false,
                'deleted_by' => null,
                'updated_by' => $sharer->getRecordId(),
            ]);

            return $share;
        });
    }

    /**
     * Revoke a share.
     * Broadcasts access revocation if the model supports broadcast channels.
     *
     * SECURITY: Uses transaction with pessimistic locking to prevent TOCTOU race conditions.
     */
    public function unshareWith(IdentityUserContract $recipient, IdentityUserContract $revoker): bool
    {
        // Validate: Revoker must have permission
        if (!$this->canUserShare($revoker)) {
            throw new \InvalidArgumentException('You do not have permission to revoke shares on this record');
        }

        // Use lockForUpdate only on databases that support it (not SQLite)
        $useLocking = config('database.default') !== 'sqlite';

        // ATOMIC OPERATION: Wrap all operations in a transaction with pessimistic locking
        return \NewSolari\Core\Database\WriteLock::transaction(RecordShare::class, function () use ($recipient, $revoker, $useLocking) {
            $shareQuery = $this->shares()
                ->where('shared_with_user_id', $recipient->getRecordId())
                ->where('deleted', false);

            if ($useLocking) {
                $shareQuery->lockForUpdate();
            }

            $share = $shareQuery->first();

            if (!$share) {
                return false;
            }

            $share->deleted = true;
            $share->deleted_by = $revoker->getRecordId();
            $saved = $share->save();

            // Broadcast access revocation if model supports it
            if ($saved) {
                $this->broadcastAccessRevocation($recipient->getRecordId(), 'share_revoked');
            }

            return $saved;
        });
    }

    /**
     * Get broadcast channel info for this model.
     * Override in child classes to enable channel access revocation broadcasts.
     *
     * @return array{type: string, id: string}|null Array with 'type' and 'id' keys, or null if no broadcast
     */
    protected function getBroadcastChannelInfo(): ?array
    {
        return null;
    }

    /**
     * Broadcast access revocation for this record.
     * Only broadcasts if getBroadcastChannelInfo() returns channel info.
     */
    protected function broadcastAccessRevocation(string $userId, string $reason = 'access_revoked'): void
    {
        $channelInfo = $this->getBroadcastChannelInfo();
        if ($channelInfo) {
            static::dispatchChannelAccessRevoked($userId, $channelInfo, $reason);
        }
    }

    /**
     * Tell subscribers they lost access to a realtime channel.
     *
     * The event class lives in the websocket package (newsolari/websocket). This trait used to
     * import core's `App\Broadcasting\Events\ChannelAccessRevoked`, an alias that exists only in
     * the core app, so in every module service (most don't install the websocket package) deleting
     * or unsharing a record with a broadcast channel threw "Class not found": deleting a shared
     * investigation returned 500 and the share survived.
     *
     * Either way the user's open subscription ends server-side (Reverb terminate_connections, after
     * commit): with the package, its ChannelAccessRevoked listener does it; without it (e.g. the
     * investigations service), core's RealtimeConnections broadcasts the same advisory
     * `channel.access.revoked` notice and terminates the connections itself.
     *
     * @param  array{type: string, id: string}  $channelInfo
     */
    protected static function dispatchChannelAccessRevoked(string $userId, array $channelInfo, string $reason): void
    {
        $event = \NewSolari\WebSocket\Events\ChannelAccessRevoked::class;
        if (! class_exists($event)) {
            try {
                app(\NewSolari\Core\Services\RealtimeConnections::class)
                    ->channelAccessRevoked($userId, $channelInfo['type'], $channelInfo['id'], $reason);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Channel access revoked: realtime notice/termination failed', [
                    'user_id' => $userId,
                    'channel_type' => $channelInfo['type'],
                    'resource_id' => $channelInfo['id'],
                    'reason' => $reason,
                    'error' => $e->getMessage(),
                ]);
            }

            return;
        }

        event(new $event($userId, $channelInfo['type'], $channelInfo['id'], $reason));
    }

    /**
     * Check if this record is shared with a specific user.
     */
    public function isSharedWith(IdentityUserContract $user): bool
    {
        return $this->activeShares()
            ->where('shared_with_user_id', $user->getRecordId())
            ->exists();
    }

    /**
     * Get the share permission for a user.
     */
    public function getSharePermission(IdentityUserContract $user): ?string
    {
        $share = $this->activeShares()
            ->where('shared_with_user_id', $user->getRecordId())
            ->first();

        return $share?->permission;
    }

    /**
     * Get all users this record is shared with.
     *
     * @return Collection<int, \Illuminate\Database\Eloquent\Model>
     */
    public function getSharedWithUsers(): Collection
    {
        return $this->activeShares()
            ->with('sharedWithUser')
            ->get()
            ->map(fn (RecordShare $share): ?\Illuminate\Database\Eloquent\Model => $share->sharedWithUser)
            ->filter()
            ->values();
    }

    /**
     * Check if a user can share this record.
     * Allowed: owner, partition admin, system admin
     */
    public function canUserShare(IdentityUserContract $user): bool
    {
        // System admin
        if ($user->isSystemUser()) {
            return true;
        }

        // Must be in same partition
        if ($user->getPartitionId() !== $this->partition_id) {
            return false;
        }

        // Partition admin
        if ($user->isPartitionAdmin($this->partition_id)) {
            return true;
        }

        // Owner
        return $this->created_by === $user->getRecordId();
    }

    /**
     * Check if user can access via share (for authorization checks).
     */
    public function userHasShareAccess(IdentityUserContract $user, string $action = 'view'): bool
    {
        // Query directly with both shareable_id and shareable_type for proper polymorphic matching
        $share = RecordShare::where('shareable_id', $this->getKey())
            ->where('shareable_type', $this->getShareableType())
            ->where('shared_with_user_id', $user->getRecordId())
            ->where('deleted', false)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->first();

        if (!$share) {
            return false;
        }

        return $share->canUserAccess($user, $action);
    }
}
