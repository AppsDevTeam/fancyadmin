<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Presenters\Profile;

use ADT\FancyAdmin\DI\Injects\AuthenticatorInject;
use ADT\FancyAdmin\DI\Injects\ChangePasswordFormFactoryInject;
use ADT\FancyAdmin\DI\Injects\FancyAdminInject;
use ADT\FancyAdmin\DI\Injects\PasskeyServiceInject;
use ADT\FancyAdmin\DI\Injects\PersonalDataFormFactoryInject;
use ADT\FancyAdmin\DI\Injects\SecurityUserInject;
use ADT\FancyAdmin\DI\Injects\TranslatorInject;
use ADT\FancyAdmin\Model\Security\Passkey\PasskeyException;
use ADT\FancyAdmin\Model\Security\Passkey\PasskeyService;
use ADT\FancyAdmin\UI\Components\Forms\Passkey\PasskeyFormFactory;
use ADT\FancyAdmin\UI\Components\Controls\SidePanel\SidePanelControl;
use ADT\FancyAdmin\UI\Components\Controls\SidePanel\SidePanelControlFactory;
use ADT\FancyAdmin\UI\Components\Grids\Passkey\PasskeyGrid;
use ADT\FancyAdmin\UI\Components\Grids\Passkey\PasskeyGridFactory;
use ADT\FancyAdmin\UI\Components\Grids\Session\SessionGrid;
use ADT\FancyAdmin\UI\Components\Grids\Session\SessionGridFactory;
use ADT\FancyAdmin\UI\Presenters\NoSecurityCheckAttribute;
use ADT\FancyAdmin\UI\Presenters\PresenterTrait;
use Nette\Application\ForbiddenRequestException;
use Nette\Utils\Json;
use Nette\Utils\JsonException;
use RuntimeException;

trait ProfilePresenterTrait
{
	use PresenterTrait;
	use SecurityUserInject;
	use AuthenticatorInject;
	use PersonalDataFormFactoryInject;
	use ChangePasswordFormFactoryInject;
	use FancyAdminInject;
	use PasskeyServiceInject;
	use TranslatorInject;

	public function actionDefault(): void
	{
		// Návrat z Keycloaku po úspěšné změně hesla (kc_action=UPDATE_PASSWORD) —
		// redirect zároveň vyčistí parametr z URL, aby se hláška neopakovala při refreshi.
		if ($this->getParameter('kcActionSuccess')) {
			$this->flashMessageSuccess('fcadmin.presenters.profile.passwordChanged');
			$this->redirect('default');
		}

		$this->getTemplate()->identity = $this->_securityUser->getIdentity();
		$this->getTemplate()->isPasskeyEnabled = $this->_fancyAdmin->isPasskeyEnabled();
		$this->getTemplate()->isPasskeyEnrollmentPending = $this->_passkeyService->isEnrollmentPending($this->_securityUser->getIdentity());
		$this->getTemplate()->isPasskeyEnrollmentRequired = $this->_passkeyService->isEnrollmentRequiredSession();
		$this->getTemplate()->canEditPersonalData = $this->_securityUser->isAllowedPersonalData();
		$this->getTemplate()->setFile(__DIR__ . '/default.latte');
	}

	// Presenter je z ACL vyjmutý (viz validatePresenterPermission), proto kontrola tady výslovně.
	public function handleEditPersonalData(): void
	{
		if (!$this->_securityUser->isAllowedPersonalData()) {
			throw new ForbiddenRequestException();
		}

		$this->redrawSidePanel('personalData');
	}

	public function handleChangePassword(): void
	{
		// SSO (Keycloak) uživatel si heslo spravuje v Keycloaku - místo formuláře pro změnu
		// lokálního hesla ho přesměrujeme na Keycloak (kc_action=UPDATE_PASSWORD), kde si
		// heslo změní rovnou (včetně ověření současného hesla) a vrátí se zpět na tuto stránku.
		if ($this->_fancyAdmin->isKeycloakEnabled()) {
			$identity = $this->_securityUser->getIdentity();
			// Deaktivovaná instance vrátí null a uživatel si mění lokální heslo jako každý jiný.
			$keycloak = $this->_fancyAdmin->getKeycloakManager()?->getInstanceForIdentity($identity);
			if ($keycloak !== null) {
				$backRedirect = $this->getPresenter()->link('//this');
				$this->getPresenter()->redirectUrl(
					$keycloak->getUpdatePasswordUrl($backRedirect, $identity->getEmail())
				);
			}
		}

		$this->redrawSidePanel('changePassword');
	}

	public function handleLogoutAll(): never
	{
		$this->_authenticator->clearIdentity(
			$this->_securityUser->getIdentity()->getAuthObjectId()
		);
		$this->getPortalUser()->logout(true);
		$this->redirect(':Portal:Sign:in');
	}

	// Signál odeslaného formuláře míří sem přímo a handleEditPersonalData() obchází.
	#[NoSecurityCheckAttribute]
	public function createComponentPersonalDataSidePanel(SidePanelControlFactory $factory): SidePanelControl
	{
		if (!$this->_securityUser->isAllowedPersonalData()) {
			throw new ForbiddenRequestException();
		}

		return $factory->create()
			->setFormFactory(fn() => $this->_personalDataFormFactory->create()
				->setEntity($this->_securityUser->getIdentity()));
	}

	#[NoSecurityCheckAttribute]
	public function createComponentChangePasswordSidePanel(SidePanelControlFactory $factory): SidePanelControl
	{
		return $factory->create()
			->setFormFactory(fn() => $this->_changePasswordFormFactory->create()
				->setEntity($this->_securityUser->getIdentity()));
	}

	public function createComponentSessionGrid(SessionGridFactory $factory): SessionGrid
	{
		return $factory->create();
	}

	// Passkey factories jsou nullable — projekt bez passkey tříd je nemá zaregistrované
	// a kdyby/autowired validuje parametry všech createComponent* metod už při attachi presenteru
	public function createComponentPasskeyGrid(?PasskeyGridFactory $factory = null): PasskeyGrid
	{
		if ($factory === null) {
			throw new RuntimeException('V projektu chybí implementace ' . PasskeyGridFactory::class . ' — vytvořte passkey třídy podle README (sekce 19).');
		}

		return $factory->create();
	}

	public function handleAddPasskey(): void
	{
		// Vypnutá featura — panel se ani neotevře
		try {
			$this->_passkeyService->assertEnabled();
		} catch (PasskeyException $e) {
			$this->flashMessageError($e->getMessage());
			$this->getPresenter()->redirect('this');
		}

		$this->redrawSidePanel('addPasskey');
	}

	/**
	 * AJAX signal — vrátí PublicKeyCredentialCreationOptions pro registraci nového
	 * klíče přihlášené identity (binárky base64url, challenge one-shot v session).
	 */
	public function handlePasskeyRegisterArgs(): void
	{
		try {
			$args = $this->_passkeyService->getRegistrationArgs($this->_securityUser->getIdentity());
		} catch (PasskeyException $e) {
			$this->getPresenter()->sendJson(['error' => $e->getMessage()]);
		}

		$this->getPresenter()->sendJson($args);
	}

	/**
	 * AJAX signal — ověří odpověď autentikátoru (JSON tělo: {name, credential})
	 * a uloží nový klíč. Vrací {redirect} pro reload stránky, nebo {error}.
	 */
	public function handlePasskeyRegisterVerify(): void
	{
		try {
			$data = Json::decode((string) $this->getPresenter()->getHttpRequest()->getRawBody(), true);
		} catch (JsonException) {
			$data = null;
		}

		$response = is_array($data) ? ($data['credential']['response'] ?? null) : null;
		$clientDataJSON = is_array($response) ? PasskeyService::base64UrlDecode($response['clientDataJSON'] ?? null) : null;
		$attestationObject = is_array($response) ? PasskeyService::base64UrlDecode($response['attestationObject'] ?? null) : null;
		$transports = is_array($response) && is_array($response['transports'] ?? null) ? $response['transports'] : null;

		try {
			if ($clientDataJSON === null || $attestationObject === null) {
				throw new PasskeyException($this->_translator->translate('fcadmin.passkeys.errors.invalidKey'));
			}

			$this->_passkeyService->processRegistration(
				$this->_securityUser->getIdentity(),
				$clientDataJSON,
				$attestationObject,
				is_string($data['name'] ?? null) ? $data['name'] : '',
				$transports,
			);
		} catch (PasskeyException $e) {
			$this->getPresenter()->sendJson(['error' => $e->getMessage()]);
		}

		// Bez markeru by uživatel, který si klíč právě vytvořil v bootstrap session,
		// vyletěl ven jako stará heslová session (README 19.8)
		$this->_passkeyService->markPasskeySession();

		// Klíč pro tenhle prohlížeč už uživatel má, zámek na Profilu končí (README 19.9)
		$this->_passkeyService->clearOtpSession();

		$this->flashMessageSuccess('fcadmin.passkeys.messages.added');
		$this->getPresenter()->redirect('this');
	}

	#[NoSecurityCheckAttribute]
	public function createComponentAddPasskeySidePanel(SidePanelControlFactory $factory, ?PasskeyFormFactory $passkeyFormFactory = null): SidePanelControl
	{
		if ($passkeyFormFactory === null) {
			throw new RuntimeException('V projektu chybí implementace ' . PasskeyFormFactory::class . ' — vytvořte passkey třídy podle README (sekce 19).');
		}

		return $factory->create()
			->setFormFactory(fn() => $passkeyFormFactory->create());
	}
}
