<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Security\Keycloak\Keycloak;
use ADT\FancyAdmin\Model\Security\Keycloak\KeycloakAuthentication;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\KeycloakFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestEntityManager;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentityQueryFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use ADT\FancyAdmin\Tests\Fixtures\TestSession;
use ADT\FancyAdmin\Tests\Fixtures\TestSso;
use Nette\Security\AuthenticationException;
use Tester\Assert;

/**
 * Párování uživatele SSO s identitou (nález SEC-001).
 *
 * Kdo má účet v realmu zapojené instance a nastaví si v něm cizí e-mail, nesmí se přihlásit
 * za identitu, která přes tu instanci nechodí (heslový uživatel, administrátor), ani za
 * identitu spárovanou s jiným uživatelem poskytovatele.
 */

require __DIR__ . '/bootstrap.php';


final class LoginCase
{
	public readonly TestEntityManager $em;
	public readonly TestSso $sso;
	public readonly TestSecurityUser $securityUser;

	/** @var list<TestIdentity> */
	public array $identities = [];

	public function __construct()
	{
		$this->em = new TestEntityManager([TestIdentity::class, TestSso::class]);
		// KeycloakFactory vytváří instanci 'default'
		$this->sso = new TestSso('default')->setId(1);
		$this->em->getRepository(TestSso::class)->entities[] = $this->sso;
		$this->securityUser = new TestSecurityUser();
	}

	public function identity(string $email, ?string $ssoSub = null, TestSso|false|null $sso = null): TestIdentity
	{
		$identity = new TestIdentity()
			->setEmail($email)
			->setContext('portal')
			->setSsoSub($ssoSub)
			->setSso($sso === false ? null : ($sso ?? $this->sso));
		$this->identities[] = $identity;

		return $identity;
	}

	public function login(array $userInfo, bool $autoRegister = false): void
	{
		$keycloak = KeycloakFactory::create(new TestSession());
		foreach ([
			'identityQueryFactory' => new TestIdentityQueryFactory($this->identities),
			'fancyAdmin' => FancyAdminFactory::create(['context' => 'portal']),
			'securityUser' => $this->securityUser,
			'em' => $this->em,
		] as $property => $value) {
			new ReflectionProperty(Keycloak::class, $property)->setValue($keycloak, $value);
		}

		$keycloak->loginUser(new KeycloakAuthentication('access', 'refresh', 300, 1800, $userInfo), $autoRegister);
	}
}


test('overeny e-mail sparuje identitu teto instance a ulozi sub', function () {
	$case = new LoginCase();
	$identity = $case->identity('jan@example.com');

	$case->login(['sub' => 'sub-jan', 'email' => 'jan@example.com', 'email_verified' => true]);

	Assert::same('sub-jan', $identity->getSsoSub());
});


test('neovereny e-mail identitu nesparuje', function () {
	$case = new LoginCase();
	$identity = $case->identity('jan@example.com');

	Assert::exception(
		fn() => $case->login(['sub' => 'sub-utocnik', 'email' => 'jan@example.com', 'email_verified' => false]),
		AuthenticationException::class,
	);
	Assert::exception(
		fn() => $case->login(['sub' => 'sub-utocnik', 'email' => 'jan@example.com']),
		AuthenticationException::class,
	);
	Assert::null($identity->getSsoSub());
});


test('heslova identita bez SSO se pres SSO neprihlasi ani s overenym e-mailem', function () {
	$case = new LoginCase();
	$admin = $case->identity('admin@example.com', sso: false);

	Assert::exception(
		fn() => $case->login(['sub' => 'sub-utocnik', 'email' => 'admin@example.com', 'email_verified' => true]),
		AuthenticationException::class,
	);
	Assert::null($admin->getSsoSub());
});


test('identita jine SSO instance se neprihlasi ani podle e-mailu, ani podle sub', function () {
	$case = new LoginCase();
	$jina = new TestSso('jina')->setId(2);
	$podleEmailu = $case->identity('jan@example.com', sso: $jina);
	$case->identity('eva@example.com', ssoSub: 'sub-eva', sso: $jina);

	Assert::exception(
		fn() => $case->login(['sub' => 'sub-jan', 'email' => 'jan@example.com', 'email_verified' => true]),
		AuthenticationException::class,
	);
	Assert::exception(
		fn() => $case->login(['sub' => 'sub-eva', 'email' => 'eva@example.com', 'email_verified' => true]),
		AuthenticationException::class,
	);
	Assert::null($podleEmailu->getSsoSub());
});


test('identita sparovana s jinym sub se e-mailem neprihlasi', function () {
	$case = new LoginCase();
	$identity = $case->identity('jan@example.com', ssoSub: 'sub-jan');

	Assert::exception(
		fn() => $case->login(['sub' => 'sub-utocnik', 'email' => 'jan@example.com', 'email_verified' => true]),
		AuthenticationException::class,
	);
	Assert::same('sub-jan', $identity->getSsoSub());
});


test('sparovana identita se podle sub prihlasi i po zmene e-mailu v IdP', function () {
	$case = new LoginCase();
	$case->identity('jan@example.com', ssoSub: 'sub-jan');

	Assert::noError(fn() => $case->login(['sub' => 'sub-jan', 'email' => 'jan.novy@example.com', 'email_verified' => false]));
});


test('automaticka registrace jen s overenym e-mailem', function () {
	$case = new LoginCase();

	Assert::exception(
		fn() => $case->login(['sub' => 'sub-novy', 'email' => 'novy@example.com', 'email_verified' => false], autoRegister: true),
		AuthenticationException::class,
	);
	Assert::count(0, $case->em->persisted);

	$case->login(['sub' => 'sub-novy', 'email' => 'novy@example.com', 'email_verified' => true], autoRegister: true);
	Assert::count(1, $case->em->persisted);
	Assert::same($case->sso, $case->em->persisted[0]->getSso());
});


test('automaticka registrace nezalozi druhou identitu k e-mailu heslove identity', function () {
	$case = new LoginCase();
	$case->identity('admin@example.com', sso: false);

	Assert::exception(
		fn() => $case->login(['sub' => 'sub-utocnik', 'email' => 'admin@example.com', 'email_verified' => true], autoRegister: true),
		AuthenticationException::class,
	);
	Assert::count(0, $case->em->persisted);
});
