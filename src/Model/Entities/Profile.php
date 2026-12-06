<?php

namespace ADT\FancyAdmin\Model\Entities;

use ADT\DoctrineComponents\Entities\Entity;
use ADT\DoctrineLoggable\Attributes\LoggableEntity;
use ADT\FancyAdmin\Model\Entities\Traits\HasIdentity;
use ADT\FancyAdmin\Model\Entities\Traits\IsActiveInterface;
use Nette\Security\Resource;

// založení se loguje kvůli auditní stopě - viz ChangeLogAuditSubscriber
/**
 * Vazby vracejí entity projektu: projekt je určí u své entity přes `@implements`, např.
 * `@implements \ADT\FancyAdmin\Model\Entities\Profile<Identity, Account, AclRole>`. Bez toho
 * zůstanou typem rozhraní fancyadminu.
 *
 * @template TIdentity of Identity
 * @template TAccount of Account
 * @template TAclRole of AclRole
 */
#[LoggableEntity(logCreate: true)]
interface Profile extends IsActiveInterface, Entity, HasIdentity
{
	/** @return TIdentity */
	public function getIdentity(): Identity;
	public function setIdentity(Identity $identity): static;

	/** @return array<TAclRole> */
	public function getRoles(): array;
	public function addRole(AclRole $role): static;

	public function isAllowed(Resource $resource): bool;

	/** @return TAccount */
	public function getAccount(): Account;
	public function setAccount(Account $account): static;
}