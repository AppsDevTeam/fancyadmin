<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Listeners;

use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\Entities\Profile;
use ADT\FancyAdmin\Model\FancyAdmin;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

trait SelectAccountListenerTrait
{
	public function __construct(
		protected readonly SecurityUser $securityUser,
		protected readonly FancyAdmin $fancyAdmin,
	) {
	}

	public function getSubscribedEvents(): array
	{
		return [
			Events::onFlush,
		];
	}

	public function onFlushCallback(OnFlushEventArgs $args): void
	{
		// Single-tenant: účet se nevybírá - jinak by identitě s profilem účet znovu nastavil
		if (!$this->fancyAdmin->isMultiTenant() || !$this->securityUser->isLoggedIn()) {
			return;
		}

		$em = $args->getObjectManager();
		$uow = $em->getUnitOfWork();

		$identities = [];

		foreach (array_merge($uow->getScheduledEntityUpdates(), $uow->getScheduledEntityInsertions()) as $entity) {
			// nová identita ještě nemá id - klíčem je objekt
			if ($entity instanceof Identity) {
				$identities[spl_object_id($entity)] = $entity;
			} elseif ($entity instanceof Profile) {
				$identity = $entity->getIdentity();
				$identities[spl_object_id($identity)] = $identity;
			}
		}

		foreach ($identities as $identity) {
			$selectedAccount = $identity->getSelectedAccount();
			$hasFullData = $identity->isAllowed($this->fancyAdmin->getFullDataAclResource());

			// 1) nemá full data přístup a nemá nastavený selectedAccount -> nastav první aktivní profil
			if (!$hasFullData && !$selectedAccount) {
				$identity->setSelectedAccount($this->getFirstActiveProfile($identity)?->getAccount());
				$this->entitiesToRecompute[] = $identity;
			}

			// 2) nemá full data přístup, má nastavený selectedAccount, ale nemá pro něj
			//    (ani pro jeho nadřazený účet) aktivní profil. Parent-aware shoda je konzistentní
			//    s Identity::getProfile() i s tím, že SelectAccountForm nabízí přes getSubaccounts()
			//    i subúčty - majitel holdingu má profil jen na nadřazeném účtu.
			if (!$hasFullData && $selectedAccount) {
				$parentAccount = $selectedAccount->getParent();
				$profileIsActive = false;
				foreach ($identity->getProfiles() as $_profile) {
					if (
						$_profile->getIsActive()
						&& ($_profile->getAccount() === $selectedAccount || $_profile->getAccount() === $parentAccount)
					) {
						$profileIsActive = true;
						break;
					}
				}

				if (!$profileIsActive) {
					$identity->setSelectedAccount($this->getFirstActiveProfile($identity)?->getAccount());
					$this->entitiesToRecompute[] = $identity;
				}
			}
		}
	}

	private function getFirstActiveProfile(Identity $identity): ?Profile
	{
		foreach ($identity->getProfiles() as $_profile) {
			if ($_profile->getIsActive()) {
				return $_profile;
			}
		}

		return null;
	}
}
