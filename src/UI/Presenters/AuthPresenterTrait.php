<?php

namespace ADT\FancyAdmin\UI\Presenters;

use ADT\FancyAdmin\DI\Injects\AccountQueryFactoryInject;
use ADT\FancyAdmin\DI\Injects\AuthenticatorInject;
use ADT\FancyAdmin\DI\Injects\ContainerInject;
use ADT\FancyAdmin\DI\Injects\EntityManagerInject;
use ADT\FancyAdmin\DI\Injects\FancyAdminInject;
use ADT\FancyAdmin\DI\Injects\LinkGeneratorInject;
use ADT\FancyAdmin\DI\Injects\PasskeyServiceInject;
use ADT\FancyAdmin\DI\Injects\ReturnPathInject;
use ADT\FancyAdmin\DI\Injects\SecurityUserInject;
use ADT\FancyAdmin\Model\Entities\File;
use ADT\FancyAdmin\Model\FileUploadRules;
use ADT\FancyAdmin\Model\Images\ImageUpload;
use ADT\FancyAdmin\Model\Menu\NavbarMenuFactory;
use ADT\FancyAdmin\Model\Menu\NavbarMenuState;
use ADT\FancyAdmin\Model\Menu\UserMenuFactory;
use ADT\FancyAdmin\UI\Components\Controls\SidePanel\SidePanelControl;
use ADT\FancyAdmin\UI\Components\Forms\SelectAccount\SelectAccountForm;
use ADT\FancyAdmin\UI\Components\Forms\SelectAccount\SelectAccountFormFactory;
use Nette\Application\AbortException;
use Nette\Application\Attributes\Persistent;
use Nette\Application\BadRequestException;
use Nette\Application\ForbiddenRequestException;
use Nette\Application\UI\InvalidLinkException;
use Nette\ComponentModel\IComponent;
use Nette\ComponentModel\IContainer;
use Nette\Http\IResponse;
use Nette\Security\AuthenticationException;
use LogicException;
use Nette\Utils\Strings;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;

trait AuthPresenterTrait
{
	use PresenterTrait;
	use EntityManagerInject;
	use LinkGeneratorInject;
	use AccountQueryFactoryInject;
	use FancyAdminInject;
	use AuthenticatorInject;
	use SecurityUserInject;
	use ReturnPathInject;
	use PasskeyServiceInject;
	use ContainerInject;

	const string SIGNAL_METHOD_PREFIX = 'handle';

	#[Persistent]
	public ?int $selectedAccount = null;

	#[Persistent]
	public ?string $gridFilterClass = null;

	#[Persistent]
	public array $gridFilterParameters = [];

	/**
	 * @throws InvalidLinkException
	 */
	protected function startup(): void
	{
		parent::startup();

		if ($token = $this->getParameter('token')) {
			try {
				$this->_securityUser->login($token, context: $this->_fancyAdmin->getContext());

				// Token vydava i API pokladny, kam se prihlasi i obsluha bez prava do portalu.
				// Autentizator to nehlida, viz AuthenticatorTrait::validateIdentity().
				if (!$this->_fancyAdmin->canSignIn($this->getPortalUser()->getIdentity())) {
					$this->flashMessageError('fcadmin.appGeneral.exceptions.noPermission');
					$this->getPortalUser()->logout(true);
					$this->redirect(':Portal:Sign:in');
				}

				// Přihlášení odkazem není přihlášení klíčem (README 19.8)
				$this->_passkeyService->clearPasskeySession();
				$this->_passkeyService->clearTwoFactorSession();

				$this->redirect('this');
			} catch (AuthenticationException) {}
		}

		if (!$this->getPortalUser()->isLoggedIn()) {
			$parameters = array_merge($this->getRequest()->getParameters());
			unset($parameters['token']);

			$this->getRequest()->setParameters(array_merge($this->getRequest()->getParameters()));

			// Kam se po přihlášení vrátit - vždycky do cookie, nikdy přes storeRequest().
			// Nepřihlášený požadavek tím pádem na session nesáhne bez ohledu na metodu,
			// takže session_storage nejde nafouknout requesty zvenčí.
			//
			// Cenou je, že se POST po přihlášení nezopakuje - uživatel skončí na cílové
			// stránce a formulář odešle znovu. Zopakování POSTu stejně z velké části
			// nefungovalo: CSRF token je `token ^ session ID`, takže když je uživatel
			// nepřihlášený kvůli vypršelé session, po loginu dostane jiné session ID
			// a replay na CSRF spadne.
			$this->_returnPath->store($this->getHttpRequest()->getUrl());
			$this->redirect(':Portal:Sign:in');
		}

		// Single-tenant účet nevybírá, vynuloval ho už checkRequirements()
		if ($this->_fancyAdmin->isMultiTenant()) {
			if ($this->getParameter('selectedAccount')) {
				$this->selectAccountFromParameter();
			} elseif ($this->getPortalUser()->isAllowed($this->_fancyAdmin->getBackofficeAclResource())) {
				if ($this->getPortalUser()->getIdentity()->getSelectedAccount()) {
					$this->getPortalUser()->getIdentity()->setSelectedAccount(null);
					$this->_em->flush();
				}
			} elseif ($this->getPortalUser()->getIdentity()->getSelectedAccount()) {
				// TODO odstranit
				try {
					$this->redirect(':PortalCustomer:Home:', ['selectedAccount' => $this->getPortalUser()->getIdentity()->getSelectedAccount()->getId()]);
				} catch (InvalidLinkException) {
					$this->redirect(':Portal:Home:', ['selectedAccount' => $this->getPortalUser()->getIdentity()->getSelectedAccount()->getId()]);
				}
			} else {
				// TODO odstranit
				try {
					$this->redirect(':PortalCustomer:Home:', ['selectedAccount' => $this->getFirstActiveAccountId()]);
				} catch (InvalidLinkException) {
					$this->redirect(':Portal:Home:', ['selectedAccount' => $this->getFirstActiveAccountId()]);
				}
			}
		}

		// TODO delame kvuli ublaboo datagridu ktery potrebuje sessionu uz pri vykresleni
		$this->getSession()->start();

		// Až tady, kdy je dořešený selectedAccount — bez něj nejde vygenerovat routa
		// PortalCustomer:Profile
		$this->enforcePasskeyLogin();

		$this->primaryTemplate = true;
	}

	/**
	 * Ucet z persistentniho parametru `selectedAccount` - mimo zakaznicke routy ho nese
	 * query string, takze ho FancyAdminCustomerRouteList nekontroluje. Ulozi se, az kdyz
	 * na nej identita smi; jinak 403 a vybrany ucet zustane beze zmeny (odkaz na cizi
	 * ucet by identitu jinak zamknul, vybrany ucet bez aktivniho profilu ji neprihlasi).
	 *
	 * @throws BadRequestException
	 */
	private function selectAccountFromParameter(): void
	{
		$identity = $this->getPortalUser()->getIdentity();

		$account = $identity->getSelectedAccount();
		if ($account?->getId() !== (int) $this->getParameter('selectedAccount')) {
			$account = $this->_accountQueryFactory->create()->disableAccountFilter()->byId($this->getParameter('selectedAccount'))->fetchOneOrNull();
			if (!$account) {
				throw new BadRequestException();
			}
		}

		if (!$this->_fancyAdmin->hasAccessToAccount($identity, $account)) {
			throw new ForbiddenRequestException();
		}

		if ($identity->getSelectedAccount() !== $account) {
			$identity->setSelectedAccount($account);
			$this->_em->flush();
		}
	}

	/**
	 * Single-tenant: účet se nevybírá, identita ho mít nemá.
	 */
	private function clearSelectedAccount(): void
	{
		$identity = $this->getPortalUser()->getIdentity();

		// Účet vybraný z doby před přepnutím do single-tenant režimu - dotazy ho sice
		// ignorují, ale formuláře a šablony se na něj ptají (pole účtu, barvy účtu)
		if ($identity->getSelectedAccount()) {
			$identity->setSelectedAccount(null);
			$this->_em->flush();
		}
	}

	/**
	 * Vynucení přihlášení klíčem u identity s rolí `needs2fa` (README 19.8).
	 * Při vypnutém `passkeyEnabled` no-op.
	 *
	 * Na pořadí záleží: session z jednorázového kódu je pro druhou kontrolu „heslová"
	 * a bez první větve by ji rovnou odhlásila.
	 *
	 * @throws InvalidLinkException
	 */
	private function enforcePasskeyLogin(): void
	{
		$identity = $this->getPortalUser()->getIdentity();

		// Session z jednorázového kódu druhým faktorem prošla, takže se nesmí propadnout do
		// kontroly níž, která by ji jako „heslovou" odhlásila. Na Profilu ji drží jen
		// passkeyEnrollmentRequired (README 19.9).
		if ($this->_passkeyService->isOtpSession()) {
			if ($this->_passkeyService->isEnrollmentRequiredSession() && !$this->isProfilePresenter()) {
				$this->flashMessageWarning('fcadmin.passkeys.twoFactor.enrollmentRequired');
				$this->redirect('Profile:default');
			}

			return;
		}

		// Stará heslová session identity, která už klíč má: heslo je pro ni mrtvé
		if (
			$this->_passkeyService->isPasskeyRequired($identity)
			&&
			$this->_passkeyService->hasPasskeys($identity)
			&&
			!$this->_passkeyService->isPasskeySession()
		) {
			$this->flashMessageError('fcadmin.passkeys.errors.passwordSessionRevoked');
			$this->getPortalUser()->logout(true);
			$this->redirect(':Portal:Sign:in');
		}

		// Bootstrap okno: dokud uživatel klíč nemá, pustíme ho jen na Profil, kde si ho
		// zaregistruje (Profile presenter je proto vyjmutý i z ACL checku níž)
		if ($this->_passkeyService->isEnrollmentPending($identity) && !$this->isProfilePresenter()) {
			$this->flashMessageWarning('fcadmin.passkeys.messages.enrollmentRequired');
			$this->redirect('Profile:default');
		}
	}

	/**
	 * Ucet, na ktery presmerovat uzivatele bez vybraneho uctu. Musi mit aktivni profil -
	 * na ucet s deaktivovanym profilem by ho SelectAccountListener stejne nepustil.
	 *
	 * Bez aktivniho profilu uzivatel v portalu nema co delat, odhlasi se.
	 *
	 * @throws AbortException
	 */
	private function getFirstActiveAccountId(): int
	{
		if ($account = $this->getPortalUser()->getIdentity()->getActiveAccounts()[0] ?? null) {
			return $account->getId();
		}

		$this->flashMessageError('fcadmin.appGeneral.exceptions.noPermission');
		$this->getPortalUser()->logout(true);
		$this->redirect(':Portal:Sign:in');
	}

	private function isProfilePresenter(): bool
	{
		$parts = explode(':', $this->getName());

		return end($parts) === 'Profile';
	}

	/**
	 * @throws ReflectionException
	 * @throws ForbiddenRequestException
	 */
	public function checkRequirements($element): void
	{
		parent::checkRequirements($element);
		if ($this->getPortalUser()->isLoggedIn()) {
			// Dřív než se kontrolují práva - role profilu na vybraném účtu by se do nich započítaly
			if (!$this->_fancyAdmin->isMultiTenant()) {
				$this->clearSelectedAccount();
			}

			// Přihlášení bez práva do portálu odmítne FancyAdmin::canSignIn(); tohle je
			// session, které právo odebrali až po přihlášení (role profilu změněná na
			// takovou, co do portálu nesmí). Odhlásit, ne 403 - každý vstup do portálu
			// vede na úvodní stránku, kam už nesmí, a z chybové stránky se nedostane ven.
			// Tady, ne ve startup(): checkRequirements() běží dřív.
			if (!$this->_fancyAdmin->canSignIn($this->getPortalUser()->getIdentity())) {
				$this->flashMessageError('fcadmin.appGeneral.exceptions.noPermission');
				$this->getPortalUser()->logout(true);
				$this->redirect(':Portal:Sign:in');
			}

			if (
				$this->_fancyAdmin->isMultiTenant()
				&&
				$this->isLinkCurrent($this->_fancyAdmin->getDefaultBackofficeRoute())
				&&
				!$this->getPortalUser()->isAllowed($this->_fancyAdmin->getBackofficeAclResource())
			) {
				$this->redirect($this->_fancyAdmin->getDefaultCustomerRoute(), ['selectedAccount' => $this->getFirstActiveAccountId()]);
			}

			if (!$this->validateSecurityAttributes($element)) {
				$this->validatePresenterPermission();
			}
		}
	}

	/**
	 *
	 * @param ReflectionClass|ReflectionMethod $element
	 * @throws ReflectionException
	 * @throws ForbiddenRequestException
	 * @return bool Whether a SecurityCheckAttribute was found and processed on the action method
	 *              (render method for an action without one)
	 */
	private function validateSecurityAttributes(ReflectionClass|ReflectionMethod $element): bool
	{
		$reflection = new ReflectionClass($this->getPresenter()::class);

		// Akce nemusí mít action<Name>(), stačí jí render<Name>() - i ten může nést atribut
		$found = false;
		foreach ([static::formatActionMethod($this->getAction()), static::formatRenderMethod($this->getAction())] as $method) {
			if ($reflection->hasMethod($method)) {
				$found = $this->validateSecurityAttributesOfMethod($reflection->getMethod($method));
				break;
			}
		}

		if ($element instanceof ReflectionMethod && str_starts_with($element->getName(), self::SIGNAL_METHOD_PREFIX)) {
			$this->validateSecurityAttributesOfMethod($element);
		}

		return $found;
	}

	/**
	 * Komponentu s #[SecurityCheckAttribute] na createComponent<Name>() vytvoří jen uživatel s tím právem.
	 * Panel zprava musí mít na createComponent metodě atribut vždycky (validateSidePanelSecurity()).
	 *
	 * @throws ForbiddenRequestException
	 */
	protected function createComponent(string $name): ?IComponent
	{
		$method = 'createComponent' . ucfirst($name);
		if (method_exists($this, $method)) {
			$reflection = new ReflectionMethod($this, $method);
			$this->validateSecurityAttributesOfMethod($reflection);
			if (SidePanelSecurity::isSidePanel($name, $reflection)) {
				$this->validateSidePanelSecurity($name, $reflection);
			}
		}

		return parent::createComponent($name);
	}

	/**
	 * Formulář panelu zprava se odesílá signálem komponenty (`sidePanel-form-submit`) a u něj se ověří jen
	 * právo akce, ne signálu presenteru, kterým se panel otevírá. Kdo stránku vidí, ale panel otevřít nesmí,
	 * by formulář jinak přesto odeslal. Proto panel bez atributu spadne - právo musí určit vývojář:
	 * #[SecurityCheckAttribute], #[SecurityCheckSignalAttribute] (právo otevíracího signálu, ověří se při
	 * signálu do panelu), nebo #[NoSecurityCheckAttribute] (stačí právo stránky).
	 *
	 * @throws ForbiddenRequestException
	 */
	private function validateSidePanelSecurity(string $name, ReflectionMethod $method): void
	{
		if (!SidePanelSecurity::hasSecurityAttribute($method)) {
			throw new LogicException(
				'Panel zprava ' . static::class . '::' . $method->getName() . '() nemá atribut s právem: přidejte '
				. '#[SecurityCheckAttribute], #[SecurityCheckSignalAttribute] nebo #[NoSecurityCheckAttribute].'
			);
		}

		$signalAttributes = $method->getAttributes(SecurityCheckSignalAttribute::class);
		$receiver = (string) ($this->getSignal()[0] ?? '');
		if (!$signalAttributes || ($receiver !== $name && !str_starts_with($receiver, $name . IComponent::NameSeparator))) {
			return;
		}

		$attribute = $signalAttributes[0]->newInstance();
		$signal = $this->getParameter('editId') ? $attribute->getSignal() : $attribute->getNewSignal();
		$handler = static::formatSignalMethod($signal);
		// Signál, který neexistuje, panel neotevře, a tak ho nesmí odeslat nikdo
		if (!method_exists($this, $handler)) {
			throw new ForbiddenRequestException();
		}

		$this->validateSecurityAttributesOfMethod(new ReflectionMethod($this, $handler));
	}

	/**
	 * @throws ForbiddenRequestException
	 */
	public function processSignal(): void
	{
		$this->validateComponentSignal();

		parent::processSignal();
	}

	/**
	 * U signálu komponenty volá Nette checkRequirements() komponenty, ne presenteru, takže by se
	 * #[SecurityCheckAttribute] na handle<Signál>() komponenty ani na createComponent metodách vnořených
	 * komponent neověřil. Ověří se tu celá cesta k příjemci signálu, createComponent na presenteru hlídá
	 * createComponent().
	 *
	 * @throws ForbiddenRequestException
	 */
	private function validateComponentSignal(): void
	{
		[$receiver, $signal] = $this->getSignal() ?? ['', null];
		if ($signal === null || $receiver === '') {
			return;
		}

		$component = $this;
		foreach (explode(IComponent::NameSeparator, $receiver) as $name) {
			if (!$component instanceof IContainer) {
				return;
			}

			$method = 'createComponent' . ucfirst($name);
			if ($component !== $this && method_exists($component, $method)) {
				$this->validateSecurityAttributesOfMethod(new ReflectionMethod($component, $method));
			}

			$component = $component->getComponent($name, false);
		}

		$handler = static::formatSignalMethod($signal);
		if ($component !== null && method_exists($component, $handler)) {
			$this->validateSecurityAttributesOfMethod(new ReflectionMethod($component, $handler));
		}
	}

	/**
	 * @throws ForbiddenRequestException
	 * @return bool Whether a SecurityCheckAttribute was found and processed
	 */
	private function validateSecurityAttributesOfMethod(ReflectionMethod $reflectionMethod): bool
	{
		$found = false;
		foreach ($reflectionMethod->getAttributes(SecurityCheckAttribute::class) as $attribute) {
			$found = true;

			if (!$this->getPortalUser()->isAllowed($attribute->newInstance()->getResourceName())) {
				throw new ForbiddenRequestException();
			}
		}

		return $found;
	}

	/**
	 * @throws ForbiddenRequestException
	 */
	private function validatePresenterPermission(): void
	{
		// Profil ukazuje vždy jen data přihlášeného uživatele a resource
		// `portalBackoffice.profile` / `portalCustomer.profile` projekty typicky nemají —
		// bez výjimky by neadmin skončil ve 403 místo u registrace klíče (README 19.8)
		if ($this->isProfilePresenter()) {
			return;
		}

		$parts = explode(':', $this->getName());
		$resource = lcfirst($parts[0]) . '.' . lcfirst($parts[1]);

		if (!$this->getPortalUser()->isAllowed($resource)) {
			throw new ForbiddenRequestException();
		}
	}

	public function handleEditGridFilter(): void
	{
		$this->redrawSidePanel('gridFilter');
	}

	public function handleRemoveGridFilter(): void
	{
		if ($gridFilter = $this->gridFilterQueryFactory->create()->byId($this->getParameter('removeId'))->fetchOneOrNull()) {
			$this->_em->remove($gridFilter);
			$this->_em->flush();
		}
	}

	/**
	 * Obrázek z editoru HugeRte (`images_upload_url`, viz getJsComponentsConfig()). Editor posílá pole `file`
	 * a čeká JSON `{location}`, chybu pozná podle stavového kódu - požadavek není ajaxový, payload by nedostal.
	 */
	public function handleEditorUpload(): void
	{
		$file = $this->getHttpRequest()->getFile('file');
		// pripona podle obsahu, ne podle jmena od uzivatele - viz FileUploadRules::EDITOR_EXTENSIONS
		$extension = FileUploadRules::EDITOR_EXTENSIONS[(string) $file?->getContentType()] ?? null;
		if (!$file || !$file->isOk() || $file->getSize() > FileUploadRules::MAX_FILE_SIZE || $extension === null) {
			$this->getHttpResponse()->setCode(IResponse::S400_BadRequest);
			$this->sendJson([]);
		}

		// Jmeno jen z casti pred priponou, webalize primo - FileUpload::getSanitizedName() vola isImage(),
		// ktere potrebuje ext-gd, a bez nej kazdy upload skoncil vyjimkou.
		$name = Strings::webalize(pathinfo($file->getUntrustedName(), PATHINFO_FILENAME), lower: false);
		$path = $file->getTemporaryFile();
		$name = ($name === '' ? 'file' : $name) . '.' . $extension;
		// se zapnutými fotkami (images.enabled) jako fotka z formuláře: otočení z EXIF, zmenšení nad maxEdge, bez metadat
		$imageUpload = $this->_container->getByType(ImageUpload::class, false);
		if ($imageUpload instanceof ImageUpload) {
			if (!$imageUpload->fitsPixelsFile($path)) {
				$this->getHttpResponse()->setCode(IResponse::S400_BadRequest);
				$this->sendJson([]);
			}
			[$path, $name] = $imageUpload->prepare($path, $name, (string) $file->getContentType());
		}
		$fileEntityClass = $this->_em->findEntityClassByInterface(File::class);
		/** @var File $fileEntity */
		$fileEntity = (new $fileEntityClass)
			->setTemporaryFile($path, $name);

		$this->_em->persist($fileEntity);
		$this->_em->flush();

		$this->sendJson(['location' => $fileEntity->getUrl()]);
	}

	/** `images_upload_url: true` v nastavení huge-rte projektu = obrázky z editoru nahrává handleEditorUpload() */
	protected function getJsComponentsConfig(): array
	{
		$config = parent::getJsComponentsConfig();
		if (($config['huge-rte']['images_upload_url'] ?? null) === true) {
			$config['huge-rte']['images_upload_url'] = $this->link('editorUpload!');
		}

		return $config;
	}

	public function beforeRender(): void
	{
		parent::beforeRender();
		$menuNamespace = $this->getMenuFactoryNamespace();
		$className = $menuNamespace . '\\NavbarMenuFactory';
		$userMenuClassName = $menuNamespace . '\\UserMenuFactory';
		// Factory se skladaji pres DI kontejner, aby si mohly injectnout sluzby (prihlaseneho
		// uzivatele, prekladac) - trida bez konstruktoru vznikne stejne jako pres `new`.
		/** @var NavbarMenuFactory $navbarMenuFactory */
		$navbarMenuFactory = $this->_container->createInstance($className);
		/** @var UserMenuFactory $userMenuFactory */
		$userMenuFactory = $this->_container->createInstance($userMenuClassName);
		$module = explode(':', $this->getName())[0];
		$menuState = new NavbarMenuState($this->getSession(NavbarMenuState::SESSION_SECTION));
		$navbarMenu = $navbarMenuFactory->create()
			->setLinkGenerator($this->_linkGenerator)
			->resolveAclResources($module)
			->setState($menuState);
		$menuState->recordVisit($navbarMenu, $this);
		$this->getTemplate()->navbarMenu = $navbarMenu;
		$this->getTemplate()->userMenu = $userMenuFactory->create()->setLinkGenerator($this->_linkGenerator);
	}

	/** Zavření / otevření podsekce podmenu (NavbarSubmenu::setCollapsibleHeadings()), volá sideMenu.js. */
	public function handleToggleSubmenuHeading(string $menuItem, string $heading, bool $collapsed = false): void
	{
		(new NavbarMenuState($this->getSession(NavbarMenuState::SESSION_SECTION)))
			->setHeadingCollapsed($menuItem, $heading, $collapsed);
		$this->sendPayload();
	}

	/**
	 * Namespace, ve kterém leží `NavbarMenuFactory` a `UserMenuFactory` modulu. Výchozí je
	 * `<modul>\Presenters` podle třídy presenteru; projekt s jinou strukturou namespace přepíše.
	 */
	protected function getMenuFactoryNamespace(): string
	{
		$position = strpos(static::class, '\\Presenters\\');
		if ($position === false) {
			throw new LogicException(static::class . ' neleží v namespace `…\\Presenters\\…`, přepište getMenuFactoryNamespace().');
		}

		return substr(static::class, 0, $position + strlen('\\Presenters'));
	}

	/**
	 * @throws AbortException
	 */
	public function redrawSidePanel(?string $name = null): never
	{
		$sidePanel = $this[$name ? $name . ucfirst('sidePanel') : 'sidePanel'];
		$snippet = $sidePanel instanceof SidePanelControl ? $sidePanel->getSnippetName() : 'sidePanel';
		$this->getPresenter()->payload->snippets[$this->getSnippetId($snippet)] = $sidePanel->renderToString();
		$this->getPresenter()->sendPayload();
	}

	public function createComponentSelectAccountForm(SelectAccountFormFactory $factory): SelectAccountForm
	{
		return $factory->create();
	}
}
