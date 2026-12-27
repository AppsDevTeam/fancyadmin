<?php

declare(strict_types=1);

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\BackgroundQueue\Entity\Enums\ModeEnum;
use ADT\DoctrineAuthenticator\LoginThrottleStatus;
use ADT\DoctrineAuthenticator\OTP\OnetimeToken;
use ADT\DoctrineAuthenticator\OTP\TooManyTokenAttemptsException;
use ADT\FancyAdmin\DI\FancyAdminExtension;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\Mailer\Mailer;
use ADT\FancyAdmin\Model\Mailer\MailerTrait;
use ADT\FancyAdmin\Model\Security\Authenticator;
use ADT\FancyAdmin\Model\Security\AuthenticatorTrait;
use ADT\FancyAdmin\Model\Security\PasswordRecovery;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use Contributte\Translation\LocaleResolver;
use Contributte\Translation\FallbackResolver;
use Contributte\Translation\Translator;
use Nette\Application\LinkGenerator;
use Nette\Application\Routers\Route;
use Nette\Caching\Storages\MemoryStorage;
use Nette\DI\Container;
use Nette\DI\ContainerBuilder;
use Nette\DI\Definitions\Reference;
use Nette\Http\UrlScript;
use Nette\Security\AuthenticationException;
use Nette\Security\IIdentity;
use Tester\Assert;

/**
 * Zapomenuté heslo (README 34): požadavek na existující, neexistující i nepřístupný účet je navenek stejný,
 * rozdíl je až v e-mailu.
 */

require __DIR__ . '/bootstrap.php';


class RecoveryAuthenticator implements Authenticator
{
	/** @var array<string, IIdentity> */
	public array $identities = [];

	/** @var list<string> */
	public array $lookups = [];

	public function findIdentity(string $identifier, ?string $context = null, array $metadata = []): ?IIdentity
	{
		$this->lookups[] = $identifier;

		return $this->identities[$identifier] ?? null;
	}

	public function authenticate(string $username, ?string $password = null, ?string $context = null, array $metadata = []): IIdentity
	{
		throw new LogicException();
	}

	public function getLoginThrottleStatus(string $username, array $metadata = []): LoginThrottleStatus
	{
		throw new LogicException();
	}

	public function unlockAccount(string $username): void
	{
	}

	public function isAccountLocked(string $username): bool
	{
		return false;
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

final class RecoveryAccessAuthenticator extends RecoveryAuthenticator
{
	public bool $allowed = true;

	public function canSignInWithToken(\ADT\DoctrineAuthenticator\OTP\Identity $identity): bool
	{
		return $this->allowed;
	}
}

final class RecoveryMailer implements Mailer
{
	/** @var list<string> */
	public array $sent = [];

	/** @var list<array{?string, ?string, string}> */
	public array $circumstances = [];

	public ?Throwable $failure = null;
	public ?Translator $translator = null;
	private ?string $referenceUrl = null;

	public function sendPasswordRecoveryMail(Identity $identity, int $tokenLifetime, bool $checkLimit = true): void
	{
		if ($this->failure) {
			throw $this->failure;
		}
		$this->sent[] = "recovery:{$identity->getEmail()}:$tokenLifetime:" . var_export($checkLimit, true);
		$this->circumstances[] = [$this->referenceUrl, $_SERVER['REMOTE_ADDR'] ?? null, $this->translator?->getLocale() ?? ''];
	}

	public function sendNoAccessMail(Identity $identity): void
	{
		$this->sent[] = "noAccess:{$identity->getEmail()}";
	}

	public function setLinkReferenceUrl(?string $url): void
	{
		$this->referenceUrl = $url;
	}

	public function getReferenceUrl(): ?string
	{
		return $this->referenceUrl;
	}

	public function sendAccountCreationEmail(Identity $identity, bool $checkLimit = true): void
	{
	}

	public function sendTwoFactorCodeMail(Identity $identity, int $tokenLifetimeMinutes, bool $checkLimit = true): void
	{
	}

	public function sendAccountLockedMail(Identity $identity, int $tokenLifetime, bool $checkLimit = true): void
	{
	}
}

final class RecoveryQueue extends BackgroundQueue
{
	/** @var list<array{string, ?array}> */
	public array $published = [];

	/** @noinspection PhpMissingParentConstructorInspection */
	public function __construct()
	{
	}

	public function publish(string $callbackName, ?array $parameters = null, ?string $serialGroup = null, ?string $identifier = null, ModeEnum $mode = ModeEnum::NORMAL, ?int $postponeBy = null, ?int $priority = null, ?int $coalesceThreshold = null): void
	{
		$this->published[] = [$callbackName, $parameters];
	}
}

/** Kontejner jen se službami podle typu - bez kompilace getByType() nic nenajde */
final class RecoveryContainer extends Container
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

final class RecoverySetup
{
	public RecoveryMailer $mailer;
	public RecoveryQueue $queue;
	public Translator $translator;
	public PasswordRecovery $recovery;

	public function __construct(public RecoveryAuthenticator $authenticator = new RecoveryAccessAuthenticator(), bool $queued = false)
	{
		$this->translator = new Translator(new LocaleResolver(new Container()), new FallbackResolver(), 'cs');
		$this->translator->setLocale('cs');
		$this->mailer = new RecoveryMailer();
		$this->mailer->translator = $this->translator;
		$this->queue = new RecoveryQueue();
		$this->authenticator->identities['novak@example.com'] = new TestIdentity()->setEmail('novak@example.com');
		$this->recovery = new PasswordRecovery(new RecoveryContainer(
			authenticator: $this->authenticator,
			mailer: $this->mailer,
			queue: $this->queue,
			translator: $this->translator,
			fancyAdmin: FancyAdminFactory::create(),
		), new MemoryStorage(), $queued);
	}

	public function request(string $email, string $ipAddress = '192.0.2.1'): void
	{
		$this->recovery->request($email, $ipAddress, 'https://admin.example.com/');
	}
}

const RECOVERY_MAIL = 'recovery:novak@example.com:' . OnetimeToken::PASSWORD_RECOVERY_VALID_FOR . ':true';


test('s frontou se účet v požadavku vůbec nehledá, úloha je pro každý e-mail stejná', function () {
	$setup = new RecoverySetup(queued: true);
	$setup->request('novak@example.com');
	$setup->request('nikdo@example.com');

	Assert::same([], $setup->authenticator->lookups);
	Assert::same([], $setup->mailer->sent);
	Assert::same([PasswordRecovery::QUEUE_CALLBACK, PasswordRecovery::QUEUE_CALLBACK], array_column($setup->queue->published, 0));
	Assert::same([
		'email' => 'nikdo@example.com',
		'ipAddress' => '192.0.2.1',
		'referenceUrl' => 'https://admin.example.com/',
		'locale' => 'cs',
		'signInUrl' => null,
	], $setup->queue->published[1][1]);
});


test('konzumer pošle e-mail s adresou, IP a jazykem požadavku a pak je vrátí', function () {
	$setup = new RecoverySetup(queued: true);
	unset($_SERVER['REMOTE_ADDR']);
	$setup->recovery->process('novak@example.com', '192.0.2.1', 'https://admin.example.com/', 'sk');

	Assert::same([RECOVERY_MAIL], $setup->mailer->sent);
	Assert::same([['https://admin.example.com/', '192.0.2.1', 'sk']], $setup->mailer->circumstances);
	Assert::null($setup->mailer->getReferenceUrl());
	Assert::false(isset($_SERVER['REMOTE_ADDR']));
	Assert::same('cs', $setup->translator->getLocale());
});


test('chyba e-mailu v konzumeru projde ven, fronta úlohu zopakuje', function () {
	$setup = new RecoverySetup(queued: true);
	$setup->mailer->failure = new RuntimeException('SMTP nedostupné');

	Assert::exception(fn() => $setup->recovery->process('novak@example.com', '192.0.2.1', 'https://admin.example.com/', 'sk'), RuntimeException::class, 'SMTP nedostupné');
	Assert::same('cs', $setup->translator->getLocale());
	Assert::null($setup->mailer->getReferenceUrl());
});


test('bez fronty se e-mail pošle hned a jeho chyba požadavek neshodí', function () {
	$setup = new RecoverySetup();
	$setup->request('novak@example.com');
	$setup->request('nikdo@example.com');
	Assert::same([RECOVERY_MAIL], $setup->mailer->sent);

	Tracy\Debugger::setLogger(new class implements Tracy\ILogger {
		public function log(mixed $value, string $level = self::INFO): void
		{
		}
	});
	foreach ([new RuntimeException('SMTP nedostupné'), new TooManyTokenAttemptsException()] as $failure) {
		$setup->mailer->failure = $failure;
		Assert::noError(fn() => $setup->request('novak@example.com'));
	}
});


test('účet bez přístupu dostane vysvětlení místo odkazu', function () {
	$authenticator = new RecoveryAccessAuthenticator();
	$authenticator->allowed = false;
	$setup = new RecoverySetup($authenticator);
	$setup->request('novak@example.com');

	Assert::same(['noAccess:novak@example.com'], $setup->mailer->sent);
});


test('autentizátor bez AuthenticatorTrait posílá odkaz vždy', function () {
	$setup = new RecoverySetup(new RecoveryAuthenticator());
	$setup->request('novak@example.com');

	Assert::same([RECOVERY_MAIL], $setup->mailer->sent);
});


test('limit na e-mail nerozlišuje velikost písmen a platí i pro neexistující účet', function () {
	$setup = new RecoverySetup(queued: true);
	for ($i = 0; $i < PasswordRecovery::MAX_REQUESTS_PER_EMAIL; $i++) {
		$setup->request('nikdo@example.com', "192.0.2.$i");
	}
	$setup->request('Nikdo@Example.com', '192.0.2.99');
	Assert::count(PasswordRecovery::MAX_REQUESTS_PER_EMAIL, $setup->queue->published);

	$setup->request('novak@example.com', '192.0.2.99');
	Assert::count(PasswordRecovery::MAX_REQUESTS_PER_EMAIL + 1, $setup->queue->published);
});


test('limit na IP zastaví vymyšlené adresy, jiná IP pokračuje', function () {
	$setup = new RecoverySetup(queued: true);
	for ($i = 0; $i < PasswordRecovery::MAX_REQUESTS_PER_IP + 5; $i++) {
		$setup->request("nikdo$i@example.com");
	}
	Assert::count(PasswordRecovery::MAX_REQUESTS_PER_IP, $setup->queue->published);

	$setup->request('novak@example.com', '192.0.2.2');
	Assert::count(PasswordRecovery::MAX_REQUESTS_PER_IP + 1, $setup->queue->published);
});


test('canSignInWithToken rozhoduje aktivitou a validateIdentity() projektu', function () {
	$authenticator = new class {
		use AuthenticatorTrait;

		public bool $active = true;
		public bool $valid = true;

		protected function isIdentityActive(object $identity): bool
		{
			return $this->active;
		}

		protected function validateIdentity(\ADT\DoctrineAuthenticator\OTP\Identity $identity, ?string $context = null, array $metadata = []): void
		{
			if (!$this->valid) {
				throw new AuthenticationException();
			}
		}
	};
	$identity = new TestIdentity();

	Assert::true($authenticator->canSignInWithToken($identity));
	$authenticator->valid = false;
	Assert::false($authenticator->canSignInWithToken($identity));
	$authenticator->valid = true;
	$authenticator->active = false;
	Assert::false($authenticator->canSignInWithToken($identity));
});


test('MailerTrait skládá odkazy z adresy požadavku a umí se vrátit', function () {
	$mailer = new class (new LinkGenerator(new Route('//admin.example.com/<presenter>/<action>'), new UrlScript('http://localhost/'))) {
		use MailerTrait;

		/** @noinspection PhpMissingParentConstructorInspection */
		public function __construct(LinkGenerator $linkGenerator)
		{
			$this->linkGenerator = $linkGenerator;
		}
	};

	$mailer->setLinkReferenceUrl('https://admin.example.com/');
	Assert::same('https://admin.example.com/sign/new-password', $mailer->link('Sign:newPassword'));
	$mailer->setLinkReferenceUrl(null);
	Assert::same('http://admin.example.com/sign/new-password', $mailer->link('Sign:newPassword'));
});


function registerRecoveryQueue(ContainerBuilder $builder, ?bool $mailQueue = null): void
{
	$extension = new FancyAdminExtension();
	$extension->setCompiler(new Nette\DI\Compiler(), 'fancyadmin');
	$config = new ReflectionProperty($extension, 'config');
	$config->setValue($extension, (object) ['mailQueue' => $mailQueue]);
	$builder->addDefinition('fancyadmin.passwordRecovery')->setFactory(PasswordRecovery::class);
	new ReflectionMethod($extension, 'registerPasswordRecoveryQueue')->invoke($extension, $builder);
}

function recoveryQueueBuilder(): ContainerBuilder
{
	$builder = new ContainerBuilder();
	$builder->addDefinition('queue')->setType(BackgroundQueue::class)
		->setFactory(BackgroundQueue::class, ['config' => ['callbacks' => [Mailer::QUEUE_CALLBACK => ['callback' => 'project']]]]);

	return $builder;
}

test('rozšíření zaregistruje callback i projektu s vlastním sendEmail', function () {
	$builder = recoveryQueueBuilder();
	registerRecoveryQueue($builder);

	$callbacks = $builder->getDefinition('queue')->getFactory()->arguments['config']['callbacks'];
	Assert::same(['callback' => 'project'], $callbacks[Mailer::QUEUE_CALLBACK]);
	Assert::equal([new Reference('fancyadmin.passwordRecovery'), 'process'], $callbacks[PasswordRecovery::QUEUE_CALLBACK]['callback']);
	Assert::true($callbacks[PasswordRecovery::QUEUE_CALLBACK]['clearParametersOnFinish']);
	Assert::same(['queued' => true], $builder->getDefinition('fancyadmin.passwordRecovery')->getFactory()->arguments);
});


test('bez fronty nebo s mailQueue: false se odesílá v požadavku', function () {
	foreach ([[new ContainerBuilder(), null], [recoveryQueueBuilder(), false]] as [$builder, $mailQueue]) {
		registerRecoveryQueue($builder, $mailQueue);
		Assert::same([], $builder->getDefinition('fancyadmin.passwordRecovery')->getFactory()->arguments);
	}
});
