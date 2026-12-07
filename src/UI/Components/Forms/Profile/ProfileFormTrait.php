<?php

namespace ADT\FancyAdmin\UI\Components\Forms\Profile;

use ADT\DoctrineComponents\Entities\Entity;
use ADT\DoctrineForms\Form;
use ADT\FancyAdmin\DI\Injects\EntityManagerInject;
use ADT\FancyAdmin\DI\Injects\IdentityQueryFactoryInject;
use ADT\FancyAdmin\DI\Injects\SecurityUserInject;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\Entities\Profile;
use ADT\FancyAdmin\UI\Components\Forms\IdentityProfileFormTrait;
use Contributte\Translation\Exceptions\InvalidArgument;
use Exception;
use Nette\Application\UI\InvalidLinkException;

trait ProfileFormTrait
{
	use SecurityUserInject;
	use IdentityProfileFormTrait;
	use EntityManagerInject;
	use IdentityQueryFactoryInject;

	/**
	 * @throws Exception
	 */
	public function initForm(Form $form, ?Profile $profile): void
	{
		$this->addFormFields($form, $profile, isProfile: true);
	}

	/**
	 * @throws \DateMalformedStringException
	 * @throws InvalidArgument
	 * @throws InvalidLinkException
	 * @throws \Doctrine\DBAL\Exception|\ReflectionException
	 */
	public function processForm(Profile $profile): void
	{
		$this->processUserForm($profile->getIdentity());
	}

	protected function getEntityClass(): ?string
	{
		return $this->_em->findEntityClassByInterface(Profile::class);
	}

	/**
	 * @param Profile $entity
	 * @param array $values
	 * @return void
	 */
	protected function initEntity(Entity $entity, array $values): void
	{
		if (
			!isset($values['identity']['email'])
			||
			(!$identity = $this->_identityQueryFactory->create()->disableSecurityFilter()->disableAccountFilter()->byContext($this->_fancyAdmin->getContext())->byEmail($values['identity']['email'])->fetchOneOrNull())
		) {
			/** @var Identity $identity */
			$identity = new ($this->_em->findEntityClassByInterface(Identity::class));
			$identity->setContext($this->_fancyAdmin->getContext());
			$this->_em->persist($identity);
		}
		$entity->setIdentity($identity);
	}

	/**
	 * Identita je globální a může mít profily v dalších účtech nebo role v Backoffice. Její jméno
	 * a telefon smí správce účtu měnit jen u identity, která je celá jeho - jinak by přepisoval
	 * údaje uživatele jiného tenantu (SEC-003).
	 */
	public function isAllowedToEdit(?Identity $identity): bool
	{
		if ($identity === null || $this->_securityUser->isAdmin()) {
			return true;
		}

		if ($identity->getOwnRoles()) {
			return false;
		}

		$accountIds = array_map(fn($account) => $account->getId(), $this->_securityUser->getIdentity()->getAccounts());

		return array_all(
			$identity->getProfiles(),
			fn(Profile $profile): bool => in_array($profile->getAccount()->getId(), $accountIds, true),
		);
	}
}
