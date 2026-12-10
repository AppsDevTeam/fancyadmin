<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Entities\ApiKey;
use ADT\FancyAdmin\Model\Entities\Enums\AclResourceNameEnum;
use ADT\FancyAdmin\Model\FancyAdmin;
use ADT\FancyAdmin\Model\Menu\StringResource;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestAccount;
use ADT\FancyAdmin\Tests\Fixtures\TestAccountQueryFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestAclResource;
use ADT\FancyAdmin\Tests\Fixtures\TestAclRole;
use ADT\FancyAdmin\Tests\Fixtures\TestEntityManager;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestProfile;
use ADT\FancyAdmin\UI\Presenters\AuthPresenterTrait;
use ADT\FancyAdmin\UI\Presenters\BasePresenterTrait;
use ADT\FancyAdmin\UI\Presenters\SecurityCheckAttribute;
use Nette\Application\AbortException;
use Nette\Application\UI\Presenter;
use Nette\Security\Authorizator;
use Nette\Security\IIdentity;
use Nette\Security\Resource;
use Nette\Security\User;
use Nette\Security\UserStorage;
use Tester\Assert;

/**
 * AuthPresenterTrait::checkRequirements() - session, které po přihlášení odebrali právo do portálu.
 * AuthPresenterTrait::startup() - účet z parametru `selectedAccount`, na který identita nesmí.
 */

require __DIR__ . '/bootstrap.php';

/**
 * Session v paměti - User::logout() je final, odhlášení se proto pozná až na úložišti.
 */
final class MemoryUserStorage implements UserStorage
{
	public bool $authenticated = true;

	public function __construct(private ?IIdentity $identity)
	{
	}

	public function saveAuthentication(IIdentity $identity): void
	{
		$this->authenticated = true;
		$this->identity = $identity;
	}

	public function clearAuthentication(bool $clearIdentity): void
	{
		$this->authenticated = false;
		if ($clearIdentity) {
			$this->identity = null;
		}
	}

	public function getState(): array
	{
		return [$this->authenticated, $this->identity, null];
	}

	public function setExpiration(?string $expire, bool $clearIdentity): void
	{
	}
}

final class RevokedSessionUser extends User implements SecurityUser
{
	public function __construct(TestIdentity $identity)
	{
		parent::__construct(new MemoryUserStorage($identity));
	}

	public function isAllowed(mixed $resource = Authorizator::All, mixed $privilege = Authorizator::All): bool
	{
		return $this->getIdentity()->isAllowed($resource instanceof Resource ? $resource : new StringResource($resource));
	}

	public function isAllowedFullDataAclResource(): bool
	{
		return false;
	}

	public function isAllowedBackoffice(): bool
	{
		return $this->isAllowed(AclResourceNameEnum::BACKOFFICE_DASHBOARD->value);
	}

	public function isMultiTenant(): bool
	{
		return true;
	}

	public function canSelectAccount(): bool
	{
		return false;
	}

	public function isAdmin(): bool
	{
		return false;
	}

	public function setApiKey(?ApiKey $apiKey): void
	{
	}

	public function getApiKey(): ?ApiKey
	{
		return null;
	}

	public function login(string|IIdentity $username, ?string $password = null, ?string $context = null, array $metadata = []): void
	{
	}
}

abstract class RevokedSessionBasePresenter extends Presenter
{
	use BasePresenterTrait;
}

final class RevokedSessionPresenter extends RevokedSessionBasePresenter
{
	use AuthPresenterTrait;

	public ?string $redirectedTo = null;

	/** @var list<string> */
	public array $errors = [];

	public static function create(FancyAdmin $fancyAdmin, RevokedSessionUser $user): self
	{
		$presenter = new self();
		$presenter->changeAction('default');
		new ReflectionProperty(self::class, '_fancyAdmin')->setValue($presenter, $fancyAdmin);
		new ReflectionProperty(self::class, '_securityUser')->setValue($presenter, $user);

		return $presenter;
	}

	public function redirect(string $destination, $args = []): void
	{
		$this->redirectedTo = $destination;

		throw new AbortException();
	}

	public function flashMessageError(string $message, ?int $autoCloseDuration = null, array $parameters = []): stdClass
	{
		$this->errors[] = $message;

		return new stdClass();
	}

	public function isLinkCurrent(?string $destination = null, $args = []): bool
	{
		return false;
	}

	#[SecurityCheckAttribute(new StringResource(AclResourceNameEnum::CUSTOMER_DASHBOARD->value))]
	public function actionDefault(): void
	{
	}
}

/**
 * Identita s profilem na vybraném účtu - role profilu se do práv počítají jen na tom účtu.
 */
function identityWithProfileRole(TestAclRole $role): TestIdentity
{
	$identity = new TestIdentity();
	$account = new TestAccount('Firma');
	new TestProfile($identity, $account)->addRole($role);
	$identity->setSelectedAccount($account);

	return $identity;
}

function owner(): TestAclRole
{
	return new TestAclRole('Majitel')->allowResource(new TestAclResource(AclResourceNameEnum::CUSTOMER_DASHBOARD->value));
}

function checkRequirements(FancyAdmin $fancyAdmin, RevokedSessionUser $user): RevokedSessionPresenter
{
	$presenter = RevokedSessionPresenter::create($fancyAdmin, $user);

	try {
		$presenter->checkRequirements(new ReflectionClass(RevokedSessionPresenter::class));
	} catch (AbortException) {
	}

	return $presenter;
}

test('multi-tenant: role profilu změněná na takovou, co do portálu nesmí, odhlásí', function () {
	// Identita se načítá při každém požadavku, session přihlášená jako majitel tak
	// po přepnutí na prodavače (smí jen do pokladny) nese už jen jeho roli
	$user = new RevokedSessionUser(identityWithProfileRole(new TestAclRole('Prodavač')));

	$presenter = checkRequirements(FancyAdminFactory::create(), $user);

	Assert::false($user->isLoggedIn());
	Assert::same(':Portal:Sign:in', $presenter->redirectedTo);
	Assert::same(['fcadmin.appGeneral.exceptions.noPermission'], $presenter->errors);
});

test('multi-tenant: s právem do zákaznického portálu zůstane přihlášený', function () {
	$user = new RevokedSessionUser(identityWithProfileRole(owner()));

	$presenter = checkRequirements(FancyAdminFactory::create(), $user);

	Assert::true($user->isLoggedIn());
	Assert::null($presenter->redirectedTo);
	Assert::same([], $presenter->errors);
});

test('multi-tenant: právo jen do backoffice stačí, na úvodní stránce zákazníka pak dostane 403', function () {
	$operator = new TestAclRole('operator')->allowResource(new TestAclResource(AclResourceNameEnum::BACKOFFICE_DASHBOARD->value));
	$user = new RevokedSessionUser(identityWithProfileRole($operator));

	Assert::exception(
		fn() => RevokedSessionPresenter::create(FancyAdminFactory::create(), $user)->checkRequirements(new ReflectionClass(RevokedSessionPresenter::class)),
		Nette\Application\ForbiddenRequestException::class,
	);
	Assert::true($user->isLoggedIn());
});

test('single-tenant: bez práva do backoffice odhlásí i s právem do zákaznického portálu', function () {
	// Zákaznický portál stojí na vybraném účtu v URL - single-tenant žádný účet nevybírá
	$identity = new TestIdentity()->addRole(owner());
	$user = new RevokedSessionUser($identity);

	$presenter = checkRequirements(FancyAdminFactory::create(['multiTenant' => false]), $user);

	Assert::false($user->isLoggedIn());
	Assert::same(':Portal:Sign:in', $presenter->redirectedTo);
});

test('multi-tenant: deaktivace profilu na vybraném účtu odhlásí', function () {
	// SEC-007: deaktivovaný profil práva nedává, ani když účet zůstal vybraný
	$identity = identityWithProfileRole(owner());
	$identity->getProfile()->setIsActive(false);
	$user = new RevokedSessionUser($identity);

	$presenter = checkRequirements(FancyAdminFactory::create(), $user);

	Assert::false($user->isLoggedIn());
	Assert::same(':Portal:Sign:in', $presenter->redirectedTo);
});

/**
 * Účet z persistentního parametru `selectedAccount` (AuthPresenterTrait::startup()).
 * Identita má aktivní profil na účtu 1 (vybraný) a 2, deaktivovaný na účtu 3, účet 4 je cizí.
 *
 * @return array{TestIdentity, list<TestAccount>, TestEntityManager, Closure(int): void}
 */
function selectAccountFromParameter(): array
{
	$identity = new TestIdentity();
	$accounts = [];
	foreach ([1, 2, 3, 4] as $id) {
		$accounts[] = new TestAccount('Účet ' . $id)->setId($id);
	}
	new TestProfile($identity, $accounts[0])->addRole(owner());
	new TestProfile($identity, $accounts[1])->addRole(owner());
	new TestProfile($identity, $accounts[2])->addRole(owner())->setIsActive(false);
	$identity->setSelectedAccount($accounts[0]);

	$em = new TestEntityManager();
	$presenter = RevokedSessionPresenter::create(FancyAdminFactory::create(), new RevokedSessionUser($identity));
	new ReflectionProperty(RevokedSessionPresenter::class, '_accountQueryFactory')->setValue($presenter, new TestAccountQueryFactory($accounts));
	new ReflectionProperty(RevokedSessionPresenter::class, '_em')->setValue($presenter, $em);

	$select = function (int $accountId) use ($presenter): void {
		new ReflectionProperty(Nette\Application\UI\Component::class, 'params')->setValue($presenter, ['selectedAccount' => $accountId]);
		new ReflectionMethod($presenter, 'selectAccountFromParameter')->invoke($presenter);
	};

	return [$identity, $accounts, $em, $select];
}

test('multi-tenant: účet z parametru s aktivním profilem se identitě uloží', function () {
	[$identity, $accounts, $em, $select] = selectAccountFromParameter();

	$select(2);

	Assert::same($accounts[1], $identity->getSelectedAccount());
	Assert::same(1, $em->flushCount);
});

test('multi-tenant: cizí účet nebo účet s deaktivovaným profilem z parametru skončí 403 a vybraný účet se nezmění', function () {
	// SEC-014: parametr nese i query string mimo zákaznické routy
	[$identity, $accounts, $em, $select] = selectAccountFromParameter();

	Assert::exception(fn() => $select(4), Nette\Application\ForbiddenRequestException::class);
	Assert::exception(fn() => $select(3), Nette\Application\ForbiddenRequestException::class);
	Assert::same($accounts[0], $identity->getSelectedAccount());
	Assert::same(0, $em->flushCount);
});

test('multi-tenant: neexistující účet z parametru skončí 404', function () {
	[$identity, $accounts, , $select] = selectAccountFromParameter();

	$e = Assert::exception(fn() => $select(99), Nette\Application\BadRequestException::class);
	Assert::same(404, $e->getCode());
	Assert::same($accounts[0], $identity->getSelectedAccount());
});
