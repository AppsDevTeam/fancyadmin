<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Security;

use ADT\FancyAdmin\Model\Entities\AclResource;
use ADT\FancyAdmin\Model\Entities\AclRole;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\FancyAdmin;

/**
 * Strop oprávnění delegované správy (nález SEC-002): privilegované oprávnění smí přidělit, změnit
 * nebo převzít jen ten, kdo ho sám má, administrátorskou roli jen administrátor. Bez toho byla
 * každá role se správou uživatelů, rolí nebo ACL fakticky administrátorem.
 *
 * Privilegované je to, co sahá mimo účet: Backoffice (resources s prefixem backoffice resource,
 * typicky `portalBackoffice.`) a plná data napříč účty. Oprávnění zákaznické zóny platí jen
 * v rámci účtu - ta dál přiděluje každý, kdo spravuje uživatele (podpora zakládá zákazníky
 * a přihlašuje se za ně, aniž by sama měla jejich oprávnění).
 */
final class PrivilegeCeiling
{
	public function __construct(
		private readonly SecurityUser $securityUser,
		private readonly FancyAdmin $fancyAdmin,
	) {
	}

	public function isPrivileged(AclResource $resource): bool
	{
		$name = $resource->getName();
		$backoffice = $this->fancyAdmin->getBackofficeAclResource()->getResourceId();
		$backofficePrefix = (str_contains($backoffice, '.') ? strstr($backoffice, '.', true) : $backoffice) . '.';

		return $name === $this->fancyAdmin->getFullDataAclResource()->getResourceId()
			|| $name === $backoffice
			|| str_starts_with($name, $backofficePrefix);
	}

	public function canGrantResource(AclResource $resource): bool
	{
		return $this->securityUser->isAdmin()
			|| !$this->isPrivileged($resource)
			|| $this->securityUser->isAllowed($resource->getName());
	}

	public function canGrantRole(AclRole $role): bool
	{
		if ($this->securityUser->isAdmin()) {
			return true;
		}

		return !$role->getIsAdmin() && array_all($role->getResources(), $this->canGrantResource(...));
	}

	/**
	 * Identita je v mezích volajícího, když smí přidělit všechny její role - vlastní i ze všech
	 * profilů, ne jen z aktuálního jako Identity::getRoles().
	 */
	public function canActAs(Identity $identity): bool
	{
		return array_all(self::getAllRoles($identity), $this->canGrantRole(...));
	}

	/**
	 * @return AclRole[]
	 */
	public static function getAllRoles(Identity $identity): array
	{
		$roles = $identity->getOwnRoles();
		foreach ($identity->getProfiles() as $profile) {
			$roles = array_merge($roles, $profile->getRoles());
		}

		return $roles;
	}
}
