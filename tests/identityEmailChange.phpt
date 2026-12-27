<?php

declare(strict_types=1);

use ADT\DoctrineAuthenticator\OTP\OnetimeToken;
use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Model\Audit\AdminActionAudit;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\Entities\Profile;
use ADT\FancyAdmin\Model\FancyAdmin;
use ADT\FancyAdmin\Model\Mailer\Mailer;
use ADT\FancyAdmin\Model\Security\Keycloak\Keycloak;
use ADT\FancyAdmin\Model\Security\Keycloak\KeycloakManager;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestAdminActionAudit;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentityQueryFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use ADT\FancyAdmin\UI\Components\Forms\Identity\IdentityFormTrait;
use ADT\FancyAdmin\UI\Components\Forms\Profile\ProfileFormTrait;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\SchemaTool;
use Nette\Application\UI\Presenter;
use Nette\Application\UI\Template;
use Nette\Forms\Container;
use Tester\Assert;

/**
 * Změna e-mailu existující identity (SEC-003): smí jen superadmin ve formuláři identity v Backoffice,
 * typicky oprava překlepu. Správce účtu by změnou e-mailu a obnovou hesla převzal cizí účet.
 *
 * FANCYADMIN_TEST_PGSQL=pdo-pgsql://... pusti test proti PostgreSQL.
 */

require __DIR__ . '/bootstrap.php';


final class EmailRecordingMailer implements Mailer
{
	/** @var list<string|null> adresy, na které odešel e-mail na nastavení hesla */
	public array $passwordRecoveryEmails = [];

	public function sendAccountCreationEmail(Identity $identity, bool $checkLimit = true): void
	{
	}

	public function sendPasswordRecoveryMail(Identity $identity, int $tokenLifetime, bool $checkLimit = true): void
	{
		$this->passwordRecoveryEmails[] = $identity->getEmail();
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
	}
}


final class EmailFlashPresenter extends Presenter
{
	/** @var list<string> */
	public array $successMessages = [];

	public function flashMessageSuccess(string $message, ?int $autoCloseDuration = null, array $parameters = []): stdClass
	{
		$this->successMessages[] = $message;

		return new stdClass();
	}
}


/** Odeslaný formulář bez presenteru */
final class EmailSubmittedForm extends ADT\Forms\Form
{
	public function __construct(private readonly array $data)
	{
		parent::__construct();
	}

	public function isAnchored(): bool
	{
		return true;
	}

	protected function receiveHttpData(): ?array
	{
		return $this->data;
	}
}


/** Společné pro formulář identity (Backoffice) i profilu (účet) */
trait EmailFormHostTrait
{
	public readonly EmailFlashPresenter $presenter;
	public ?EmailSubmittedForm $form = null;

	/** @param list<Identity> $identities identity v databázi */
	public function __construct(
		private readonly Identity|Profile $entity,
		bool $isAdmin,
		array $identities,
		Mailer $mailer,
		?EntityManager $em = null,
		?FancyAdmin $fancyAdmin = null,
		?AdminActionAudit $audit = null,
	) {
		$this->_securityUser = new TestSecurityUser(isAdmin: $isAdmin, identity: new TestIdentity()->setId(1));
		$this->_identityQueryFactory = new TestIdentityQueryFactory($identities);
		$this->_mailer = $mailer;
		$this->_fancyAdmin = $fancyAdmin ?? FancyAdminFactory::create();
		$this->_adminActionAudit = $audit ?? TestAdminActionAudit::create(enabled: false);
		if ($em) {
			$this->_em = $em;
		}
		$this->presenter = new EmailFlashPresenter();
	}

	protected function getEntity(): Identity|Profile|null
	{
		return $this->entity;
	}

	public function getTemplate(): Template
	{
		throw new LogicException('Nepouziva se.');
	}

	public function getPresenter(): ?Presenter
	{
		return $this->presenter;
	}

	protected function addProfileFields(ADT\Forms\Form|Container $form, ?Profile $profile, array $roles): void
	{
	}

	protected function addIdentityFields(ADT\Forms\Form|Container $form, ?Identity $identity, array $roles): void
	{
	}

	/** @return list<string> chyby formuláře a pole e-mail po validateForm() */
	public function validate(string $email): array
	{
		$isProfile = $this->entity instanceof Profile;
		$form = $this->form = new EmailSubmittedForm($isProfile ? ['identity' => ['email' => $email]] : ['email' => $email]);
		$emailContainer = $isProfile ? $form->addContainer('identity') : $form;
		$emailContainer->addText('email');
		$this->addRoles($form, [], required: false);
		$this->validateForm($form);

		return [...$form->getOwnErrors(), ...$emailContainer['email']->getErrors()];
	}

	/** Je pole e-mail tak, jak ho formulář vykreslí při úpravě, jen pro čtení? */
	public function isEmailReadonly(): bool
	{
		$identity = $this->entity instanceof Profile ? $this->entity->getIdentity() : $this->entity;
		$form = new EmailSubmittedForm(['email' => $identity->getEmail()]);
		$this->addBasicIdentityFields($form, isEdit: true, isProfile: $this->entity instanceof Profile, editedIdentity: $identity);

		return (bool) ($form['email']->getControlPrototype()->readonly ?? false);
	}
}

final class EmailIdentityFormHost
{
	use IdentityFormTrait;
	use EmailFormHostTrait;
}

final class EmailProfileFormHost
{
	use ProfileFormTrait;
	use EmailFormHostTrait;
}


function emailEntityManager(): EntityManager
{
	$dsn = getenv('FANCYADMIN_TEST_PGSQL');
	$config = new Configuration();
	$config->setMetadataDriverImpl(new AttributeDriver([]));
	$config->setProxyDir(sys_get_temp_dir());
	$config->setProxyNamespace('ADT\FancyAdmin\Tests\Proxies');
	$config->enableNativeLazyObjects(true);
	$params = $dsn ? new DsnParser()->parse($dsn) : ['driver' => 'pdo_sqlite', 'memory' => true];

	$em = new EntityManager(new Doctrine\ORM\EntityManager(DriverManager::getConnection($params, $config), $config));
	$schemaTool = new SchemaTool($em);
	$metadata = [$em->getClassMetadata(OnetimeToken::class)];
	$schemaTool->dropSchema($metadata);
	$schemaTool->createSchema($metadata);

	return $em;
}

function emailToken(EntityManager $em, Identity $owner, ?DateTimeImmutable $usedAt = null): OnetimeToken
{
	$token = new OnetimeToken()
		->setType('login')
		->setToken(bin2hex(random_bytes(8)))
		->setObjectClass($owner::class)
		->setObjectId($owner->getId())
		->setValidUntil(new DateTimeImmutable('+72 hours'))
		->setUsedAt($usedAt);
	$em->persist($token);
	$em->flush();

	return $token;
}

function emailTokenValid(EntityManager $em, OnetimeToken $token): bool
{
	// UPDATE z DQL jde mimo UnitOfWork, entita v paměti drží původní hodnotu
	$validUntil = $em->createQueryBuilder()
		->select('ot.validUntil')
		->from(OnetimeToken::class, 'ot')
		->where('ot.id = :id')
		->setParameter('id', $token->getId())
		->getQuery()
		->getSingleScalarResult();

	return new DateTimeImmutable((string) $validUntil) > new DateTimeImmutable();
}

/** Keycloak, ve kterém se přihlašují dané identity */
function emailKeycloakFancyAdmin(Identity ...$ssoIdentities): FancyAdmin
{
	$fancyAdmin = FancyAdminFactory::create(['keycloakEnabled' => true]);
	$fancyAdmin->setKeycloakManager(new class ($ssoIdentities) extends KeycloakManager {
		/** @param list<Identity> $ssoIdentities */
		public function __construct(private readonly array $ssoIdentities)
		{
		}

		public function getInstanceForIdentity(Identity $identity, bool $activeOnly = true): ?Keycloak
		{
			return in_array($identity, $this->ssoIdentities, true)
				? new ReflectionClass(Keycloak::class)->newInstanceWithoutConstructor()
				: null;
		}
	});

	return $fancyAdmin;
}

function emailIdentity(int $id, string $email): TestIdentity
{
	return new TestIdentity()->setId($id)->setEmail($email)->setContext('admin');
}


test('superadmin zmeni e-mail: ulozi se, jde do auditu, stare tokeny prestanou platit a odkaz na heslo jde na novou adresu', function () {
	$em = emailEntityManager();
	$identity = emailIdentity(42, 'jan@exmaple.com');
	$other = emailIdentity(43, 'eva@example.com');
	$pending = emailToken($em, $identity);
	$used = emailToken($em, $identity, usedAt: new DateTimeImmutable('-1 hour'));
	$foreign = emailToken($em, $other);
	$mailer = new EmailRecordingMailer();
	$host = new EmailIdentityFormHost($identity, true, [$identity, $other], $mailer, $em, audit: TestAdminActionAudit::create(admin: new TestIdentity()->setId(1)));

	Assert::false($host->isEmailReadonly());
	Assert::same([], $host->validate('jan@example.com'));

	$inserts = TestAdminActionAudit::inserts(function () use ($host, $identity) {
		$identity->setEmail($host->form['email']->getValue());
		$host->processUserForm($identity);
	});

	Assert::same('jan@example.com', $identity->getEmail());
	Assert::false(emailTokenValid($em, $pending));
	Assert::true(emailTokenValid($em, $used));
	Assert::true(emailTokenValid($em, $foreign));
	Assert::same(['jan@example.com'], $mailer->passwordRecoveryEmails);

	Assert::count(2, $inserts);
	Assert::same('email_change', $inserts[0]['data']['action']);
	Assert::same('1', $inserts[0]['data']['createdById']);
	Assert::same(
		['targetId' => '42', 'targetLabel' => 'jan@example.com', 'targetEmail' => 'jan@example.com', 'previousEmail' => 'jan@exmaple.com'],
		$inserts[0]['data']['payload'],
	);
	Assert::same('password_reset', $inserts[1]['data']['action']);
});


test('ulozeni superadminem beze zmeny e-mailu tokeny ani audit neresi', function () {
	$em = emailEntityManager();
	$identity = emailIdentity(42, 'jan@example.com')->setRawPassword('hash');
	$pending = emailToken($em, $identity);
	$mailer = new EmailRecordingMailer();
	$host = new EmailIdentityFormHost($identity, true, [$identity], $mailer, $em, audit: TestAdminActionAudit::create(admin: new TestIdentity()->setId(1)));

	Assert::same([], $host->validate('jan@example.com'));
	$inserts = TestAdminActionAudit::inserts(fn() => $host->processUserForm($identity));

	Assert::true(emailTokenValid($em, $pending));
	Assert::same([], $inserts);
	Assert::same([], $mailer->passwordRecoveryEmails);
});


test('superadmin nezmeni e-mail na adresu jine identity ve stejnem kontextu', function () {
	$identity = emailIdentity(42, 'jan@exmaple.com');
	$other = emailIdentity(43, 'eva@example.com');
	$host = new EmailIdentityFormHost($identity, true, [$identity, $other], new EmailRecordingMailer());

	Assert::same(['fcadmin.forms.user.errors.emailTaken'], $host->validate('eva@example.com'));
});


test('identita v jinem kontextu zmene e-mailu nebrani', function () {
	$identity = emailIdentity(42, 'jan@exmaple.com');
	$other = emailIdentity(43, 'jan@example.com')->setContext('cashdesk');
	$host = new EmailIdentityFormHost($identity, true, [$identity, $other], new EmailRecordingMailer());

	Assert::same([], $host->validate('jan@example.com'));
});


test('ne-superadmin e-mail ve formulari identity nezmeni', function () {
	$identity = emailIdentity(42, 'jan@exmaple.com');
	$host = new EmailIdentityFormHost($identity, false, [$identity], new EmailRecordingMailer());

	Assert::true($host->isEmailReadonly());
	Assert::same(['fcadmin.forms.user.errors.emailChange'], $host->validate('jan@example.com'));
});


test('ve formulari profilu e-mail nezmeni ani superadmin', function () {
	$identity = emailIdentity(42, 'jan@exmaple.com');
	$profile = new ADT\FancyAdmin\Tests\Fixtures\TestProfile($identity, new ADT\FancyAdmin\Tests\Fixtures\TestAccount()->setId(12));

	foreach ([true, false] as $isAdmin) {
		$host = new EmailProfileFormHost($profile, $isAdmin, [$identity], new EmailRecordingMailer());
		Assert::same(['fcadmin.forms.user.errors.emailChange'], $host->validate('jan@example.com'));
	}
});


test('identite prihlasovane pres SSO superadmin e-mail nezmeni', function () {
	$identity = emailIdentity(42, 'jan@exmaple.com');
	$host = new EmailIdentityFormHost($identity, true, [$identity], new EmailRecordingMailer(), fancyAdmin: emailKeycloakFancyAdmin($identity));

	Assert::true($host->isEmailReadonly());
	Assert::same(['fcadmin.forms.user.errors.emailChangeSso'], $host->validate('jan@example.com'));
});
