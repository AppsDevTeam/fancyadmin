<?php

namespace ADT\FancyAdmin\UI\Components\Forms\LostPassword;

use ADT\FancyAdmin\DI\Injects\AuthenticatorInject;
use ADT\FancyAdmin\DI\Injects\FancyAdminInject;
use ADT\FancyAdmin\DI\Injects\IdentityQueryFactoryInject;
use ADT\FancyAdmin\DI\Injects\MailerInject;
use ADT\FancyAdmin\DI\Injects\PasswordRecoveryInject;
use ADT\FancyAdmin\UI\Components\ControlTrait;
use ADT\Forms\Form;

trait LostPasswordFormTrait
{
	use ControlTrait;
	use IdentityQueryFactoryInject;
	use MailerInject;
	use AuthenticatorInject;
	use FancyAdminInject;
	use PasswordRecoveryInject;

	public function initForm(Form $form): void
	{
		$form->getElementPrototype()->class[] = 'login-form';

		$form->addEmail('email')
			->setHtmlAttribute('placeholder', 'fcadmin.forms.lostPassword.labels.email')
			->setRequired('fcadmin.forms.lostPassword.errors.emailRequired');

		$form->addSubmit('submit', 'fcadmin.forms.lostPassword.labels.submit');
		$form->getComponentSubmitButton('submit')->getControlPrototype()->class[] = 'w-100';
	}

	public function processForm(array $values): never
	{
		$httpRequest = $this->getPresenter()->getHttpRequest();
		$this->_passwordRecovery->request(
			$values['email'],
			$httpRequest->getRemoteAddress(),
			$httpRequest->getUrl()->getBaseUrl(),
			$this->_fancyAdmin->isKeycloakEnabled() ? $this->getPresenter()->link('//:Portal:Sign:in') : null,
		);

		$this->processFormRedirect($values['email']);
	}

	public function getEntityClass(): ?string
	{
		return null;
	}

	protected function processFormRedirect(string $email): never
	{
		$this->getPresenter()->flashMessageSuccess('fcadmin.forms.lostPassword.messages.success');
		$this->getPresenter()->redirect('lostPassword');
	}
}
