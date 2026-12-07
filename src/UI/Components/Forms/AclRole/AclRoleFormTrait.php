<?php

namespace ADT\FancyAdmin\UI\Components\Forms\AclRole;

use ADT\FancyAdmin\DI\Injects\EntityManagerInject;
use ADT\FancyAdmin\DI\Injects\AclRoleQueryFactoryInject;
use ADT\FancyAdmin\DI\Injects\FancyAdminInject;
use ADT\FancyAdmin\DI\Injects\SecurityUserInject;
use ADT\FancyAdmin\Model\Entities\AclRole;
use ADT\FancyAdmin\Model\Entities\Enums\AclRoleTypeEnum;
use ADT\FancyAdmin\Model\Security\PrivilegeCeiling;
use ADT\Forms\Form;
use Exception;

/**
 * @property AclRole $entity
 */
trait AclRoleFormTrait
{
	use EntityManagerInject;
	use AclRoleQueryFactoryInject;
	use FancyAdminInject;
	use SecurityUserInject;
	
	/**
	 * @throws Exception
	 */
	public function initForm(Form $form): void
	{
		$form->addText('name', 'fcadmin.forms.aclRole.name')
			->setRequired();

		$form->addSelect('type', 'fcadmin.forms.aclRole.type', [
				AclRoleTypeEnum::IDENTITY->value => 'fcadmin.forms.aclRole.types.identity',
				AclRoleTypeEnum::PROFILE->value => 'fcadmin.forms.aclRole.types.profile',
			])
			->setPrompt('---')
			->setRequired();

		// Bez pole se příznak při uložení nemění - administrátorskou roli smí založit jen administrátor
		if ($this->_securityUser->isAdmin()) {
			$form->addCheckbox('isAdmin', 'fcadmin.forms.aclRole.isAdmin');
		}

		if ($this->_fancyAdmin->isPasskeyEnabled()) {
			$form->addCheckbox('needs2fa', 'fcadmin.forms.aclRole.needs2fa');
		}

		if ($this->_fancyAdmin->isKeycloakEnabled()) {
			$form->addCheckbox('needsSso', 'fcadmin.forms.aclRole.needsSso');
		}

		// Politika hesel role. Identita jich muze mit vic, takze se pri nastavovani hesla
		// uplatni nejprisnejsi z nich - viz Model\Security\PasswordPolicy::strictestOf().
		$form->addCheckbox('passwordPolicyEnabled', 'fcadmin.forms.aclRole.passwordPolicyEnabled');

		$form->addInteger('passwordMinLength', 'fcadmin.forms.aclRole.passwordMinLength')
			->setNullable()
			->addConditionOn($form['passwordPolicyEnabled'], $form::Equal, true)
				->addRule($form::Min, 'fcadmin.forms.aclRole.errors.passwordMinLength', 1);

		$form->addCheckbox('passwordRequireUppercase', 'fcadmin.forms.aclRole.passwordRequireUppercase');
		$form->addCheckbox('passwordRequireLowercase', 'fcadmin.forms.aclRole.passwordRequireLowercase');
		$form->addCheckbox('passwordRequireDigit', 'fcadmin.forms.aclRole.passwordRequireDigit');
		$form->addCheckbox('passwordRequireSpecialChar', 'fcadmin.forms.aclRole.passwordRequireSpecialChar');

		$form->addInteger('sessionExpirationMinutes', 'fcadmin.forms.aclRole.sessionExpirationMinutes')
			->setNullable()
			->addRule($form::Min, 'fcadmin.forms.aclRole.errors.sessionExpirationMinutes', 1);

		$form->addInteger('sessionMaxDurationMinutes', 'fcadmin.forms.aclRole.sessionMaxDurationMinutes')
			->setNullable()
			->addRule($form::Min, 'fcadmin.forms.aclRole.errors.sessionMaxDurationMinutes', 1);

		$form->addSubmit('submit', 'fcadmin.forms.aclRole.submit');
	}

	protected function getEntityClass(): ?string
	{
		return $this->_em->findEntityClassByInterface(AclRole::class);
	}

	public function validateForm(?AclRole $entity, array $inputs, Form $form): void
	{
		// Roli s oprávněními, která volající sám nemá, nesmí měnit (oslabit 2FA nebo politiku hesel
		// administrátorské role, přejmenovat ji)
		if ($entity && !$entity->isNew() && !new PrivilegeCeiling($this->_securityUser, $this->_fancyAdmin)->canGrantRole($entity)) {
			$form->addError('fcadmin.forms.aclRole.errors.notAllowed');
			return;
		}

		$query = $this->_aclRoleQueryFactory->create()
			->disableSecurityFilter()
			->byName($inputs['name']);

		if ($entity && !$entity->isNew()) {
			$query->byIdNot($entity->getId());
		}

		if ($query->fetch()) {
			$form['name']->addError('fcadmin.forms.aclRole.errors.nameAlreadyExists');
		}
	}

	/**
	 * @throws Exception
	 */
	public function processForm(AclRole $entity): void
	{
		if ($entity->isNew()) {
			$entity->setContext($this->_fancyAdmin->getContext());
		}

		$this->_em->flush();
	}
}
