<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Audit\AdminActionAudit;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\Entities\Profile;
use ADT\FancyAdmin\Model\FancyAdmin;
use ADT\FancyAdmin\Model\Mailer\Mailer;
use ADT\FancyAdmin\Model\Security\Keycloak\Keycloak;
use ADT\FancyAdmin\Model\Security\Keycloak\KeycloakManager;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestAdminActionAudit;
use ADT\FancyAdmin\Tests\Fixtures\TestEntityManager;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentityQueryFactory;
use ADT\FancyAdmin\UI\Components\Forms\IdentityProfileFormTrait;
use Nette\Application\UI\Presenter;
use Nette\Application\UI\Template;
use Nette\Forms\Container;
use Tester\Assert;

/**
 * Uložení identity/profilu v administraci - kdy odejde e-mail na nastavení hesla.
 *
 * SSO uživatel heslo nemá nikdy, e-mail proto dostat nesmí - jinak by mu chodil po každé
 * úpravě. Jakmile se mu ale SSO vypne, bez e-mailu by se do aplikace nedostal.
 */

require __DIR__ . '/bootstrap.php';


final class RecordingMailer implements Mailer
{
	/** @var list<Identity> */
	public array $passwordRecoveryMails = [];

	/** @var list<bool> checkLimit jednotlivých volání sendPasswordRecoveryMail */
	public array $passwordRecoveryCheckLimits = [];

	public function sendAccountCreationEmail(Identity $identity, bool $checkLimit = true): void
	{
	}

	public function sendPasswordRecoveryMail(Identity $identity, int $tokenLifetime, bool $checkLimit = true): void
	{
		$this->passwordRecoveryMails[] = $identity;
		$this->passwordRecoveryCheckLimits[] = $checkLimit;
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


/** Zachytí flash zprávy, které komponenta presenteru předá. */
final class FlashRecordingPresenter extends Presenter
{
	/** @var list<array{message: string, parameters: array}> */
	public array $successMessages = [];

	public function flashMessageSuccess(string $message, ?int $autoCloseDuration = null, array $parameters = []): stdClass
	{
		$this->successMessages[] = ['message' => $message, 'parameters' => $parameters];

		return new stdClass();
	}
}


class IdentityProfileFormHost
{
	use IdentityProfileFormTrait;

	public readonly FlashRecordingPresenter $presenter;

	public function __construct(TestEntityManager $em, Mailer $mailer, FancyAdmin $fancyAdmin, ?AdminActionAudit $audit = null)
	{
		$this->_em = $em;
		$this->_mailer = $mailer;
		$this->_fancyAdmin = $fancyAdmin;
		$this->_adminActionAudit = $audit ?? TestAdminActionAudit::create(enabled: false);
		$this->presenter = new FlashRecordingPresenter();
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

	public function isAllowedToEdit(?Identity $identity): bool
	{
		return true;
	}
}


/** Formulář odeslaný s danými daty, bez presenteru */
final class SubmittedForm extends ADT\Forms\Form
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


/** Projekt s vlastním SSO mimo balíček - identitu pozná podle `ssoSub`. */
final class ExternalSsoFormHost extends IdentityProfileFormHost
{
	protected function getIdentityUsesSso(Identity $identity): bool
	{
		return $this->getIdentityUsesKeycloak($identity) || $identity->getSsoSub() !== null;
	}
}


/** Keycloak, ve kterém se identita přihlašuje jen tehdy, je-li v seznamu. */
function createKeycloakFancyAdmin(Identity ...$ssoIdentities): FancyAdmin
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


/**
 * @return array{0: TestEntityManager, 1: RecordingMailer}
 */
function createDependencies(): array
{
	return [new TestEntityManager([TestIdentity::class]), new RecordingMailer()];
}


test('identite bez hesla odejde e-mail na nastaveni hesla', function () {
	[$em, $mailer] = createDependencies();
	$identity = new TestIdentity()->setId(42)->setEmail('jan@example.com');
	$host = new IdentityProfileFormHost($em, $mailer, FancyAdminFactory::create());

	$host->processUserForm($identity);

	Assert::same(1, $em->flushCount);
	Assert::same([$identity], $mailer->passwordRecoveryMails);
	// Odeslání administrátorem nesmí zablokovat limit počtu tokenů
	Assert::same([false], $mailer->passwordRecoveryCheckLimits);
	Assert::same('admin', $identity->getContext());
	// Admin musi vedet, ze uzivateli odesel e-mail.
	Assert::same(
		[['message' => 'fcadmin.forms.user.messages.passwordMailSent', 'parameters' => ['email' => 'jan@example.com']]],
		$host->presenter->successMessages,
	);
});


test('odeslany e-mail na nastaveni hesla jde do auditu se spravcem jako akterem', function () {
	[$em, $mailer] = createDependencies();
	$admin = new TestIdentity()->setId(1)->setEmail('admin@example.com');
	$host = new IdentityProfileFormHost($em, $mailer, FancyAdminFactory::create(), TestAdminActionAudit::create(admin: $admin));

	$inserts = TestAdminActionAudit::inserts(function () use ($host) {
		$host->processUserForm(new TestIdentity()->setId(42)->setEmail('jan@example.com'));
		$host->processUserForm(new TestIdentity()->setId(43)->setRawPassword('hash'));
	});

	Assert::count(1, $inserts);
	Assert::same('password_reset', $inserts[0]['data']['action']);
	Assert::same('1', $inserts[0]['data']['createdById']);
	Assert::same(
		['targetId' => '42', 'targetLabel' => 'jan@example.com', 'targetEmail' => 'jan@example.com', 'method' => 'email_link', 'source' => 'identity_form'],
		$inserts[0]['data']['payload'],
	);
});


test('identita s heslem e-mail nedostane', function () {
	[$em, $mailer] = createDependencies();
	$identity = new TestIdentity()->setId(42)->setRawPassword('hash');

	new IdentityProfileFormHost($em, $mailer, FancyAdminFactory::create())->processUserForm($identity);

	Assert::same([], $mailer->passwordRecoveryMails);
});


test('uzivatel prihlasovany pres Keycloak e-mail nedostane', function () {
	[$em, $mailer] = createDependencies();
	$identity = new TestIdentity()->setId(42);

	$host = new IdentityProfileFormHost($em, $mailer, createKeycloakFancyAdmin($identity));

	$host->processUserForm($identity);

	Assert::same(1, $em->flushCount);
	Assert::same([], $mailer->passwordRecoveryMails);
	Assert::same([], $host->presenter->successMessages);
});


test('po vypnuti SSO e-mail odejde i existujici identite', function () {
	// Deaktivovana instance nebo odebrana vazba na SSO - manager identitu nevrati.
	[$em, $mailer] = createDependencies();
	$identity = new TestIdentity()->setId(42)->setSsoSub('keycloak-sub');

	new IdentityProfileFormHost($em, $mailer, createKeycloakFancyAdmin())->processUserForm($identity);

	Assert::same([$identity], $mailer->passwordRecoveryMails);
});


test('vypnuty Keycloak se na SSO identitu nepta', function () {
	[$em, $mailer] = createDependencies();
	$identity = new TestIdentity()->setId(42);
	$fancyAdmin = createKeycloakFancyAdmin($identity);
	new ReflectionProperty($fancyAdmin, 'keycloakEnabled')->setValue($fancyAdmin, false);

	new IdentityProfileFormHost($em, $mailer, $fancyAdmin)->processUserForm($identity);

	Assert::same([$identity], $mailer->passwordRecoveryMails);
});


test('projekt s vlastnim SSO pozna svou identitu prepsanim metody', function () {
	[$em, $mailer] = createDependencies();
	$ssoIdentity = new TestIdentity()->setId(42)->setSsoSub('TMCZ_9001234567');
	$passwordIdentity = new TestIdentity()->setId(43);
	$host = new ExternalSsoFormHost($em, $mailer, FancyAdminFactory::create());

	$host->processUserForm($ssoIdentity);
	$host->processUserForm($passwordIdentity);

	Assert::same([$passwordIdentity], $mailer->passwordRecoveryMails);
});


/** @param list<TestIdentity> $identities */
function emailErrors(array $identities, string $context): array
{
	[$em, $mailer] = createDependencies();
	$host = new IdentityProfileFormHost($em, $mailer, FancyAdminFactory::create(['context' => $context]));
	new ReflectionProperty($host, '_identityQueryFactory')->setValue($host, new TestIdentityQueryFactory($identities));

	$form = new SubmittedForm(['email' => 'jan@example.com']);
	new ReflectionMethod($host, 'addBasicIdentityFields')->invoke($host, $form, false);

	return $form['email']->getErrors();
}


test('uzivatele nejde zalozit znovu ve stejnem kontextu', function () {
	Assert::same(
		['fcadmin.forms.user.errors.userAlreadyExists'],
		emailErrors([new TestIdentity()->setEmail('jan@example.com')->setContext('cashdesk')], 'cashdesk'),
	);
});


test('identita v jinem kontextu zalozeni nebrani', function () {
	// Stejny e-mail muze mit identitu v kazdem kontextu, napr. pokladna a paydroid
	Assert::same([], emailErrors([
		new TestIdentity()->setEmail('jan@example.com')->setContext('paydroid'),
		new TestIdentity()->setEmail('jan@example.com')->setContext('paydroid'),
	], 'cashdesk'));
});


/** Formulář upravující danou entitu, přihlášený volající s danými oprávněními (SEC-002, SEC-003) */
final class CeilingFormHost extends IdentityProfileFormHost
{
	public function __construct(private readonly Identity|Profile|null $entity, array $allowed, bool $isAdmin = false)
	{
		[$em, $mailer] = createDependencies();
		parent::__construct($em, $mailer, FancyAdminFactory::create());
		$this->_securityUser = new ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser($allowed, isAdmin: $isAdmin);
	}

	protected function getEntity(): Identity|Profile|null
	{
		return $this->entity;
	}

	public ?SubmittedForm $form = null;

	/** @return list<string> chyby formuláře i polí */
	public function validate(array $roles, array $data): array
	{
		$form = $this->form = new SubmittedForm($data);
		$form->addText('email');
		$this->addRoles($form, $roles, required: false);
		$this->validateForm($form);

		return [...$form->getOwnErrors(), ...$form['email']->getErrors(), ...$form['roles']->getErrors()];
	}

	/** @return list<string> */
	public function offered(array $roles): array
	{
		$form = new SubmittedForm([]);
		$this->addRoles($form, $roles, required: false);

		return array_values($form['roles']->getItems());
	}
}

function aclRole(int $id, string $name, array $resources, bool $isAdmin = false): ADT\FancyAdmin\Tests\Fixtures\TestAclRole
{
	$role = new ADT\FancyAdmin\Tests\Fixtures\TestAclRole($name, $isAdmin)->setId($id);
	foreach ($resources as $resource) {
		$role->allowResource(new ADT\FancyAdmin\Tests\Fixtures\TestAclResource($resource));
	}

	return $role;
}

const SUPPORT_RESOURCES = ['portalBackoffice.dashboard', 'portalBackoffice.identities'];


test('formular nabizi role, ktere volajici smi pridelit, a role upravovane identity', function () {
	$admin = aclRole(1, 'admin', [], isAdmin: true);
	$acl = aclRole(2, 'acl', ['portalBackoffice.acl']);
	$zakaznik = aclRole(3, 'zakaznik', ['customer.dashboard']);
	$identity = new TestIdentity()->setId(42)->setEmail('jan@example.com')->addRole($zakaznik);

	Assert::same(['zakaznik'], new CeilingFormHost($identity, SUPPORT_RESOURCES)->offered([$admin, $acl, $zakaznik]));
	Assert::same(['admin', 'acl', 'zakaznik'], new CeilingFormHost($identity, [], isAdmin: true)->offered([$admin, $acl, $zakaznik]));
});


test('podpora si neprideli administratorskou ani Backoffice roli', function () {
	$admin = aclRole(1, 'admin', [], isAdmin: true);
	$acl = aclRole(2, 'acl', ['portalBackoffice.acl']);
	$zakaznik = aclRole(3, 'zakaznik', ['customer.dashboard']);
	$identity = new TestIdentity()->setId(42)->setEmail('jan@example.com')->addRole($zakaznik);
	$host = new CeilingFormHost($identity, SUPPORT_RESOURCES);

	// role mimo nabídku formulář zahodí, podvržené id proto neprojde ani do validace
	Assert::same([], $host->validate([$admin, $acl, $zakaznik], ['email' => 'jan@example.com', 'roles' => [1, 2, 3]]));
	Assert::same([3], $host->form['roles']->getValue());
});


test('zmena role v mezich volajiciho projde', function () {
	$zakaznik = aclRole(3, 'zakaznik', ['customer.dashboard']);
	$spravce = aclRole(4, 'spravce', ['customer.dashboard', 'portalCustomer.apiKeys']);
	$identity = new TestIdentity()->setId(42)->setEmail('jan@example.com')->addRole($zakaznik);

	Assert::same([], new CeilingFormHost($identity, SUPPORT_RESOURCES)->validate([$zakaznik, $spravce], ['email' => 'jan@example.com', 'roles' => [4]]));
});


test('uzivatele s vyssimi opravnenimi volajici neupravi', function () {
	$acl = aclRole(2, 'acl', ['portalBackoffice.acl']);
	$spravceAcl = new TestIdentity()->setId(43)->setEmail('acl@example.com')->addRole($acl);

	Assert::same(
		['fcadmin.forms.user.errors.notAllowed'],
		new CeilingFormHost($spravceAcl, SUPPORT_RESOURCES)->validate([$acl], ['email' => 'acl@example.com', 'roles' => []]),
	);
	Assert::same([], new CeilingFormHost($spravceAcl, [...SUPPORT_RESOURCES, 'portalBackoffice.acl'])->validate([$acl], ['email' => 'acl@example.com', 'roles' => [2]]));
});


test('e-mail upravovane identity nejde zmenit', function () {
	$zakaznik = aclRole(3, 'zakaznik', ['customer.dashboard']);
	$identity = new TestIdentity()->setId(42)->setEmail('obet@example.com')->addRole($zakaznik);

	Assert::same(
		['fcadmin.forms.user.errors.emailChange'],
		new CeilingFormHost($identity, [], isAdmin: true)->validate([$zakaznik], ['email' => 'utocnik@example.com', 'roles' => [3]]),
	);
});


final class ProfileFormHost
{
	use ADT\FancyAdmin\UI\Components\Forms\Profile\ProfileFormTrait;

	public function __construct(Identity $caller)
	{
		$this->_securityUser = new ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser(identity: $caller);
	}

	public function getTemplate(): Template
	{
		throw new LogicException('Nepouziva se.');
	}

	public function getPresenter(): ?Presenter
	{
		return null;
	}

	protected function addProfileFields(ADT\Forms\Form|Container $form, ?Profile $profile, array $roles): void
	{
	}

	protected function addIdentityFields(ADT\Forms\Form|Container $form, ?Identity $identity, array $roles): void
	{
	}
}


test('spravce uctu meni udaje jen identity, ktera je cela v jeho uctech', function () {
	$ucet = new ADT\FancyAdmin\Tests\Fixtures\TestAccount()->setId(12);
	$cizi = new ADT\FancyAdmin\Tests\Fixtures\TestAccount()->setId(13);
	$spravce = new TestIdentity()->setId(1);
	new ADT\FancyAdmin\Tests\Fixtures\TestProfile($spravce, $ucet);
	$host = new ProfileFormHost($spravce);

	$jenVUctu = new TestIdentity()->setId(2);
	new ADT\FancyAdmin\Tests\Fixtures\TestProfile($jenVUctu, $ucet);

	$sdilena = new TestIdentity()->setId(3);
	new ADT\FancyAdmin\Tests\Fixtures\TestProfile($sdilena, $ucet);
	new ADT\FancyAdmin\Tests\Fixtures\TestProfile($sdilena, $cizi);

	$sBackofficeRoli = new TestIdentity()->setId(4)->addRole(aclRole(2, 'podpora', SUPPORT_RESOURCES));
	new ADT\FancyAdmin\Tests\Fixtures\TestProfile($sBackofficeRoli, $ucet);

	Assert::true($host->isAllowedToEdit(null));
	Assert::true($host->isAllowedToEdit($jenVUctu));
	Assert::false($host->isAllowedToEdit($sdilena));
	Assert::false($host->isAllowedToEdit($sBackofficeRoli));
});
