<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Security;

use ADT\DoctrineAuthenticator\DoctrineAuthenticatorIdentity;
use ADT\FancyAdmin\Model\Entities\AclRole;
use ADT\FancyAdmin\Model\Entities\Identity;

/**
 * Absolutní limit přihlášení (DoctrineAuthenticator::setAbsoluteExpirationCallback()): nejkratší
 * maximální délka z rolí identity, null = žádná role ji nemá. Na rozdíl od expirace session nezávisí
 * na politice hesel - aktivita ho neprodlužuje.
 */
class SessionMaxDurationCallback
{
	public function __invoke(DoctrineAuthenticatorIdentity $identity): ?string
	{
		if (!$identity instanceof Identity) {
			return null;
		}

		$minutes = array_filter(
			array_map(fn(AclRole $role): ?int => $role->getSessionMaxDurationMinutes(), $identity->getRoles()),
			fn(?int $value): bool => $value !== null && $value > 0,
		);

		return $minutes ? min($minutes) . ' minutes' : null;
	}
}
