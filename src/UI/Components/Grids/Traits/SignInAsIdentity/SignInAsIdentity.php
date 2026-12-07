<?php

namespace ADT\FancyAdmin\UI\Components\Grids\Traits\SignInAsIdentity;

use ADT\DoctrineAuthenticator\OTP\OnetimeTokenService;
use ADT\FancyAdmin\DI\Injects\AdminActionAuditInject;
use ADT\FancyAdmin\DI\Injects\FancyAdminInject;
use ADT\FancyAdmin\DI\Injects\OnetimeTokenServiceInject;
use ADT\FancyAdmin\DI\Injects\SecurityUserInject;
use ADT\FancyAdmin\Model\Entities\Enums\AclResourceNameEnum;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\Entities\Traits\HasIdentity;
use ADT\FancyAdmin\Model\Security\PrivilegeCeiling;
use ADT\FancyAdmin\Model\Services\OnetimeTokenTypeEnum;
use ADT\FancyAdmin\UI\Components\ControlTrait;
use Nette\Http\IResponse;
use Nette\Utils\Html;

trait SignInAsIdentity
{
	use ControlTrait;
	use AdminActionAuditInject;
	use FancyAdminInject;
	use OnetimeTokenServiceInject;
	use SecurityUserInject;

	public function injectSignInAsIdentity(): void
	{
		$this->onAnchor[] = function () {
			if ($this->_securityUser->isAllowed(AclResourceNameEnum::BACKOFFICE_IDENTITIES_SIGNAS)) {
				$this['grid']->addHtmlDataAttribute('data-adt-portal-components-grids-traits-signInAsIdentity');
				$this['grid']
					->addAction('signInAsIdentity', '')
					->setRenderer(function ($item) {
						// Adresa přes link(), ne ručně složené `?do=...` - to by zahodilo persistentní
						// parametry presenteru (např. CSRF token signálů) a signál by se odmítl.
						return Html::el('a', [
							'href' => 'javascript:void(0);',
							'class' => 'noajax',
							'data-button-text' => $this->_translator->translate('fcadmin.grids.user.actions.signAsIdentityOpenInIncognitoWindow'),
							'data-sign-in-as-identity-url' => $this->link('signInAsIdentity!', ['id' => $item->getId()]),
						])
							->addHtml(Html::el('span', ['class' => 'fa fa-sign-in']))
							->addHtml('&nbsp;')
							->addText($this->_translator->translate('fcadmin.grids.user.actions.signAsIdentity'));
					});
			}
		};
	}

	public function handleSignInAsIdentity(int $id): void
	{
		if (
			!$this->_securityUser->isAllowed(AclResourceNameEnum::BACKOFFICE_IDENTITIES_SIGNAS)
			||
			!(
				/** @var HasIdentity $hasIdentity */
				$hasIdentity = $this->createQueryObject()->byId($id)->fetchOneOrNull()
			)
		) {
			$this->error();
		}
		// Pravo signAs muze mit i role bez is_admin (podpora, ktera se prihlasuje jako zakaznik) -
		// prihlaseni za identitu s opravnenimi, ktera sama nema, by ji o ne rozsirilo
		if (!new PrivilegeCeiling($this->_securityUser, $this->_fancyAdmin)->canActAs($hasIdentity->getIdentity())) {
			$this->error(httpCode: IResponse::S403_Forbidden);
		}
		$this->createSignAsIdentityLink($hasIdentity->getIdentity());
	}

	protected function createSignAsIdentityLink(Identity $identity): never
	{
		$expiresAt = new \DateTimeImmutable('+15 minutes');
		$token = $this->_onetimeTokenService->saveToken(\ADT\DoctrineAuthenticator\OTP\OnetimeTokenTypeEnum::LOGIN, $expiresAt, $identity, checkLimit: false);

		// Správce zůstává přihlášený sám za sebe, cílová identita se přihlásí odkazem v jiném okně
		// a v auditu je pak jen jako `login` - kdo ji tam poslal, ví jen tenhle záznam
		$this->_adminActionAudit->impersonation($identity, $expiresAt);

		$this->getPresenter()->payload->signAsIdentityLink = $this->getPresenter()->link('//Home:', [
			'token' => $token,
		]);

		$this->getPresenter()->sendPayload();
	}
}
