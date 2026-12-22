<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Security;

use ADT\DoctrineAuthenticator\LoginThrottleStatus;
use ADT\DoctrineAuthenticator\OTP\OnetimeToken;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\FancyAdmin;
use ADT\FancyAdmin\Model\Mailer\Mailer;
use Nette\DI\Container;
use Throwable;
use Tracy\Debugger;
use Tracy\ILogger;

/**
 * E-mail majiteli účtu, který brzda přihlašování zamkla (fancyadmin: loginProtection: notifyOnLock,
 * README 30). Navěšuje se na DoctrineAuthenticator::$onAccountLocked.
 *
 * Autentizátor a mailer se berou z kontejneru až při události: posluchač je v setupu autentizátoru
 * a mailer na autentizátoru závisí (TemplateFactory -> Nette\Security\User) - přímá závislost by byla kruhová.
 */
final readonly class AccountLockedNotifier
{
	public function __construct(
		private Container $container,
	) {
	}

	public function notify(string $username, LoginThrottleStatus $status, ?string $context = null): void
	{
		// Událost vzniká uvnitř přihlašovacího požadavku útočníka: chyba e-mailu ho nesmí
		// shodit a odpověď se nesmí lišit podle toho, jestli účet existuje
		try {
			$identity = $this->container->getByType(Authenticator::class)->findIdentity($username, $context);
			if (!$identity instanceof Identity || !$identity->getEmail() || !$identity->getIsActive()) {
				return;
			}

			// Heslo identity s SSO spravuje Keycloak, odkaz na nové heslo v portálu by nic neodemkl. Samotná vazba
			// na SSO nestačí - s deaktivovanou instancí nebo bez role s needsSso se identita přihlašuje heslem
			$fancyAdmin = $this->container->getByType(FancyAdmin::class);
			if ($fancyAdmin->isKeycloakEnabled() && $fancyAdmin->getKeycloakManager()?->getInstanceForIdentity($identity) !== null) {
				return;
			}

			// Bez limitu tokenů: ten se počítá podle IP požadavku, a to je tady adresa útočníka
			$this->container->getByType(Mailer::class)
				->sendAccountLockedMail($identity, OnetimeToken::PASSWORD_RECOVERY_VALID_FOR, checkLimit: false);
		} catch (Throwable $e) {
			Debugger::log($e, ILogger::EXCEPTION);
		}
	}
}
