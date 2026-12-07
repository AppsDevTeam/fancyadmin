<?php

namespace ADT\FancyAdmin\UI\Components\Grids\Traits\ResetPassword;

use ADT\DoctrineAuthenticator\OTP\OnetimeToken;
use ADT\DoctrineComponents\QueryObject\QueryObject;
use ADT\FancyAdmin\DI\Injects\AdminActionAuditInject;
use ADT\FancyAdmin\DI\Injects\FancyAdminInject;
use ADT\FancyAdmin\DI\Injects\MailerInject;
use ADT\FancyAdmin\Model\Audit\AdminActionAudit;
use ADT\FancyAdmin\Model\Entities\Traits\HasIdentity;
use ADT\FancyAdmin\Model\Security\Keycloak\PasswordResetEmailException;
use Contributte\Datagrid\Column\Action\Confirmation\StringConfirmation;
use Contributte\Translation\Exceptions\InvalidArgument;
use DateMalformedStringException;
use Doctrine\DBAL\Exception;
use Nette\Application\UI\InvalidLinkException;
use ReflectionException;

trait ResetPassword
{
	use MailerInject;
	use FancyAdminInject;
	use AdminActionAuditInject;

	abstract protected function createQueryObject(): QueryObject;

	public function injectResetPassword(): void
	{
		$this->onAnchor[] = function () {
			$this['grid']->addAction('newPasswordAgain', 'Nové heslo', 'newPasswordAgain!')
				->setIcon('lock')
				->setConfirmation(new StringConfirmation('fcadmin.grids.user.confirms.newPassword'))
				->setRenderCondition(fn(HasIdentity $hasIdentity) => $this->getCanResetPassword($hasIdentity))
				->setClass('');	//je potreba, protoze se jinak aplikuje classa btn btn-primary atd. a prida pozadi -> skareda iknka
		};
	}

	public function getCanResetPassword(HasIdentity $hasIdentity): bool
	{
		return (bool) $hasIdentity->getIdentity()->getEmail();
	}

	/**
	 * @throws DateMalformedStringException
	 * @throws InvalidArgument
	 * @throws ReflectionException
	 * @throws InvalidLinkException
	 * @throws Exception
	 */
	public function handleNewPasswordAgain(int $id): void
	{
		/** @var HasIdentity $hasIdentity */
		if (!$hasIdentity = $this->createQueryObject()->byId($id)->fetchOneOrNull()) {
			$this->error();
		}

		if (!$this->getCanResetPassword($hasIdentity)) {
			$this->getPresenter()->flashMessageError('fcadmin.grids.user.messages.mailErrorNoEmail');
			$this->getPresenter()->redirect('this');
		}

		$identity = $hasIdentity->getIdentity();

		// SSO (Keycloak) uživateli pošleme reset hesla přes Keycloak místo lokálního recovery mailu
		if ($this->_fancyAdmin->isKeycloakEnabled()) {
			// Deaktivovaná instance vrátí null a uživatel dostane lokální recovery mail jako každý jiný.
			$keycloak = $this->_fancyAdmin->getKeycloakManager()?->getInstanceForIdentity($identity);
			if ($keycloak !== null) {
				try {
					$keycloak->sendPasswordResetEmailOrFail($identity, $this->getPresenter()->link('//:Portal:Sign:in'));
					$this->_adminActionAudit->passwordReset($identity, AdminActionAudit::METHOD_SSO, AdminActionAudit::SOURCE_RESET_ACTION);
					$this->getPresenter()->flashMessageSuccess('fcadmin.grids.user.messages.mailSuccess');
				} catch (PasswordResetEmailException $e) {
					$this->_adminActionAudit->passwordReset($identity, AdminActionAudit::METHOD_SSO, AdminActionAudit::SOURCE_RESET_ACTION, failureReason: $e->reason);
					$this->getPresenter()->flashMessageError(
						'fcadmin.grids.user.messages.mailErrorSso.' . $e->reason,
						parameters: ['instance' => $e->instanceName, 'detail' => (string) $e->detail],
					);
				}
				return;
			}
		}

		// Akci spouští přihlášený admin nad cizím účtem, tokeny tak vznikají hromadně z jedné IP
		// (např. při zakládání desítek účtů). Rate limit podle IP tady nic nechrání, jen brání práci.
		$this->_mailer->sendPasswordRecoveryMail($identity, OnetimeToken::PASSWORD_RECOVERY_VALID_FOR, checkLimit: false);
		$this->_adminActionAudit->passwordReset($identity, AdminActionAudit::METHOD_EMAIL_LINK, AdminActionAudit::SOURCE_RESET_ACTION);

		$this->getPresenter()->flashMessageSuccess('fcadmin.grids.user.messages.mailSuccess');
	}
}
