<?php

namespace NewSolari\Core\Contracts;

/**
 * Contract for the identity user model.
 *
 * Core's middleware, BaseController, and plugin system type-hint this
 * interface. The identity package provides the concrete implementation
 * (IdentityUser) and registers it via container bindings.
 *
 * Read the user through these methods (getRecordId(), getPartitionId(), isSystemUser(),
 * getUsername(), ...), never through Eloquent attributes such as `$user->record_id`: the
 * interface declares no properties, so on any implementer that is not the Eloquent model (a test
 * double, a DTO from a service call) such a read is null, and a null partition or system flag
 * silently changes an access decision (docs/KNOWN_ISSUES/.COMPLETED/R7-MED-003.md).
 * verification/static/bin/contract_codemod.py rewrites property reads to the accessors.
 */
interface IdentityUserContract
{
    public function hasPermission(string $permission): bool;

    public function isPartitionAdmin(?string $partitionId = null): bool;

    public function authenticate(string $password): bool;

    public function getAuthPassword(): string;

    /**
     * The partitions the user belongs to (the identity_user_partitions pivot). Covariant: an
     * implementer returns its own models (IdentityUser: BelongsToMany<IdentityPartition, self>).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<covariant \Illuminate\Database\Eloquent\Model, covariant \Illuminate\Database\Eloquent\Model>
     */
    public function partitions(): mixed;

    /** @return array<int, string> ids of the partitions this user administers */
    public function getAdminPartitionIds(): array;

    /**
     * Ids of the groups the user is a member of (the identity_user_groups pivot). login-banners
     * read them through IdentityUser::groups(), so a user of another implementation got no
     * group banners.
     *
     * @return list<string>
     */
    public function getGroupIds(): array;

    public function needsEmailVerification(): bool;

    public function getRecordId(): string;

    public function getEmail(): ?string;

    public function getUsername(): string;

    public function getFirstName(): ?string;

    public function getLastName(): ?string;

    public function getDisplayName(): string;

    public function getPartitionId(): ?string;

    public function isSystemUser(): bool;

    public function isActive(): bool;

    /**
     * When the account was created (null for a user not stored yet). Bottles reads it for
     * account age (EngagementScoreCalculator, TideSchedule::isDormant), which made it require
     * the Eloquent model.
     */
    public function getCreatedAt(): ?\Carbon\CarbonInterface;

    /**
     * Reload the given relations (Eloquent's Model::load(), which IdentityUser inherits).
     *
     * Core and the modules call `$user->load(['permissions', 'groups.permissions'])` to refresh
     * what hasPermission() / isPartitionAdmin() read. Declared here so that call is checked on
     * every implementer; pass an array (the contract takes one argument, as Model::load() does).
     * An implementer without relations returns $this.
     *
     * @param  array<int, string>|string  $relations
     * @return $this
     */
    public function load($relations);
}
