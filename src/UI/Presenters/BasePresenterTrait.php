<?php

namespace ADT\FancyAdmin\UI\Presenters;

use ADT\FancyAdmin\DI\Injects\EntityManagerInject;
use ADT\FancyAdmin\DI\Injects\FancyAdminInject;
use ADT\FancyAdmin\DI\Injects\JsComponentsInject;
use ADT\FancyAdmin\DI\Injects\PushInject;
use ADT\FancyAdmin\DI\Injects\QuickbarSettingsInject;
use ADT\FancyAdmin\DI\Injects\SecurityUserInject;
use ADT\FancyAdmin\DI\Injects\TranslatorInject;
use ADT\FancyAdmin\Model\Menu\StringResource;
use ADT\FancyAdmin\Model\Quickbar\QuickbarItem;
use ADT\FancyAdmin\Model\Security\Keycloak\KeycloakSessionSection;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use Exception;
use Nette\Application\Attributes\Persistent;
use Nette\Application\UI\InvalidLinkException;
use Nette\Http\Session;
use Nette\Utils\Json;
use stdClass;

trait BasePresenterTrait
{
	use PresenterTrait;
	use SignalCsrfProtection {
		SignalCsrfProtection::processSignal as signalCsrfProcessSignal;
	}
	use FancyAdminInject;
	use EntityManagerInject;
	use TranslatorInject;
	use JsComponentsInject;
	use QuickbarSettingsInject;
	use PushInject;
	use SecurityUserInject;

	protected bool $primaryTemplate = false;

	/**
	 * Trvale panely tak, jak je nasel signal (null = zadny signal nebyl), a jak se vykreslily - viz afterRender().
	 *
	 * @var list<PersistentNotice>|null
	 */
	private ?array $persistentNoticesBeforeSignal = null;
	/** @var list<PersistentNotice> */
	private array $renderedPersistentNotices = [];

	#[Persistent]
	public string $backlink = '';

	protected function beforeRender(): void
	{
		parent::beforeRender();

		// Ajaxový přechod mezi přihlášením a aplikací překreslí jen snippety, rychlá lišta, push
		// a další části mimo snippet body by zůstaly podle předchozí stránky - načte se celá
		$layout = $this->getHttpRequest()->getHeader('X-Fancyadmin-Layout');
		if ($this->isAjax() && $layout !== null && $layout !== ($this->primaryTemplate ? 'primary' : 'plain')) {
			$this->payload->forceRedirect = true;
			$this->redirectUrl((string) $this->getHttpRequest()->getUrl());
		}

		$this->getTemplate()->user = $this->getPortalUser();
		$this->getTemplate()->originalTemplate = __DIR__ . '/@layout.latte';
		$this->getTemplate()->primaryTemplate = $this->primaryTemplate;
		$this->getTemplate()->logoFileName = $this->_fancyAdmin->getLogoPublicPath();
		$this->getTemplate()->faviconFileNamePng = $this->_fancyAdmin->getFaviconFileNamePng();
		$this->getTemplate()->faviconFileNameSvg = $this->_fancyAdmin->getFaviconFileNameSvg();
		$this->getTemplate()->appIconsDir = $this->_fancyAdmin->getAppIconsDir();
		$this->getTemplate()->icon = $this->_fancyAdmin->getLogoMenuPath();
		$this->getTemplate()->iconCollapsed = $this->_fancyAdmin->getLogoMenuCollapsedPath();
		$this->getTemplate()->sideMenuToggle = $this->_fancyAdmin->getSideMenuToggle();
		$this->getTemplate()->sideMenuToggleIcon = $this->_fancyAdmin->getSideMenuToggleIcon();
		$this->getTemplate()->loginPageLogoPath = $this->_fancyAdmin->getLoginPageLogoPath();
		$this->getTemplate()->isSignInPage = $this->isSignInPage();
		$this->getTemplate()->hmr = $this->_fancyAdmin->getHmr();
		$this->getTemplate()->projectName = $this->_fancyAdmin->getProjectName();
		$this->getTemplate()->project = $this->_fancyAdmin->getProject();
		$this->getTemplate()->radius = $this->_fancyAdmin->getRadius();
		$this->getTemplate()->colors = $this->_fancyAdmin->getColors();
		$this->getTemplate()->darkColors = $this->_fancyAdmin->getDarkColors();
		$this->getTemplate()->quickbarItems = $this->primaryTemplate ? $this->getQuickbarItems() : [];
		$this->getTemplate()->quickbarAiUrl = in_array(QuickbarItem::Ai, $this->getTemplate()->quickbarItems, true) ? $this->getQuickbarAiUrl() : null;
		$pushSubscription = $this->getPushSubscription();
		$this->getTemplate()->pushSubscription = $pushSubscription !== null
			? Json::encode($pushSubscription + ['refreshUrl' => $this->link('this', ['do' => 'pushSubscription'])])
			: null;
		$this->getTemplate()->persistentNotices = $this->loadRenderedPersistentNotices();
		$this->_jsComponents->setProjectComponents($this->getJsComponentsConfig());
		$this->getTemplate()->jsComponentsConfig = $this->_jsComponents->generateConfig();

		// Keycloak — dynamický frame-src CSP header pro silent SSO iframe
		if ($this->_fancyAdmin->isKeycloakEnabled()) {
			$ssoClass = $this->_em->findEntityClassByInterface(\ADT\FancyAdmin\Model\Entities\Sso::class);
			$ssoRecords = $this->_em->getRepository($ssoClass)->findAll();
			if (!empty($ssoRecords)) {
				// Do hlavičky jde jen origin, ne uložená hodnota. CSP stejně porovnává origin,
				// takže se tím nic neztrácí - a hodnota z administrace se do bezpečnostní
				// hlavičky nedostane tak, jak ji tam někdo napsal.
				//
				// Samotná validace pole nestačí: `https://kc.example.com/a;b` je platná URL,
				// ale středník v hlavičce ukončí direktivu a zbytek jejích zdrojů zahodí.
				// Hodnoty uložené před zavedením validace navíc můžou být cokoli včetně
				// `javascript:` (nález WEB-11).
				$ssoUrls = [];
				foreach ($ssoRecords as $sso) {
					if ($origin = self::getCspOrigin($sso->getHostUrl())) {
						$ssoUrls[] = $origin;
					}
				}

				if ($ssoUrls) {
					$urls = implode(' ', $ssoUrls);
					$currentCsp = $this->getHttpResponse()->getHeader('Content-Security-Policy') ?? '';

					// SSO URL se doplní do connect-src (obnova tokenu XHR) i frame-src (silent
					// SSO iframe). Obojí musí rozšířit direktivu, pokud už v hlavičce je -
					// z opakované direktivy prohlížeč respektuje jen první výskyt, takže
					// přilepení druhé na konec by se tiše ignorovalo a iframe by se zablokoval.
					foreach (['connect-src', 'frame-src'] as $directive) {
						if (preg_match('/' . $directive . '\s+([^;]+)/', $currentCsp, $m)) {
							$currentCsp = str_replace($m[0], $m[0] . ' ' . $urls, $currentCsp);
						} else {
							$currentCsp .= '; ' . $directive . ' \'self\' ' . $urls;
						}
					}

					$this->getHttpResponse()->setHeader('Content-Security-Policy', $currentCsp);
				}
			}
		}

		// Keycloak settings pro frontend (keycloak-js adapter)
		$keycloakSettingsJson = '';
		if ($this->_fancyAdmin->isKeycloakEnabled()) {
			$isKeycloakUserLoggedIn = $this->getPortalUser()->isLoggedIn()
				&& $this->getPresenter()->getSession(KeycloakSessionSection::SECTION_NAME)->get(KeycloakSessionSection::ID_TOKEN) !== null;

			if ($isKeycloakUserLoggedIn) {
				$keycloak = $this->_fancyAdmin->getKeycloakManager()?->getInstanceFromSession();
				if ($keycloak !== null) {
					$keycloakSettingsJson = Json::encode([
						'realm' => $keycloak->getRealm(),
						'clientId' => $keycloak->getFrontendClientId(),
						'url' => $keycloak->getHostUrl(),
						'silentCheckSsoUrl' => $keycloak->getSilentCheckSsoUri(),
						'logoutUrl' => $this->getPresenter()->link('//:Portal:Sign:out'),
					]);
				}
			}
		}
		$this->getTemplate()->keycloakSettingsJson = $keycloakSettingsJson;
	}


	/**
	 * Přihlášený uživatel portálu (administrace). Traity se ptají jeho, ne `getUser()`: projekt, kde
	 * presenter dostává přes `injectPrimary()` jinou vrstvu uživatelů (zákazníky webu), by jinak
	 * kontroloval práva zákazníka.
	 */
	/** Nastavení builtinů adt-js-components z `jsComponentsConfig` projektu (přes výchozí JsComponents::DEFAULTS) */
	protected function getJsComponentsConfig(): array
	{
		return $this->_fancyAdmin->getJsComponentsConfig();
	}

	protected function getPortalUser(): SecurityUser
	{
		return $this->_securityUser;
	}

	/**
	 * Stránka s přihlašovacím formulářem; karta přihlášení na ní nekreslí odkaz „přejít na přihlášení“.
	 * Projekt s vlastním přihlášením mimo `Portal:Sign` přepíše.
	 */
	protected function isSignInPage(): bool
	{
		return $this->isLinkCurrent(':Portal:Sign:in');
	}

	/**
	 * Položky rychlé lišty podle nastavení `quickbar`; projekt může přepsat. Prázdné pole = lišta se nevykreslí.
	 *
	 * @return list<QuickbarItem>
	 */
	protected function getQuickbarItems(): array
	{
		$items = $this->_quickbarSettings->getItems();

		// AI jen tam, kde asistent běží a uživatel k němu smí
		return in_array(QuickbarItem::Ai, $items, true) && $this->getQuickbarAiUrl() === null
			? array_values(array_filter($items, fn(QuickbarItem $item) => $item !== QuickbarItem::Ai))
			: $items;
	}

	/**
	 * Topiky, jejichž změny stránka dostává pushem (docs/push.md), např. ['calendar', 'user/5'].
	 * Projekt přepíše; prázdné = stránka nic neodebírá a polluje.
	 *
	 * @return list<string>
	 */
	protected function getPushTopics(): array
	{
		return [];
	}

	/**
	 * Nový odběr pro push.js, když token z načtení stránky vyprší (docs/push.md). Topiky vždy
	 * z getPushTopics() presenteru, nikdy od klienta. Null = odběr nebude, stránka polluje.
	 *
	 * Adresa (refreshUrl) míří na stránku z plného načtení, ne na aktuální po ajaxové navigaci:
	 * ajaxová navigace odběr nemění, spojení dál odebírá topiky té stránky a obnova je zachová.
	 * Když stránka mezitím zmizí (404), push.js přejde na polling.
	 */
	public function handlePushSubscription(): void
	{
		$this->sendJson($this->getPushSubscription());
	}

	/** @return array{url: string, topics: list<string>, token: string}|null */
	private function getPushSubscription(): ?array
	{
		$topics = $this->primaryTemplate && $this->getPortalUser()->isLoggedIn() ? $this->getPushTopics() : [];

		return $topics !== [] ? $this->_push->subscription($topics) : null;
	}

	/**
	 * Signál AiPresenterTrait::handleAiQuickbar(), ze kterého si lišta načte konfiguraci widgetu;
	 * null = AI v liště není. Projekt s AI presenterem jinde než `Ai:default` přepíše.
	 */
	protected function getQuickbarAiUrl(): ?string
	{
		$user = $this->getPortalUser();
		if (
			!$this->_fancyAdmin->isAiEnabled()
			|| ($user->isMultiTenant() && !$user->isAllowedFullDataAclResource())
			|| !$user->isAllowed(new StringResource(lcfirst(explode(':', $this->getName())[0]) . '.ai'))
		) {
			return null;
		}

		try {
			$url = $this->link('Ai:default', ['do' => 'aiQuickbar']);
		} catch (InvalidLinkException) {
			return null;
		}

		return str_starts_with($url, '#') ? null : $url;
	}


	/************************
	 **** FLASH MESSAGES ****
	 ***********************
	 * @param string $message
	 * @param string $type
	 * @return stdClass
	 * @throws Exception
	 */

	public function flashMessage($message, string $type = 'info'): stdClass
	{
		throw new Exception('Use one of flashMessageError / flashMessageWarning / flashMessageSuccess / flashMessageInfo method instead.');
	}

	/**
	 * @param array<string, mixed> $parameters Parametry překladu (např. ['error' => $e]),
	 *   aby se hláška s placeholdery nemusela překládat u volajícího a tady znovu.
	 */
	public function flashMessageError(string $message, ?int $autoCloseDuration = null, array $parameters = []): stdClass
	{
		return $this->flashMessageCommon($message, 'danger', $autoCloseDuration, $parameters);
	}

	public function flashMessageWarning(string $message, ?int $autoCloseDuration = null, array $parameters = []): stdClass
	{
		return $this->flashMessageCommon($message, 'warning', $autoCloseDuration, $parameters);
	}

	// Success zprávy se defaultně samy zavřou; ostatní typy zůstávají, dokud je uživatel nezavře.
	public function flashMessageSuccess(string $message, ?int $autoCloseDuration = BasePresenter::DEFAULT_AUTO_CLOSE_DURATION, array $parameters = []): stdClass
	{
		return $this->flashMessageCommon($message, 'success', $autoCloseDuration, $parameters);
	}

	public function flashMessageInfo(string $message, ?int $autoCloseDuration = null, array $parameters = []): stdClass
	{
		return $this->flashMessageCommon($message, 'info', $autoCloseDuration, $parameters);
	}

	/** @internal */
	private function flashMessageCommon(string $message, string $type, ?int $autoCloseDuration = null, array $parameters = [])
	{
		//$this->redrawControl('flashes');
		// HTML jen z prekladu, parametry a text mimo preklady escapovane - viz FlashMessageHtml
		$flash = parent::flashMessage(FlashMessageHtml::create($this->_translator, $message, $parameters), $type);
		// null = zpráva se automaticky nezavírá (zůstává do zavření uživatelem).
		$flash->closeDuration = $autoCloseDuration;
		return $flash;
	}

	// Odpověď poslaná rovnou (formulář v bočním panelu, redrawSidePanel()) šablonu nevykreslí, a tak ani snippet flashes
	public function sendPayload(): void
	{
		$payload = $this->getPayload();
		if ($this->isAjax() && !$this->snippetMode && !isset($payload->redirect) && !empty($this->getTemplate()->flashes)) {
			$template = $this->getTemplateFactory()->createTemplate($this);
			$template->flashes = $this->getTemplate()->flashes;
			$payload->snippets[$this->getSnippetId('flashes')] ??= $template->renderToString(__DIR__ . '/@flashSource.latte');
		}
		parent::sendPayload();
	}

	public function afterRender(): void
	{
		if (!$this->isControlInvalid()) {
			$this->redrawControl('title');
			$this->redrawControl('body');
			// Rychlá lišta je mimo body, překresluje se jen zvýraznění položek menu v ní. Jen v primárním
			// layoutu: Latte vykreslí snippet i uvnitř {if $primaryTemplate} a stránky bez lišty (přihlášení,
			// obnova hesla) nemají přihlášeného uživatele ani menu - ajax formulář by spadl na 500
			if ($this->primaryTemplate) {
				$this->redrawControl('quickbar');
				$this->redrawControl('quickbarMenu');
				$this->redrawControl('quickbarNav');
				$this->redrawControl('quickbarNavPanels');
			}
			$this->redrawControl('modals');
		} elseif ($this->primaryTemplate && $this->arePersistentNoticesChangedBySignal()) {
			// Ajax, ktery prekresluje jen cast stranky (pretazeny radek gridu, ulozeny bocni panel),
			// muze panel zalozit i zrusit. Prekresli se ale jen pri zmene: nektere castecne odpovedi
			// nejsou stranka - strom gridu vlozi kazdy snippet odpovedi getChildren mezi radky jako
			// polozku stromu, a ta pak rozbije razeni. Prekresluje se az tady, ne v beforeRender():
			// tam by zneplatnil presenter u kazdeho ajaxu a body by se pak neprekreslilo nikdy.
			$this->redrawControl('persistentNotice');
		}

		// AJAX požadavek, který překreslil jen část stránky (grid po smazání řádku, signál
		// komponenty): body se pak nepřekresluje, a tak ani snippet flashes v něm - hláška by se neukázala
		if ($this->isAjax() && !empty($this->getTemplate()->flashes)) {
			$this->redrawControl('flashes');
		}
	}

	/**
	 * Zapamatuje si trvaly panel pred signalem, aby afterRender() poznal, jestli ho signal zmenil.
	 * Panel muze zmenit jen signal (i odeslani formulare a akce gridu jsou signaly) a tady uz
	 * probehl startup() i action*() projektu, takze se getPersistentNotice() vola nad pripravenym
	 * presenterem stejne jako pri vykresleni.
	 */
	public function processSignal(): void
	{
		if ($this->getSignal() !== null && $this->isAjax()) {
			$this->rememberPersistentNoticesBeforeSignal();
		}

		$this->signalCsrfProcessSignal();
	}

	/**
	 * Trvaly panel v layoutu prihlasene casti portalu, viz {@see PersistentNotice}. Vola se
	 * pri kazdem vykresleni, i ajaxovem, a u ajaxoveho signalu jeste pred nim.
	 */
	protected function getPersistentNotice(): ?PersistentNotice
	{
		return null;
	}

	/**
	 * Vsechny trvale panely v poradi, v jakem se maji zobrazit pod sebou. Projekt s vice panely
	 * prepise tuhle metodu, s jednim staci {@see self::getPersistentNotice()}.
	 *
	 * @return list<PersistentNotice>
	 */
	protected function getPersistentNotices(): array
	{
		$notice = $this->getPersistentNotice();

		return $notice ? [$notice] : [];
	}

	private function rememberPersistentNoticesBeforeSignal(): void
	{
		if ($this->primaryTemplate) {
			$this->persistentNoticesBeforeSignal = $this->getPersistentNotices();
		}
	}

	/** Jen prihlasena cast ma layout, ktery panel kresli - jinde se projekt na nic nepta. */
	private function loadRenderedPersistentNotices(): array
	{
		$this->renderedPersistentNotices = $this->primaryTemplate ? $this->getPersistentNotices() : [];

		return $this->renderedPersistentNotices;
	}

	/**
	 * Hodnotove porovnani (text, parametry, odkaz, popisek, ajax). Odkaz na signal nese token
	 * `_sec`, ktery je v ramci relace stejny, takze porovnani nerozbije.
	 */
	private function arePersistentNoticesChangedBySignal(): bool
	{
		return $this->persistentNoticesBeforeSignal !== null
			&& $this->persistentNoticesBeforeSignal != $this->renderedPersistentNotices;
	}

	/**
	 * Formats view template file names.
	 * @return array
	 */
	public function formatTemplateFiles(): array
	{
		$list = parent::formatTemplateFiles();
		$list[] = __DIR__ . '/' . explode(':', $this->getName())[1] . '/' . $this->getView() . '.latte';
		return $list;
	}

	public function formatLayoutTemplateFiles(): array
	{
		$list = parent::formatLayoutTemplateFiles();
		$list[] = __DIR__ . "/@layout.latte";
		return $list;
	}

	/**
	 * Origin pro zdroj v CSP, tedy `schema://host[:port]` - nebo null, kdyz hodnota origin
	 * nedává.
	 *
	 * Zahazuje cestu, dotaz i fragment: v CSP nemají význam a jsou to právě ony, kudy by se
	 * do hlavičky dostal středník nebo mezera a rozbily ji. Jiné schéma než http(s) se
	 * nepřipouští vůbec - `javascript:` ani `data:` jako zdroj nedávají smysl a v hlavičce
	 * nemají co dělat.
	 *
	 * Host se kontroluje proti povoleným znakům, protože `parse_url()` ho nevaliduje:
	 * z `https://ex;ample.com` vrátí host `ex;ample.com`.
	 */
	private static function getCspOrigin(?string $url): ?string
	{
		$parts = parse_url((string) $url);

		if (
			!in_array($parts['scheme'] ?? '', ['http', 'https'], true)
			|| !preg_match('~^[a-z0-9.-]+$~i', $parts['host'] ?? '')
		) {
			return null;
		}

		return $parts['scheme'] . '://' . $parts['host']
			. (isset($parts['port']) ? ':' . $parts['port'] : '');
	}
}
