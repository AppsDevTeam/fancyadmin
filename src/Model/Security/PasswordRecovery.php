<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Security;

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\DoctrineAuthenticator\OTP\OnetimeToken;
use ADT\DoctrineAuthenticator\OTP\TooManyTokenAttemptsException;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\FancyAdmin;
use ADT\FancyAdmin\Model\Mailer\Mailer;
use Contributte\Translation\Translator;
use Nette\Caching\Cache;
use Nette\Caching\Storage;
use Nette\DI\Container;
use Throwable;
use Tracy\Debugger;
use Tracy\ILogger;

/**
 * Zapomenuté heslo (README 34). Požadavek se od jiného nesmí lišit podle toho, jestli účet existuje, ani
 * dobou odpovědi (ASVS 6.3.8) - s frontou se proto jen zařadí a účet se hledá až v konzumeru.
 *
 * Služby se berou z kontejneru až při zpracování: callback drží fronta a mailer frontu, přímá závislost
 * by byla kruhová.
 */
final readonly class PasswordRecovery
{
	public const string QUEUE_CALLBACK = 'sendPasswordRecovery';

	public const int MAX_REQUESTS_PER_IP = 20;
	public const int MAX_REQUESTS_PER_EMAIL = 5;
	private const string LIMIT_WINDOW = '15 minutes';

	public function __construct(
		private Container $container,
		private Storage $storage,
		private bool $queued = false,
	) {
	}

	/**
	 * @param string $referenceUrl adresa požadavku - konzumer nezná doménu ani schéma pro odkaz v e-mailu
	 * @param string|null $signInUrl kam se vrátit z obnovy hesla v Keycloaku
	 */
	public function request(string $email, ?string $ipAddress, string $referenceUrl, ?string $signInUrl = null): void
	{
		if (!$this->isWithinLimit($email, $ipAddress)) {
			return;
		}

		if ($this->queued) {
			$this->container->getByType(BackgroundQueue::class)->publish(self::QUEUE_CALLBACK, [
				'email' => $email,
				'ipAddress' => $ipAddress,
				'referenceUrl' => $referenceUrl,
				'locale' => $this->container->getByType(Translator::class)->getLocale(),
				'signInUrl' => $signInUrl,
			]);
			return;
		}

		// Chyba e-mailu vzniká jen u existujícího účtu, v odpovědi by ho prozradila
		try {
			$this->send($email, $signInUrl);
		} catch (Throwable $e) {
			Debugger::log($e, ILogger::EXCEPTION);
		}
	}

	/** Callback fronty: odešle e-mail v jazyce, s doménou a s limitem tokenů původního požadavku. */
	public function process(string $email, ?string $ipAddress, string $referenceUrl, ?string $locale = null, ?string $signInUrl = null): void
	{
		$translator = $this->container->getByType(Translator::class);
		$mailer = $this->container->getByType(Mailer::class);
		$originalLocale = $translator->getLocale();
		$originalAddress = $_SERVER['REMOTE_ADDR'] ?? null;

		try {
			if ($locale !== null) {
				$translator->setLocale($locale);
			}
			$mailer->setLinkReferenceUrl($referenceUrl);
			// OnetimeTokenService čte adresu odtud - počítá podle ní limit a ukládá ji k tokenu
			$_SERVER['REMOTE_ADDR'] = $ipAddress;

			$this->send($email, $signInUrl);
		} finally {
			$translator->setLocale($originalLocale);
			$mailer->setLinkReferenceUrl(null);
			$_SERVER['REMOTE_ADDR'] = $originalAddress;
		}
	}

	private function send(string $email, ?string $signInUrl): void
	{
		$fancyAdmin = $this->container->getByType(FancyAdmin::class);
		$authenticator = $this->container->getByType(Authenticator::class);

		$identity = $authenticator->findIdentity($email, $fancyAdmin->getContext());
		if (!$identity instanceof Identity) {
			return;
		}

		// Heslo identity s SSO spravuje Keycloak. Deaktivovaná instance vrátí null a uživatel dostane
		// lokální e-mail jako každý jiný.
		if ($fancyAdmin->isKeycloakEnabled() && $identity->getSso() !== null) {
			$keycloak = $fancyAdmin->getKeycloakManager()?->getInstanceForIdentity($identity);
			if ($keycloak !== null) {
				$keycloak->sendPasswordResetEmail($identity, $signInUrl);
				return;
			}
		}

		$mailer = $this->container->getByType(Mailer::class);

		// Odkaz by účtu bez přístupu skončil hláškou o neplatném odkazu. Autentizátor bez AuthenticatorTrait
		// metodu nemá, dostane odkaz vždy.
		if (method_exists($authenticator, 'canSignInWithToken') && !$authenticator->canSignInWithToken($identity)) {
			$mailer->sendNoAccessMail($identity);
			return;
		}

		try {
			$mailer->sendPasswordRecoveryMail($identity, OnetimeToken::PASSWORD_RECOVERY_VALID_FOR);
		} catch (TooManyTokenAttemptsException) {
			// Limit tokenů se týká jen existujících účtů, navenek se proto nesmí projevit
		}
	}

	/** Počítá i neexistující účty, limit tak nic neprozradí a frontu nejde zaplnit vymyšlenými adresami. */
	private function isWithinLimit(string $email, ?string $ipAddress): bool
	{
		$limits = ['email:' . mb_strtolower($email) => self::MAX_REQUESTS_PER_EMAIL];
		if ($ipAddress !== null) {
			$limits['ip:' . $ipAddress] = self::MAX_REQUESTS_PER_IP;
		}

		$cache = new Cache($this->storage, 'fancyadmin.passwordRecovery');
		$since = strtotime('-' . self::LIMIT_WINDOW);
		$requests = [];
		foreach ($limits as $key => $limit) {
			$requests[$key] = array_values(array_filter($cache->load($key) ?? [], static fn(int $time): bool => $time > $since));
			if (count($requests[$key]) >= $limit) {
				return false;
			}
		}
		foreach ($requests as $key => $times) {
			$cache->save($key, [...$times, time()], [Cache::Expire => self::LIMIT_WINDOW]);
		}

		return true;
	}
}
