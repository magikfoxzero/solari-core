<?php

namespace NewSolari\Core\Tests\Support;

use NewSolari\Core\Contracts\IdentityUserContract;

/**
 * A user that is only the contract (not the Eloquent model): its home partition, whether it is a
 * system user, the partitions it administers and the permissions it holds are what the test says.
 * isPartitionAdmin() without an argument asks about the home partition, as IdentityUser does.
 * Every isPartitionAdmin() question is recorded ($adminAsked), so a test can tell which
 * partition a caller asked about.
 *
 * Not autoloaded (the core package's tests are not in webos's autoload-dev): require_once it.
 */
final class ContractUser implements IdentityUserContract
{
    /** @var list<string|null> */
    public array $adminAsked = [];

    /**
     * @param  list<string>  $adminOf
     * @param  list<string>  $permissions
     */
    public function __construct(
        private string $id,
        private ?string $home,
        private bool $system = false,
        private array $adminOf = [],
        private array $permissions = [],
    ) {}

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    public function isPartitionAdmin(?string $partitionId = null): bool
    {
        $this->adminAsked[] = $partitionId;

        return in_array($partitionId ?? $this->home, $this->adminOf, true);
    }

    public function authenticate(string $password): bool
    {
        return false;
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function partitions(): mixed
    {
        return null;
    }

    public function getAdminPartitionIds(): array
    {
        return $this->adminOf;
    }

    public function needsEmailVerification(): bool
    {
        return false;
    }

    public function getRecordId(): string
    {
        return $this->id;
    }

    public function getEmail(): ?string
    {
        return null;
    }

    public function getUsername(): string
    {
        return $this->id;
    }

    public function getFirstName(): ?string
    {
        return null;
    }

    public function getLastName(): ?string
    {
        return null;
    }

    public function getDisplayName(): string
    {
        return $this->id;
    }

    public function getPartitionId(): ?string
    {
        return $this->home;
    }

    public function isSystemUser(): bool
    {
        return $this->system;
    }

    public function isActive(): bool
    {
        return true;
    }

    public function getCreatedAt(): ?\Carbon\CarbonInterface
    {
        return null;
    }

    public function getGroupIds(): array
    {
        return [];
    }

    public function load($relations): static
    {
        return $this;
    }
}
