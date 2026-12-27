<?php

declare(strict_types=1);

use ADT\DoctrineAuthenticator\LoginThrottleStatus;
use ADT\DoctrineAuthenticator\OTP\OnetimeToken;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\FancyAdmin;
use ADT\FancyAdmin\Model\Mailer\Mailer;
use ADT\FancyAdmin\Model\Security\AccountLockedNotifier;
use ADT\FancyAdmin\Model\Security\Authenticator;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestKeycloakManager;
use ADT\FancyAdmin\Tests\Fixtures\TestSso;
use Nette\DI\Container;
use Nette\Security\IIdentity;
use Tester\Assert;

/**
 * E-mail majiteli zamceneho uctu (loginProtection.notifyOnLock, README 33).
 *
 * Udalost vznika v prihlasovacim pozadavku utocnika: na neexistujici ucet se nic neposila
 * a chyba e-mailu pozadavek neshodi - odpoved by jinak prozradila, ze ucet existuje.
 */

require __DIR__ . '/bootstrap.php';


final class LockedAccountAuthenticator implements Authenticator
{
	/** @var array<string, IIdentity> */
	public array $identities = [];

	/** @var list<array{string, ?string}> */
	public array $lookups = [];

	public function findIdentity(string $identifier, ?string $context = null, array $metadata = []): ?IIdentity
	{
		$this->lookups[] = [$identifier, $context];

		return $this->identities[$identifier] ?? null;
	}

	public function authenticate(string $username, ?string $password = null, ?string $context = null, array $metadata = []): IIdentity
	{
		throw new LogicException();
	}

	public function getLoginThrottleStatus(string $username, array $metadata = []): LoginThrottleStatus
	{
		return new LoginThrottleStatus(0, true, null);
	}

	public function unlockAccount(string $username): void
	{
	}

	public function isAccountLocked(string $username): bool
	{
		return true;
	}

	public function clearIdentity(int|string|null $objectId = null, array $metadata = []): void
	{
	}

	public function getActiveSessions(string $objectId): array
	{
		return [];
	}

	public function clearSession(int $sessionId): void
	{
	}

	public function getCurrentSessionId(): ?int
	{
		return null;
	}
}


final class LockedAccountMailer implements Mailer
{
	/** @var list<array{Identity, int, bool}> */
	public array $sent = [];

	public bool $fail = false;

	public function sendAccountCreationEmail(Identity $identity, bool $checkLimit = true): void
	{
	}

	public function sendPasswordRecoveryMail(Identity $identity, int $tokenLifetime, bool $checkLimit = true): void
	{
	}

	public function sendNoAccessMail(Identity $identity): void
	{
	}

	public function setLinkReferenceUrl(?string $url): void
	{
	}

	public function sendTwoFactorCodeMail(Identity $identity, int $tokenLifetimeMinutes, bool $checkLimit = true): void
	{
	}

	public function sendAccountLockedMail(Identity $identity, int $tokenLifetime, bool $checkLimit = true): void
	{
		if ($this->fail) {
			throw new RuntimeException('SMTP nedostupné');
		}

		$this->sent[] = [$identity, $tokenLifetime, $checkLimit];
	}
}


/** Kontejner jen se sluzbami podle typu - bez kompilace getByType() nic nenajde */
final class LockedAccountContainer extends Container
{
	public function __construct(object ...$services)
	{
		parent::__construct();
		foreach ($services as $name => $service) {
			$this->addService($name, $service);
			foreach ([$service::class, ...class_parents($service), ...class_implements($service)] as $type) {
				$this->wiring[$type][0][] = $name;
			}
		}
	}
}

/** @return array{AccountLockedNotifier, LockedAccountAuthenticator, LockedAccountMailer} */
function createNotifier(?TestKeycloakManager $keycloakManager = null): array
{
	$authenticator = new LockedAccountAuthenticator();
	$mailer = new LockedAccountMailer();

	$fancyAdmin = FancyAdminFactory::create(['keycloakEnabled' => $keycloakManager !== null]);
	if ($keycloakManager) {
		$fancyAdmin->setKeycloakManager($keycloakManager);
	}

	$container = new LockedAccountContainer(
		authenticator: $authenticator,
		mailer: $mailer,
		fancyAdmin: $fancyAdmin,
	);

	return [new AccountLockedNotifier($container), $authenticator, $mailer];
}

function lockedIdentity(string $email = 'novak@example.com'): TestIdentity
{
	$identity = new TestIdentity();
	$identity->setEmail($email);
	$identity->setIsActive(true);

	return $identity;
}

function lockedStatus(): LoginThrottleStatus
{
	return new LoginThrottleStatus(0, true, new DateTimeImmutable('+30 minutes'));
}


test('majitel dostane e-mail s odkazem na nove heslo, bez limitu tokenu na IP utocnika', function () {
	[$notifier, $authenticator, $mailer] = createNotifier();
	$authenticator->identities['novak@example.com'] = $identity = lockedIdentity();

	$notifier->notify('novak@example.com', lockedStatus(), 'admin');

	Assert::same([['novak@example.com', 'admin']], $authenticator->lookups);
	Assert::same([[$identity, OnetimeToken::PASSWORD_RECOVERY_VALID_FOR, false]], $mailer->sent);
});


test('neexistujici, neaktivni ani bez e-mailu se nic neposila', function () {
	[$notifier, $authenticator, $mailer] = createNotifier();
	$authenticator->identities['neaktivni@example.com'] = lockedIdentity('neaktivni@example.com')->setIsActive(false);
	$withoutEmail = lockedIdentity();
	$withoutEmail->setEmail(null);
	$authenticator->identities['bez@example.com'] = $withoutEmail;

	foreach (['nikdo@example.com', 'neaktivni@example.com', 'bez@example.com'] as $username) {
		$notifier->notify($username, lockedStatus(), null);
	}

	Assert::same([], $mailer->sent);
});


test('chyba e-mailu prihlasovaci pozadavek neshodi', function () {
	[$notifier, $authenticator, $mailer] = createNotifier();
	$authenticator->identities['novak@example.com'] = lockedIdentity();
	$mailer->fail = true;

	$logDir = sys_get_temp_dir() . '/fancyadmin-tests/' . getmypid() . '/account-locked-notifier';
	@mkdir($logDir, 0777, recursive: true);
	Tester\Helpers::purge($logDir);
	Tracy\Debugger::$logDirectory = $logDir;

	Assert::noError(fn() => $notifier->notify('novak@example.com', lockedStatus(), null));
	Assert::contains('SMTP nedostupné', (string) file_get_contents($logDir . '/exception.log'));
});


test('identite s SSO heslo spravuje Keycloak, odkaz na nove heslo by ucet neodemkl', function () {
	[$notifier, $authenticator, $mailer] = createNotifier(new TestKeycloakManager(hasInstanceForIdentity: true));
	$authenticator->identities['novak@example.com'] = lockedIdentity()->setSso(new TestSso());

	$notifier->notify('novak@example.com', lockedStatus(), null);

	Assert::same([], $mailer->sent);
});


test('identita s SSO vazbou, ktera se prihlasuje heslem, e-mail dostane', function () {
	// Deaktivovana instance nebo zadna role s needsSso - KeycloakManager instanci nevrati
	[$notifier, $authenticator, $mailer] = createNotifier(new TestKeycloakManager(hasInstanceForIdentity: false));
	$authenticator->identities['novak@example.com'] = lockedIdentity()->setSso(new TestSso(isActive: false));

	$notifier->notify('novak@example.com', lockedStatus(), null);

	Assert::count(1, $mailer->sent);
});
