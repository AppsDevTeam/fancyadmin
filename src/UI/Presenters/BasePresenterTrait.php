<?php

namespace ADT\FancyAdmin\UI\Presenters;

use ADT\FancyAdmin\DI\Injects\EntityManagerInject;
use ADT\FancyAdmin\DI\Injects\FancyAdminInject;
use ADT\FancyAdmin\DI\Injects\JsComponentsInject;
use ADT\FancyAdmin\DI\Injects\TranslatorInject;
use ADT\FancyAdmin\Model\Security\Keycloak\KeycloakSessionSection;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use Exception;
use Nette\Application\Attributes\Persistent;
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
		$this->getTemplate()->originalTemplate = __DIR__ . '/@layout.latte';
		$this->getTemplate()->primaryTemplate = $this->primaryTemplate;
		$this->getTemplate()->logoFileName = $this->_fancyAdmin->getLogoPublicPath();
		$this->getTemplate()->faviconFileNamePng = $this->_fancyAdmin->getFaviconFileNamePng();
		$this->getTemplate()->faviconFileNameSvg = $this->_fancyAdmin->getFaviconFileNameSvg();
		$this->getTemplate()->appIconsDir = $this->_fancyAdmin->getAppIconsDir();
		$this->getTemplate()->icon = $this->_fancyAdmin->getLogoMenuPath();
		$this->getTemplate()->loginPageLogoPath = $this->_fancyAdmin->getLoginPageLogoPath();
		$this->getTemplate()->hmr = $this->_fancyAdmin->getHmr();
		$this->getTemplate()->projectName = $this->_fancyAdmin->getProjectName();
		$this->getTemplate()->project = $this->_fancyAdmin->getProject();
		$this->getTemplate()->colors = $this->_fancyAdmin->getColors();
		$this->getTemplate()->persistentNotices = $this->loadRenderedPersistentNotices();
		$this->_jsComponents->setComponents($this->_fancyAdmin->getJsComponentsConfig());
		$this->_jsComponents->setFirebaseLink('setFirebaseTokenLink', $this->getPresenter()->link('setFirebaseToken!', ['firebaseToken' => '__firebaseToken__']));
		$this->_jsComponents->setFirebaseLink('removeFirebaseTokenLink', $this->getPresenter()->link('removeFirebaseToken!', ['firebaseToken' => '__firebaseToken__']));
		$this->_jsComponents->setFirebaseLink('removeAllFirebaseTokensLink', $this->getPresenter()->link('removeAllFirebaseTokens!'));
		$this->_jsComponents->setFirebaseLink('syncFirebaseTokenLink', $this->getPresenter()->link('syncFirebaseToken!', ['firebaseToken' => '__firebaseToken__']));
		$identity = $this->getUser()->isLoggedIn() ? $this->getUser()->getIdentity() : null;
		$this->_jsComponents->setFirebaseKnownTokens(
			$identity !== null && method_exists($identity, 'getFirebaseTokens') ? $identity->getFirebaseTokens() : []
		);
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
			$isKeycloakUserLoggedIn = $this->getUser()->isLoggedIn()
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

	public function afterRender(): void
	{
		if (!$this->isControlInvalid()) {
			$this->redrawControl('title');
			$this->redrawControl('body');
			$this->redrawControl('modals');
		} elseif ($this->primaryTemplate && $this->arePersistentNoticesChangedBySignal()) {
			// Ajax, ktery prekresluje jen cast stranky (pretazeny radek gridu, ulozeny bocni panel),
			// muze panel zalozit i zrusit. Prekresli se ale jen pri zmene: nektere castecne odpovedi
			// nejsou stranka - strom gridu vlozi kazdy snippet odpovedi getChildren mezi radky jako
			// polozku stromu, a ta pak rozbije razeni. Prekresluje se az tady, ne v beforeRender():
			// tam by zneplatnil presenter u kazdeho ajaxu a body by se pak neprekreslilo nikdy.
			$this->redrawControl('persistentNotice');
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

	public function handleSetFirebaseToken(string $firebaseToken): void
	{
		$this->getUser()->getIdentity()
			->addFirebaseToken($firebaseToken);

		$this->em->flush();

		$this->flashMessageSuccess('fcadmin.firebase.notifications.flashes.success');
	}

	public function handleSyncFirebaseToken(string $firebaseToken): void
	{
		$this->getUser()->getIdentity()
			->addFirebaseToken($firebaseToken);

		$this->em->flush();
	}

	public function handleRemoveFirebaseToken(string $firebaseToken): void
	{
		$this->getUser()->getIdentity()
			->removeFirebaseToken($firebaseToken);

		$this->em->flush();

		$this->flashMessageSuccess('fcadmin.firebase.notifications.flashes.disabled');
	}

	public function handleRemoveAllFirebaseTokens(): void
	{
		$this->getUser()->getIdentity()
			->setFirebaseTokens([]);

		$this->em->flush();

		$this->flashMessageSuccess('fcadmin.firebase.notifications.flashes.disabled');
	}
}
