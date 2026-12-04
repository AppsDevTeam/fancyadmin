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

	/**
	 * Identita bez prava na vsechny ucty (plna data) ma vybrany ucet, na kterem ma aktivni
	 * profil. Kdyz zadny vybrany nema, nebo o profil na nem prisla (deaktivace nebo smazani
	 * profilu), vybere se ucet prvniho aktivniho profilu, pripadne zadny. Role profilu
	 * pocita Identity::getRoles() jen z aktivniho profilu vybraneho uctu - s uctem bez nej
	 * by se identita uz neprihlasila.
	 */
	public function onFlushCallback(OnFlushEventArgs $args): void
	{
		// Single-tenant: účet se nevybírá - jinak by identitě s profilem účet znovu nastavil
		if (!$this->fancyAdmin->isMultiTenant() || !$this->securityUser->isLoggedIn()) {
			return;
		}

		$em = $args->getObjectManager();
		$uow = $em->getUnitOfWork();

		// Klic podle objektu, ne podle id - nova identita id jeste nema. Null jako klic pole
		// PHP 8.5 nepusti a vic novych identit by se pod jednim klicem navic prepsalo.
		/** @var array<int, Identity> $identities */
		$identities = [];

		/** @var array<int, Profile[]> $removedProfiles mazane profily podle identity */
		$removedProfiles = [];

		foreach (array_merge($uow->getScheduledEntityUpdates(), $uow->getScheduledEntityInsertions()) as $entity) {
			// nová identita ještě nemá id - klíčem je objekt
			if ($entity instanceof Identity) {
				$identities[spl_object_id($entity)] = $entity;
			} elseif ($entity instanceof Profile) {
				$identity = $entity->getIdentity();
				$identities[spl_object_id($identity)] = $identity;
			}
		}

		// Smazany profil zustava v kolekci identity, dokud se znovu nenacte - musi se vynechat
		foreach ($uow->getScheduledEntityDeletions() as $entity) {
			if ($entity instanceof Profile) {
				$identity = $entity->getIdentity();
				$identities[spl_object_id($identity)] = $identity;
				$removedProfiles[spl_object_id($identity)][] = $entity;
			}
		}

		foreach ($identities as $key => $identity) {
			// Mazana identita vybrany ucet nepotrebuje
			if ($uow->isScheduledForDelete($identity)) {
				continue;
			}

			if ($identity->isAllowed($this->fancyAdmin->getFullDataAclResource())) {
				continue;
			}

			$removed = $removedProfiles[$key] ?? [];

			// Profil se hleda i na nadrazenem uctu - stejne jako Identity::getProfile()
			// a FancyAdmin::hasAccessToAccount(). SelectAccountForm nabizi i subucty,
			// majitel holdingu ma profil jen na nadrazenem uctu.
			// Zamerne getIsActive(), ne Identity::isProfileUsable(): vybrany ucet portalu se ridi
			// skutecnou aktivitou profilu, prepis v projektu (dobehnuti smeny pokladny) na nej nepusobi.
			if ($selectedAccount = $identity->getSelectedAccount()) {
				$profile = $identity->getProfileForAccount($selectedAccount);
				if ($profile && $profile->getIsActive() && !in_array($profile, $removed, true)) {
					continue;
				}
			}

			$identity->setSelectedAccount($this->getFirstActiveProfile($identity, $removed)?->getAccount());
			$this->entitiesToRecompute[] = $identity;
		}
	}

	/**
	 * @param Profile[] $removedProfiles profily, ktere se prave mazou
	 */
	private function getFirstActiveProfile(Identity $identity, array $removedProfiles = []): ?Profile
	{
		foreach ($identity->getProfiles() as $_profile) {
			if ($_profile->getIsActive() && !in_array($_profile, $removedProfiles, true)) {
				return $_profile;
			}
		}

		return null;
	}
}
