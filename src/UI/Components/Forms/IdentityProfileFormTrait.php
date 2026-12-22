<?php

namespace ADT\FancyAdmin\UI\Components\Forms;

use ADT\DoctrineAuthenticator\OTP\OnetimeToken;
use ADT\FancyAdmin\DI\Injects\AclRoleQueryFactoryInject;
use ADT\FancyAdmin\DI\Injects\AdminActionAuditInject;
use ADT\FancyAdmin\DI\Injects\EntityManagerInject;
use ADT\FancyAdmin\DI\Injects\FancyAdminInject;
use ADT\FancyAdmin\DI\Injects\IdentityQueryFactoryInject;
use ADT\FancyAdmin\DI\Injects\MailerInject;
use ADT\FancyAdmin\DI\Injects\ProfileQueryFactoryInject;
use ADT\FancyAdmin\DI\Injects\SecurityUserInject;
use ADT\FancyAdmin\Model\Audit\AdminActionAudit;
use ADT\FancyAdmin\Model\Entities\AclRole;
use ADT\FancyAdmin\Model\Entities\Enums\AclRoleTypeEnum;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\Entities\Profile;
use ADT\FancyAdmin\Model\Entities\Sso;
use ADT\FancyAdmin\Model\Security\PrivilegeCeiling;
use ADT\Forms\DynamicContainer;
use ADT\Forms\Form;
use ADT\Forms\Section;
use ADT\Forms\StaticContainer;
use Contributte\Translation\Exceptions\InvalidArgument;
use DateMalformedStringException;
use DateTimeImmutable;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nette\Application\UI\InvalidLinkException;
use Nette\Forms\Container;
use Nette\Forms\SubmitterControl;
use Throwable;

trait IdentityProfileFormTrait
{
	use FormTrait;
	use MailerInject;
	use EntityManagerInject;
	use AclRoleQueryFactoryInject;
	use IdentityQueryFactoryInject;
	use IsActiveFormField;
	use ProfileQueryFactoryInject;
	use FancyAdminInject;
	use SecurityUserInject;
	use AdminActionAuditInject;

	/** @var array<int, AclRole> role nabízené ve formuláři podle id, viz addRoles() */
	private array $offeredRoles = [];

	/** e-mail identity před změnou, kterou pustila validateForm() */
	private ?string $previousEmail = null;

	abstract protected function addProfileFields(Form|StaticContainer $form, ?Profile $profile, array $roles): void;
	abstract protected function addIdentityFields(Form|StaticContainer $form, ?Identity $identity, array $roles): void;
	abstract public function isAllowedToEdit(?Identity $identity): bool;

	/**
	 * @throws \Exception
	 */
	public function addFormFields(Form $form, Identity|Profile|null $entity, bool $isProfile): void
	{
		$isEdit = (bool) $entity;
		$editedIdentity = $entity instanceof Profile ? $entity->getIdentity() : $entity;

		$form->addSection(function (Section $section) use ($form, $isProfile, $isEdit, $entity, $editedIdentity) {
			$primaryEl = $form;

			if ($isProfile) {
				$primaryEl = $form->addStaticContainer('identity', function(StaticContainer $container) use ($isEdit, $editedIdentity) {
					$this->addBasicIdentityFields($container, $isEdit, editedIdentity: $editedIdentity);
				});
			} else {
				$this->addBasicIdentityFields($form, $isEdit, isProfile: false, editedIdentity: $editedIdentity);
			}

			if ($isEdit || $primaryEl['email']->getValue()) {
				$this->addIsActiveField($form);
				$submittedBySearch = $form->isSubmitted() instanceof SubmitterControl && $form->isSubmitted()->getName() === 'search';
				if ($submittedBySearch) {
					$form['isActive']->setValue(true);
				}

				if (!$isProfile) {
					// Single-tenant: profily (role v rámci účtu) nejsou, role identity je jediná
					$multiTenant = $this->_fancyAdmin->isMultiTenant();
					$this->addRoles($form, $this->getIdentityRoles($this->_fancyAdmin->getContext()), required: !$multiTenant || !$this->getProfileRoles($this->_fancyAdmin->getContext()));

					if ($multiTenant) {
						$form->addDynamicContainer(
							'profiles',
							function (StaticContainer $container) use ($form, $entity, $submittedBySearch) {
								$_profile = $entity?->getProfiles()[$container->getName()] ?? null;

								$container->addCheckbox('isActive', 'fcadmin.forms.user.labels.isActive');
								if ($submittedBySearch) {
									$container['isActive']->setValue(true);
								}
								$this->addRoles($container, $this->getProfileRoles($this->_fancyAdmin->getContext()), required: true);
								$container->addSelect('account', 'fcadmin.forms.user.labels.company', $this->_accountQueryFactory->create()->disableAccountFilter()->orById($_profile?->getAccount()->getId())->fetchPairs('fullName'))
									->setPrompt('---');
								$container->addSection(function () use ($form, $container, $entity, $_profile) {
									$form->mapToForm();
									$this->addProfileFields($container, $_profile, $container['roles']->getValue());
								}, 'account', watchForRedraw: [$container['account'], $container['roles']]);
							}
						);
					}

					$form->mapToForm();

					$roleControls = [$form['roles']];
					if ($multiTenant) {
						if (!$form->isSubmitted()) {
							$roleControls[] = $form['profiles'][DynamicContainer::NEW_PREFIX]['roles'];
						}
						foreach ($form['profiles']->getContainers() as $_profileContainer) {
							$roleControls[] = $_profileContainer['roles'];
						}
					}

					// SSO select — zobrazí se jen pokud vybraná role vyžaduje SSO
					if ($this->_fancyAdmin->isKeycloakEnabled()) {
						$form->addSection(function () use ($form, $entity) {
							$roleIds = $form['roles']->getValue();
							if (!empty($roleIds)) {
								$roles = $this->_aclRoleQueryFactory->create()->byId($roleIds)->fetch();
								$needsSso = array_any($roles, fn(AclRole $role) => $role->getNeedsSso());

								if ($needsSso) {
									$ssoClass = $this->_em->findEntityClassByInterface(Sso::class);
									$ssoRecords = $this->_em->getRepository($ssoClass)->findAll();
									$ssoPairs = [];
									foreach ($ssoRecords as $_sso) {
										$ssoPairs[$_sso->getId()] = $_sso->getName();
									}

									$form->addSelect('sso', 'fcadmin.forms.user.labels.sso', $ssoPairs)
										->setPrompt('---')
										->setRequired('fcadmin.forms.user.errors.ssoRequired');
								}
							}
						}, name: 'ssoSelect', watchForRedraw: $roleControls);
					}

					$form->addSection(function () use ($form, $entity) {
						$roleIds = $form['roles']->getValue();
						foreach (isset($form['profiles']) ? $form['profiles']->getContainers() : [] as $_profileContainer) {
							$roleIds = array_merge($roleIds, $_profileContainer['roles']->getValue());
						}
						$roles = $this->_aclRoleQueryFactory->create()->byId($roleIds)->fetch();
						$this->addIdentityFields($form, $entity instanceof Profile ? $entity->getIdentity() : $entity, $roles);
					}, name: 'roleBasedFields', watchForRedraw: $roleControls);
				} else {
					$this->addRoles($form, $this->getProfileRoles($this->_fancyAdmin->getContext()), required: true);
					$watchForRedraw = [$form['roles']];
					if (isset($form['account'])) {
						$watchForRedraw[] = $form['account'];
					}
					$form->addSection(function () use ($form, $entity) {
						$form->mapToForm();
						$this->addProfileFields($form, $entity, $form['roles']->getValue());
					}, name: 'profileFields', watchForRedraw: $watchForRedraw);
				}

				$form->addSubmit('submit', 'fcadmin.forms.user.labels.submit');
			}
		});
	}

	protected function addBasicIdentityFields(Container $container, bool $isEdit, bool $isProfile = true, ?Identity $editedIdentity = null): void
	{
		$container->addEmail('email', 'fcadmin.forms.user.labels.email')
			->setRequired(true);

		$container->addSubmit('search', 'Vyhledat')
			->setValidationScope([$container['email']])
			->onClick[] = function () use ($container) {
				$this->redrawControl($this->getName());
			};

		// Identita je globální: v backoffice se hledá i mimo to, co volající vidí, jinak by vznikla druhá
		// identita se stejným e-mailem a přihlášení obou by padalo (SEC-008). Profil existující identitu
		// připojí (ProfileFormTrait::initEntity()), tam je chyba jen pro identitu už v účtu.
		$existingQuery = $this->_identityQueryFactory->create();
		if (!$isProfile) {
			$existingQuery->disableSecurityFilter()->disableAccountFilter();
		}
		if (!$isEdit && $existingQuery->byEmail($container['email']->getValue())->byContext($this->_fancyAdmin->getContext())->fetchOneOrNull()) {
			$container['email']->addError('fcadmin.forms.user.errors.userAlreadyExists');
		}

		if ($isEdit || $container['email']->getValue()) {
			if (!$editedIdentity || !$this->isEmailChangeAllowed($editedIdentity)) {
				$container['email']->setHtmlAttribute('readonly');
			}
			$container['search']->setHtmlAttribute('hidden');
			if (isset($container->getForm()['account'])) {
				$container->getForm()['account']->setHtmlAttribute('readonly');
			}

			// Při úpravě editovaná identita - v poli může být nový e-mail od superadmina, podle
			// kterého by se našla jiná identita nebo žádná
			$identity = $editedIdentity ?? $this->_identityQueryFactory->create()->disableSecurityFilter()->disableAccountFilter()->byEmail($container['email']->getValue())->byContext($this->_fancyAdmin->getContext())->fetchOneOrNull();

			if ($this->isAllowedToEdit($identity)) {
				$container->addSection(function () use ($container) {
					$container->addText('firstName', 'fcadmin.forms.user.labels.firstName')
						->setRequired();
					$container->addText('lastName', 'fcadmin.forms.user.labels.lastName')
						->setRequired();
				}, blockName: BlockNameEnum::ROW);

				$container->addPhoneNumber('phoneNumber', 'fcadmin.forms.user.labels.phoneNumber', 'fcadmin.forms.user.errors.phoneNumber')
					->setRequired();

				if ($identity && $container->getForm()->isSubmitted() instanceof SubmitterControl && $container->getForm()->isSubmitted()->getName() === 'search') {
					$container['firstName']->setValue($identity->getFirstName());
					$container['lastName']->setValue($identity->getLastName());
					$container['phoneNumber']->setValue($identity->getPhoneNumber());
				}
			}
		}
	}

	/**
	 * @param AclRole[] $roles
	 */
	protected function addRoles(Container $container, array $roles, bool $required): void
	{
		// Nabízí se, co volající smí přidělit, a co už upravovaná entita má - jinak by formulář
		// s vyšší rolí nešel ani otevřít; změnu takové role odmítne validateRoleChanges()
		$assigned = $this->getAssignedRoleIds();
		$ceiling = $this->getPrivilegeCeiling();
		$roles = array_filter($roles, fn(AclRole $role): bool => isset($assigned[$role->getId()]) || $ceiling->canGrantRole($role));

		$rolePairs = [];
		foreach ($roles as $_aclRole) {
			$this->offeredRoles[$_aclRole->getId()] = $_aclRole;
			$rolePairs[$_aclRole->getId()] = $_aclRole->getName();
		}
		$container->addMultiSelect('roles', 'fcadmin.forms.user.labels.role', $rolePairs)
			->setRequired($required);
	}

	/**
	 * @throws DateMalformedStringException
	 * @throws InvalidArgument
	 * @throws InvalidLinkException
	 * @throws Exception
	 */
	public function processUserForm(Identity $identity): void
	{
		// Identita, token a job e-mailu v jedné transakci: spadlé zařazení e-mailu by jinak nechalo
		// uloženého uživatele bez odkazu na heslo a e-mail už po uložení opravit nejde (SEC-003)
		$this->_em->beginTransaction();
		try {
			$identity->setContext($this->_fancyAdmin->getContext());
			try {
				$this->_em->flush();
			} catch (UniqueConstraintViolationException) {
				$this->rollbackUserForm();
				$this->getPresenter()->flashMessageError('fcadmin.forms.user.errors.credentialsConstrain');
				return;
			}

			// Změna e-mailu superadminem: odkazy poslané na původní adresu přestanou platit dřív, než
			// odejde nový odkaz na novou adresu
			if ($this->previousEmail !== null && $this->previousEmail !== $identity->getEmail()) {
				$this->invalidateOnetimeTokens($identity);
				$this->_adminActionAudit->emailChange($identity, $this->previousEmail);
			}

			// SSO uživatel heslo nemá nikdy - bez téhle podmínky by dostal e-mail při každé
			// úpravě. Jakmile se mu SSO vypne, e-mail dostane, jinak by se nepřihlásil vůbec.
			$passwordMailSent = false;
			if (!$identity->getPassword() && !$this->getIdentityUsesSso($identity)) {
				$this->_mailer->sendPasswordRecoveryMail($identity, OnetimeToken::PASSWORD_CREATION_VALID_FOR, checkLimit: false);
				$this->_adminActionAudit->passwordReset($identity, AdminActionAudit::METHOD_EMAIL_LINK, AdminActionAudit::SOURCE_IDENTITY_FORM);
				$passwordMailSent = true;
			}

			$this->_em->commit();
		} catch (Throwable $e) {
			$this->rollbackUserForm();
			throw $e;
		}

		if ($passwordMailSent) {
			$this->getPresenter()->flashMessageSuccess('fcadmin.forms.user.messages.passwordMailSent', parameters: ['email' => $identity->getEmail()]);
		}
	}

	private function rollbackUserForm(): void
	{
		// Spadlý flush() z adt/doctrine-components vrátí celou transakci včetně té naší. rollback() bez
		// transakce by pak před 4.0.1 vyhodil NoActiveTransaction a přebil původní výjimku.
		if ($this->_em->getConnection()->isTransactionActive()) {
			$this->_em->rollback();
		}
	}

	/**
	 * Smí volající změnit e-mail existující identity? Správce účtu by změnou e-mailu a obnovou hesla
	 * převzal cizí účet (SEC-003), formulář identity v Backoffice to proto povolí jen superadminovi.
	 */
	protected function canChangeEmail(Identity $identity): bool
	{
		return false;
	}

	private function isEmailChangeAllowed(Identity $identity): bool
	{
		return $this->canChangeEmail($identity) && !$this->getIdentityUsesSso($identity);
	}

	/**
	 * Odkazy a kódy poslané na původní adresu (třeba s překlepem) nesmí po změně e-mailu dál platit.
	 * Jako OnetimeTokenService - validUntil místo usedAt, limit tokenů na IP počítá jen nepoužité.
	 */
	private function invalidateOnetimeTokens(Identity $identity): void
	{
		$this->_em->createQueryBuilder()
			->update(OnetimeToken::class, 'ot')
			->set('ot.validUntil', ':now')
			->where('ot.objectClass = :objectClass')
			->andWhere('ot.objectId = :objectId')
			->andWhere('ot.usedAt IS NULL')
			->andWhere('ot.validUntil > :now')
			->setParameter('objectClass', $identity::class)
			->setParameter('objectId', $identity->getId())
			->setParameter('now', new DateTimeImmutable())
			->getQuery()
			->execute();
	}

	/**
	 * Přihlašuje se identita přes SSO, takže lokální heslo nepotřebuje?
	 *
	 * Výchozí implementace zná jen Keycloak. Projekt s vlastním SSO mimo balíček metodu
	 * přepíše a výsledek getIdentityUsesKeycloak() v ní zachová.
	 */
	protected function getIdentityUsesSso(Identity $identity): bool
	{
		return $this->getIdentityUsesKeycloak($identity);
	}

	/**
	 * Deaktivovaná instance vrátí null a identita je pak běžný uživatel s heslem
	 * (nouzový režim, README 18.2) - e-mail na nastavení hesla tedy dostane.
	 */
	protected function getIdentityUsesKeycloak(Identity $identity): bool
	{
		return $this->_fancyAdmin->isKeycloakEnabled()
			&& $this->_fancyAdmin->getKeycloakManager()?->getInstanceForIdentity($identity) !== null;
	}

	protected function validateForm(Form $form): void
	{
		$entity = $this->getEntity();
		$identity = $entity instanceof Profile ? $entity->getIdentity() : $entity;

		if ($identity instanceof Identity && !$identity->isNew()) {
			// Uživatele s oprávněními, která volající sám nemá, nesmí měnit vůbec - ani jméno, aktivitu
			// nebo SSO (SEC-002)
			if (!$this->getPrivilegeCeiling()->canActAs($identity)) {
				$form->addError('fcadmin.forms.user.errors.notAllowed');
				return;
			}

			// E-mail je přihlašovací identifikátor: jeho změnou by správce převzal účet přes obnovu
			// hesla (SEC-003). Pole je jen readonly, server proto hodnotu kontroluje sám.
			$emailControl = $entity instanceof Profile ? $form['identity']['email'] : $form['email'];
			if ($emailControl->getValue() !== $identity->getEmail()) {
				if (!$this->canChangeEmail($identity)) {
					$emailControl->addError('fcadmin.forms.user.errors.emailChange');
					return;
				}
				// Keycloak hledá uživatele pro reset hesla, zablokování a odblokování podle e-mailu
				if ($this->getIdentityUsesSso($identity)) {
					$emailControl->addError('fcadmin.forms.user.errors.emailChangeSso');
					return;
				}
				$sameEmail = $this->_identityQueryFactory->create()->disableSecurityFilter()->disableAccountFilter()->byEmail($emailControl->getValue())->byContext($this->_fancyAdmin->getContext())->fetch();
				if (array_any($sameEmail, fn(Identity $other): bool => $other !== $identity)) {
					$emailControl->addError('fcadmin.forms.user.errors.emailTaken');
					return;
				}
				$this->previousEmail = $identity->getEmail();
			}
		}

		$this->validateRoleChanges($form, $entity);

		if (!isset($form['profiles'])) {
			return;
		}

		$hasProfiles = count($form['profiles']->getContainers()) > 0;
		if (!$hasProfiles && !$form['roles']->getValue()) {
			$form['roles']->addError('Role je povinná, pokud není přidaný žádný profil.');
		}
	}

	/**
	 * Přidat i odebrat smí volající jen role, které sám smí přidělit - i při smazání celého profilu.
	 */
	private function validateRoleChanges(Form $form, Identity|Profile|null $entity): void
	{
		$changes = [];
		if (isset($form['roles'])) {
			$oldRoles = match (true) {
				$entity instanceof Identity => $entity->getOwnRoles(),
				$entity instanceof Profile => $entity->getRoles(),
				default => [],
			};
			$changes[] = [$form['roles'], $oldRoles, $form['roles']->getValue()];
		}

		if (isset($form['profiles']) && $entity instanceof Identity) {
			$profiles = $entity->getProfiles();
			foreach ($form['profiles']->getContainers() as $name => $container) {
				$changes[] = [$container['roles'], isset($profiles[$name]) ? $profiles[$name]->getRoles() : [], $container['roles']->getValue()];
				unset($profiles[$name]);
			}
			foreach ($profiles as $removedProfile) {
				$changes[] = [$form, $removedProfile->getRoles(), []];
			}
		}

		$ceiling = $this->getPrivilegeCeiling();
		foreach ($changes as [$control, $oldRoles, $newRoleIds]) {
			$known = $this->offeredRoles;
			foreach ($oldRoles as $role) {
				$known[$role->getId()] = $role;
			}
			$oldRoleIds = array_map(fn(AclRole $role): int => $role->getId(), $oldRoles);
			$changedIds = array_merge(array_diff($newRoleIds, $oldRoleIds), array_diff($oldRoleIds, $newRoleIds));

			foreach ($changedIds as $roleId) {
				// Role mimo nabídku formulář nepřijme - kdyby přece, bere se jako nepřidělitelná
				if (!isset($known[$roleId]) || !$ceiling->canGrantRole($known[$roleId])) {
					$control->addError('fcadmin.forms.user.errors.roleNotAllowed');
					break;
				}
			}
		}
	}

	/**
	 * @return array<int, true> role upravované identity (i ze všech jejích profilů) nebo profilu
	 */
	private function getAssignedRoleIds(): array
	{
		$entity = $this->getEntity();
		$roles = match (true) {
			$entity instanceof Identity => PrivilegeCeiling::getAllRoles($entity),
			$entity instanceof Profile => $entity->getRoles(),
			default => [],
		};

		$ids = [];
		foreach ($roles as $role) {
			$ids[$role->getId()] = true;
		}

		return $ids;
	}

	private function getPrivilegeCeiling(): PrivilegeCeiling
	{
		return new PrivilegeCeiling($this->_securityUser, $this->_fancyAdmin);
	}

	protected function getIdentityRoles(?string $context): array
	{
		return  $this->_aclRoleQueryFactory->create()->byType(AclRoleTypeEnum::IDENTITY)->byContext($context)->fetch();
	}

	/**
	 * @throws \Exception
	 */
	protected function getProfileRoles(?string $context): array
	{
		return $this->_aclRoleQueryFactory->create()->byType(AclRoleTypeEnum::PROFILE)->byContext($context)->fetch();
	}
}
