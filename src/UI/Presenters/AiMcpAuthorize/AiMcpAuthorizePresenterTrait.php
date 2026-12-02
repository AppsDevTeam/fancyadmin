<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Presenters\AiMcpAuthorize;

use ADT\AiChat\Mcp\OAuth\AuthorizationRequest;
use ADT\AiChat\Mcp\OAuth\OAuthException;
use ADT\FancyAdmin\DI\Injects\FancyAdminInject;
use ADT\FancyAdmin\DI\Injects\ReturnPathInject;
use ADT\FancyAdmin\DI\Injects\SecurityUserInject;
use ADT\FancyAdmin\Model\AiChat\AiMcpOAuth;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\UI\Presenters\PresenterTrait;
use Kdyby\Autowired\Attributes\Autowire;
use Nette\Application\UI\Form;

/**
 * Souhlas s připojením MCP klienta (OAuth authorization endpoint): nepřihlášeného pošle na přihlášení
 * a zpět, přihlášenému ukáže klienta a kam se po souhlasu vrátí. Povolit = kód pro klienta, Zamítnout
 * = access_denied. Chybu klienta nebo adresy pro návrat jen ukáže - na neověřenou adresu se nepřesměrovává.
 */
trait AiMcpAuthorizePresenterTrait
{
	use PresenterTrait;
	use FancyAdminInject;
	use ReturnPathInject;
	use SecurityUserInject;

	#[Autowire]
	protected AiMcpOAuth $_aiMcpOAuth;

	protected ?AuthorizationRequest $aiMcpAuthorizationRequest = null;

	public function actionDefault(): void
	{
		$server = $this->_aiMcpOAuth->getServer();
		try {
			$request = $server->parseAuthorizationRequest($this->getHttpRequest()->getQuery());
		} catch (OAuthException $e) {
			if ($url = $e->getRedirectUrl()) {
				$this->redirectUrl($url);
			}
			$this->template->aiMcpError = $e->description;
			return;
		}

		if (!$this->_securityUser->isLoggedIn()) {
			$this->_returnPath->store($this->getHttpRequest()->getUrl());
			$this->redirect(':Portal:Sign:in');
		}

		$identity = $this->_securityUser->getIdentity();
		if (!$identity instanceof Identity || !$this->_aiMcpOAuth->isAllowed($identity)) {
			$this->template->aiMcpError = $this->_translator->translate('fcadmin.presenters.aiMcpAuthorize.notAllowed');
			return;
		}

		$this->aiMcpAuthorizationRequest = $request;
		$this->template->aiMcpError = null;
		$this->template->aiMcpClientName = $request->client->getClientName();
		$this->template->aiMcpRedirectHost = $request->getRedirectHost();
		$this->template->aiMcpIdentity = $identity;
	}

	protected function createComponentAiMcpAuthorizeForm(): Form
	{
		$form = new Form();
		$form->setTranslator($this->_translator);
		// zpět na tutéž adresu i s parametry OAuth - akce požadavek ověří znovu
		$form->setAction($this->getHttpRequest()->getUrl()->getAbsoluteUrl());
		$form->addProtection();
		$form->addSubmit('approve', 'fcadmin.presenters.aiMcpAuthorize.approve');
		$form->addSubmit('deny', 'fcadmin.presenters.aiMcpAuthorize.deny');
		$form->onSuccess[] = function (Form $form): void {
			$request = $this->aiMcpAuthorizationRequest ?? $this->error();
			$server = $this->_aiMcpOAuth->getServer();
			$this->redirectUrl($form['approve']->isSubmittedBy()
				? $server->approve($request, $this->_securityUser->getIdentity())
				: $server->deny($request));
		};

		return $form;
	}
}
