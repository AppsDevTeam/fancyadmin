<?php

namespace ADT\FancyAdmin\UI\Components\Grids\Traits\UnlockAccount;

use ADT\DoctrineComponents\QueryObject\QueryObject;
use ADT\FancyAdmin\DI\Injects\AdminActionAuditInject;
use ADT\FancyAdmin\DI\Injects\AuthenticatorInject;
use ADT\FancyAdmin\DI\Injects\FancyAdminInject;
use ADT\FancyAdmin\Model\Entities\Traits\HasIdentity;
use Contributte\Datagrid\Column\Action\Confirmation\StringConfirmation;
use Nette\Utils\Html;

/**
 * Zamčený účet (brzda přihlašování, README 33) a jeho odblokování správcem. Jen když brzdu
 * nastavuje fancyadmin - zjistit zámek stojí dotaz na každý řádek.
 */
trait UnlockAccount
{
	use AuthenticatorInject;
	use FancyAdminInject;
	use AdminActionAuditInject;

	/** @var array<string, bool> e-mail => zamčený, sloupec i akce se ptají na tentýž řádek */
	private array $lockedAccounts = [];

	abstract protected function createQueryObject(): QueryObject;

	public function injectUnlockAccount(): void
	{
		$this->onAnchor[] = function () {
			if (!$this->_fancyAdmin->isLoginProtectionEnabled()) {
				return;
			}

			$this['grid']->addColumnText('accountLocked', 'fcadmin.grids.user.labels.accountLocked')
				->setRenderer(fn(HasIdentity $hasIdentity) => $this->isAccountLocked($hasIdentity)
					? Html::el('span')->class('badge bg-danger')->setText($this->_translator->translate('fcadmin.grids.user.values.accountLocked'))
					: '');

			$this['grid']->addAction('unlockAccount', 'fcadmin.grids.user.actions.unlockAccount', 'unlockAccount!')
				->setIcon('unlock')
				->setConfirmation(new StringConfirmation('fcadmin.grids.user.confirms.unlockAccount'))
				->setRenderCondition(fn(HasIdentity $hasIdentity) => $this->isAccountLocked($hasIdentity))
				->setClass('');
		};
	}

	public function handleUnlockAccount(int $id): void
	{
		/** @var HasIdentity $hasIdentity */
		if (!$this->_fancyAdmin->isLoginProtectionEnabled() || !$hasIdentity = $this->createQueryObject()->byId($id)->fetchOneOrNull()) {
			$this->error();
		}

		$identity = $hasIdentity->getIdentity();
		if ($identity->getEmail()) {
			$this->_authenticator->unlockAccount($identity->getEmail());
			$this->_adminActionAudit->accountUnlock($identity);
		}

		$this->getPresenter()->flashMessageSuccess('fcadmin.grids.user.messages.unlockSuccess');
		$this->getGrid()->reload();
	}

	protected function isAccountLocked(HasIdentity $hasIdentity): bool
	{
		if (!$email = $hasIdentity->getIdentity()->getEmail()) {
			return false;
		}

		return $this->lockedAccounts[$email] ??= $this->_authenticator->isAccountLocked($email);
	}
}
