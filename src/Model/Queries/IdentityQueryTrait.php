<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Queries;

use ADT\FancyAdmin\Model\Entities\Account;
use ADT\FancyAdmin\Model\Entities\AclRole;
use ADT\FancyAdmin\Model\Entities\Enums\IdentityScopeEnum;
use ADT\FancyAdmin\Model\Entities\Profile;
use ADT\FancyAdmin\Model\Queries\Abstract\BaseQuery;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\QueryBuilder;

trait IdentityQueryTrait
{
	public function byEmailOrPhoneNumber(?string $email = null, ?string $phoneNumber = null): static
	{
		$this->filter[] = function (QueryBuilder $qb) use ($email, $phoneNumber) {
			if ($email && $phoneNumber) {
				$qb->andWhere($this->getEqualsIgnoringCase('e.email', 'email') . ' OR e.phoneNumber = :phoneNumber')
					->setParameter('email', trim($email))
					->setParameter('phoneNumber', $phoneNumber);
			} elseif ($email) {
				$qb->andWhere($this->getEqualsIgnoringCase('e.email', 'email'))
					->setParameter('email', trim($email));
			} else {
				$qb->andWhere('e.phoneNumber = :phoneNumber')
					->setParameter('phoneNumber', $phoneNumber);
			}
		};

		return $this;
	}

	public function byUsername(string $username): static
	{
		return $this->byIgnoringCase('username', $username);
	}

	public function byEmail(string $email): static
	{
		return $this->byIgnoringCase('email', trim($email));
	}

	public function bySsoSub(string $ssoSub): static
	{
		return $this->by('ssoSub', $ssoSub);
	}

	public function byEmailNot(string $email): static
	{
		return $this->byIgnoringCase('email', trim($email), negate: true);
	}

	public function byPhoneNumber(string $phoneNumber): static
	{
		return $this->by('phoneNumber', $phoneNumber);
	}

	public function bySelectedAccount(Account $account): static
	{
		return $this->by('selectedAccount', $account);
	}

	/**
	 * Spravci jsou ti, kdo maji roli primo na identite - viz IdentityScopeEnum.
	 */
	public function byScope(IdentityScopeEnum $scope): static
	{
		$this->filter[] = function (QueryBuilder $qb) use ($scope) {
			$qb->andWhere($scope->isStaff() ? 'e.roles IS NOT EMPTY' : 'e.roles IS EMPTY');
		};

		return $this;
	}

	public function byContext(?string $context): static
	{
		return $this->by('context', $context);
	}

	public function byAllowedResource(string ...$resourceNames): static
	{
		$this->filter[] = function (QueryBuilder $qb) use ($resourceNames) {
			$em = $this->getEntityManager();
			$roleClass = $em->findEntityClassByInterface(AclRole::class);
			$profileClass = $em->findEntityClassByInterface(Profile::class);

			$sub = $em->getRepository($roleClass)
				->createQueryBuilder('_role')
				->select('1')
				->leftJoin('_role.acls', '_acl', 'WITH', '_acl.isActive = true')
				->leftJoin('_acl.resource', '_res')
				->andWhere('_role MEMBER OF e.roles OR EXISTS (SELECT 1 FROM ' . $profileClass . ' _prof WHERE _prof.identity = e AND _role MEMBER OF _prof.roles)')
				->andWhere('_role.isAdmin = true OR _res.name IN (:_allowedResourceNames)');

			$qb->andWhere('EXISTS (' . $sub->getDQL() . ')')
				->setParameter('_allowedResourceNames', $resourceNames);
		};

		return $this;
	}

	private function byIgnoringCase(string $field, string $value, bool $negate = false): static
	{
		$this->filter[] = function (QueryBuilder $qb) use ($field, $value, $negate) {
			$paramName = $this->getUniqueParamName($qb, 'by_' . $field);
			$qb->andWhere($this->getEqualsIgnoringCase($this->entityAlias . '.' . $field, $paramName, $negate ? '!=' : '='))
				->setParameter($paramName, $value);
		};

		return $this;
	}

	/**
	 * MySQL s kolaci *_ci porovna bez ohledu na velikost pismen sam a LOWER() by mu vzal index,
	 * PostgreSQL (i SQLite) `=` velikost pismen rozlisuje.
	 */
	private function getEqualsIgnoringCase(string $column, string $paramName, string $operator = '='): string
	{
		return $this->getEntityManager()->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform
			? "$column $operator :$paramName"
			: "LOWER($column) $operator LOWER(:$paramName)";
	}
}
