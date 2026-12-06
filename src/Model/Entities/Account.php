<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities;

use ADT\DoctrineComponents\Entities\Entity;
use ADT\DoctrineLoggable\Attributes\LoggableEntity;

// založení se loguje kvůli auditní stopě - viz ChangeLogAuditSubscriber
/**
 * Vazby vracejí entity projektu: projekt je určí u své entity přes `@implements`, např.
 * `@implements \ADT\FancyAdmin\Model\Entities\Account<Profile>`. Bez toho
 * zůstanou typem rozhraní fancyadminu.
 *
 * @template TProfile of Profile
 */
#[LoggableEntity(logCreate: true)]
interface Account extends Entity
{
	public function getName(): string;
	public function setName(string $name): static;
	/** @return static|null */
	public function getParent(): ?Account;
	public function setParent(?Account $parent): static;
	/** @return array<static> */
	public function getSubaccounts(): array;

	/** @return array<TProfile> */
	public function getProfiles(): array;
}
