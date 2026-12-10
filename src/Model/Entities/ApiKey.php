<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities;

use ADT\DoctrineComponents\Entities\Entity;
use ADT\DoctrineLoggable\Attributes\LoggableEntity;
use ADT\FancyAdmin\Model\Security\ApiKeyScope;

// založení se loguje kvůli auditní stopě - viz ChangeLogAuditSubscriber
#[LoggableEntity(logCreate: true)]
interface ApiKey extends Entity
{
	public function getName(): string;
	public function setName(string $name): static;

	public function getKey(): ?string;
	public function setKey(?string $key): static;

	public function getAccount(): ?Account;
	public function setAccount(?Account $account): static;

	/** @return list<string> */
	public function getScopes(): array;
	/** @param array<ApiKeyScope|string> $scopes */
	public function setScopes(array $scopes): static;
	public function hasScope(ApiKeyScope|string $scope): bool;
}
