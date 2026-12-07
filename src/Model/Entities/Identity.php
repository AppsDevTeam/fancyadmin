<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities;

use ADT\DoctrineAuthenticator\DoctrineAuthenticatorIdentity;
use ADT\DoctrineComponents\Entities\Entity;
use ADT\DoctrineLoggable\Attributes\LoggableEntity;
use ADT\FancyAdmin\Model\Entities\Traits\HasIdentity;
use ADT\FancyAdmin\Model\Entities\Traits\IsActiveInterface;
use DateTimeImmutable;
use Nette\Security\Resource;

// založení se loguje kvůli auditní stopě - viz ChangeLogAuditSubscriber
/**
 * Vazby vracejí entity projektu: projekt je určí u své entity přes `@implements`, např.
 * `@implements \ADT\FancyAdmin\Model\Entities\Identity<Account, Profile, AclRole>`. Bez toho
 * zůstanou typem rozhraní fancyadminu.
 *
 * @template TAccount of Account
 * @template TProfile of Profile
 * @template TAclRole of AclRole
 */
#[LoggableEntity(logCreate: true)]
interface Identity extends DoctrineAuthenticatorIdentity, IsActiveInterface, Entity, HasIdentity
{
	// CreatedAt
	public function getCreatedAt(): DateTimeImmutable;
	public function setCreatedAt(DateTimeImmutable $createdAt): static;

	// UpdatedAt
	public function getUpdatedAt(): DateTimeImmutable;
	public function setUpdatedAt(DateTimeImmutable $updatedAt): static;

	// CreatedByNullable
	public function getCreatedBy(): ?Identity;
	public function setCreatedBy(?Identity $createdBy): static;

	// UpdatedBy
	public function getUpdatedBy(): ?Identity;
	public function setUpdatedBy(?Identity $updatedBy): static;

	// Basic identity
	public function getPassword(): ?string;
	public function setPassword(?string $password): static;

	public function getFirstName(): ?string;
	public function setFirstName(?string $firstName): static;

	public function getLastName(): ?string;
	public function setLastName(?string $lastName): static;

	public function getEmail(): ?string;
	public function setEmail(?string $email): static;

	public function getSsoSub(): ?string;
	public function setSsoSub(?string $ssoSub): static;

	public function getContext(): ?string;
	public function setContext(?string $context): static;

	public function getUsername(): ?string;
	public function setUsername(?string $username): static;

	public function getPhoneNumber(): ?string;
	public function setPhoneNumber(?string $phoneNumber): static;

	/** @return TAccount|null */
	public function getSelectedAccount(): ?Account;
	public function setSelectedAccount(?Account $selectedAccount): static;

	public function getSso(): ?Sso;
	public function setSso(?Sso $sso): static;

	public function getFullName(): string;
	public function getGravatar(): string;
	/** @return array<TAccount> */
	public function getAccounts(): array;

	/** @return array<TAccount> */
	public function getSubaccounts(): array;

	/** @return array<TAccount> */
	public function getActiveAccounts(): array;

	/** @return array<TAccount> */
	public function getActiveSubaccounts(): array;

	public function isProfileUsable(Profile $profile): bool;

	// Auth
	public function isAllowed(Resource $aclResource): bool;

	public function isAdmin(): bool;
	
	/** @return array<TAclRole> */
	public function getRoles(): array;

	/**
	 * Role přidělené přímo identitě, bez rolí profilů.
	 *
	 * @return array<TAclRole>
	 */
	public function getOwnRoles(): array;

	public function addRole(AclRole $role): static;

	/** @return array<TProfile> */
	public function getProfiles(): array;

	/** @return TProfile|null */
	public function getProfileForAccount(?Account $account): ?Profile;
	public function addProfile(Profile $profile): static;

	public function getLastLoginAt(): ?DateTimeImmutable;
	public function setLastLoginAt(?DateTimeImmutable $lastLoginAt): static;

	// Anonymized
	public function getAnonymizedAt(): ?DateTimeImmutable;
	public function setAnonymizedAt(?DateTimeImmutable $anonymizedAt): static;

	public function getAnonymizedBy(): ?Identity;
	public function setAnonymizedBy(?Identity $anonymizedBy): static;
}
