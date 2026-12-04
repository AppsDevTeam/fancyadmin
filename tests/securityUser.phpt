<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Entities\Enums\AclResourceNameEnum;
use ADT\FancyAdmin\Model\Menu\StringResource;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestAccount;
use ADT\FancyAdmin\Tests\Fixtures\TestAclResource;
use ADT\FancyAdmin\Tests\Fixtures\TestAclRole;
use ADT\FancyAdmin\Tests\Fixtures\TestAuthenticator;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestProfile;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUserTraitHost;
use Nette\Security\AuthenticationException;
use Nette\Security\Permission;
use Tester\Assert;

/**
 * SecurityUserTrait a AuthenticatorTrait.
 *
 * Opravneni se resi pres ACL role: role s priznakem admina projde vzdy, ostatni se ptaji
 * autorizatoru. Prihlaseni bez kontextu balicek nepusti - kontext oddeluje uzivatele
 * ruznych casti platformy.
 */

require __DIR__ . '/bootstrap.php';


const ALL_RESOURCES = ['portalBackoffice.orders', 'portalBackoffice.identities', 'fullData', 'portalBackoffice.dashboard'];

function createAuthorizator(array $allowed = []): Permission
{
	$permission = new Permission();

	foreach (ALL_RESOURCES as $resource) {
		$permission->addResource($resource);
	}

	foreach ($allowed as $role => $resources) {
		$permission->addRole($role);
		foreach ($resources as $resource) {
			$permission->allow($role, $resource);
		}
	}

	return $permission;
}


test('role admina projde bez ptani autorizatoru', function () {
	// Autorizator zdroj vubec nezna - u admina se k nemu nedojde.
	$identity = new TestIdentity()->addRole(new TestAclRole('admin', isAdmin: true));
	$user = new TestSecurityUserTraitHost($identity, createAuthorizator());

	Assert::true($user->isAdmin());
	Assert::true($user->isAllowed(new StringResource('neznamy.zdroj')));
});


test('bezna role se pta autorizatoru', function () {
	$identity = new TestIdentity()->addRole(new TestAclRole('editor'));
	$user = new TestSecurityUserTraitHost($identity, createAuthorizator(['editor' => ['portalBackoffice.orders']]));

	Assert::false($user->isAdmin());
	Assert::true($user->isAllowed('portalBackoffice.orders'));
	Assert::false($user->isAllowed('portalBackoffice.identities'));
});


test('staci jedna role s opravnenim', function () {
	$identity = new TestIdentity()
		->addRole(new TestAclRole('viewer'))
		->addRole(new TestAclRole('editor'));
	$user = new TestSecurityUserTraitHost($identity, createAuthorizator([
		'viewer' => [],
		'editor' => ['portalBackoffice.orders'],
	]));

	Assert::true($user->isAllowed('portalBackoffice.orders'));
});


test('uzivatel bez roli nema zadne opravneni', function () {
	$user = new TestSecurityUserTraitHost(new TestIdentity(), createAuthorizator());

	Assert::false($user->isAdmin());
	Assert::false($user->isAllowed('portalBackoffice.orders'));
});


test('role deaktivovaneho profilu prihlaseny uzivatel nema', function () {
	// SEC-007: ACL presenteru se pta SecurityUser, ne identity
	$identity = new TestIdentity();
	$account = new TestAccount('Firma');
	new TestProfile($identity, $account)
		->addRole(new TestAclRole('editor'))
		->addRole(new TestAclRole('spravce', isAdmin: true))
		->setIsActive(false);
	$identity->setSelectedAccount($account);
	$user = new TestSecurityUserTraitHost($identity, createAuthorizator(['editor' => ['portalBackoffice.orders']]));

	Assert::false($user->isAdmin());
	Assert::false($user->isAllowed('portalBackoffice.orders'));
});


test('zdroje pro plna data a backoffice se nastavuji zvenci', function () {
	$identity = new TestIdentity()->addRole(new TestAclRole('editor'));
	$user = new TestSecurityUserTraitHost($identity, createAuthorizator([
		'editor' => ['fullData'],
	]));

	$user->setFullDataAclResource(AclResourceNameEnum::FULL_DATA);
	$user->setBackofficeAclResource(AclResourceNameEnum::BACKOFFICE_DASHBOARD);

	Assert::true($user->isAllowedFullDataAclResource());
	Assert::false($user->isAllowedBackoffice());
});


test('prihlaseni bez kontextu neprojde', function () {
	// Kontext oddeluje uzivatele ruznych casti platformy - bez nej by se prihlasil
	// zakaznik do backoffice a naopak.
	$user = new TestSecurityUserTraitHost();

	Assert::exception(fn() => $user->login('jan@example.com', 'heslo'), Exception::class, 'Context is required.');
	Assert::exception(fn() => $user->login('jan@example.com', 'heslo', ''), Exception::class, 'Context is required.');
	Assert::same([], $user->loginCalls);
});


test('prihlaseni s kontextem se preda dal', function () {
	$user = new TestSecurityUserTraitHost();

	$user->login('jan@example.com', 'heslo', 'admin', ['device' => 'mobil']);

	Assert::same([['jan@example.com', 'heslo', 'admin', ['device' => 'mobil']]], $user->loginCalls);
});


test('bez opravneni do zakaznicke ani backoffice casti se identita neprihlasi', function () {
	$authenticator = new TestAuthenticator();
	$authenticator->setFancyAdmin(FancyAdminFactory::create());

	$identity = new TestIdentity()->addRole(new TestAclRole('nikam'));

	Assert::exception(
		fn() => $authenticator->callValidateIdentity($identity),
		AuthenticationException::class,
		'Nemáte oprávnění pro přihlášení',
	);
});


test('staci opravneni do jedne z casti', function () {
	$authenticator = new TestAuthenticator();
	$authenticator->setFancyAdmin(FancyAdminFactory::create());

	$zakaznik = new TestIdentity()->addRole(
		new TestAclRole('zakaznik')->allowResource(new TestAclResource(AclResourceNameEnum::CUSTOMER_DASHBOARD->value)),
	);
	$backoffice = new TestIdentity()->addRole(
		new TestAclRole('operator')->allowResource(new TestAclResource(AclResourceNameEnum::BACKOFFICE_DASHBOARD->value)),
	);

	Assert::noError(fn() => $authenticator->callValidateIdentity($zakaznik));
	Assert::noError(fn() => $authenticator->callValidateIdentity($backoffice));
});


test('pravo do portalu posuzuje FancyAdmin pro vsechny cesty prihlaseni stejne', function () {
	$fancyAdmin = FancyAdminFactory::create();

	Assert::false($fancyAdmin->canSignIn(new TestIdentity()->addRole(new TestAclRole('nikam'))));
	Assert::true($fancyAdmin->canSignIn(new TestIdentity()->addRole(
		new TestAclRole('zakaznik')->allowResource(new TestAclResource(AclResourceNameEnum::CUSTOMER_DASHBOARD->value)),
	)));
	Assert::true($fancyAdmin->canSignIn(new TestIdentity()->addRole(
		new TestAclRole('operator')->allowResource(new TestAclResource(AclResourceNameEnum::BACKOFFICE_DASHBOARD->value)),
	)));
	Assert::true($fancyAdmin->canSignIn(new TestIdentity()->addRole(new TestAclRole('admin', isAdmin: true))));
});


test('single-tenant pusti do portalu jen s pravem do backoffice', function () {
	// Zakaznicky portal stoji na vybranem uctu v URL - single-tenant zadny ucet nevybira
	$fancyAdmin = FancyAdminFactory::create(['multiTenant' => false]);

	Assert::false($fancyAdmin->canSignIn(new TestIdentity()->addRole(
		new TestAclRole('zakaznik')->allowResource(new TestAclResource(AclResourceNameEnum::CUSTOMER_DASHBOARD->value)),
	)));
	Assert::true($fancyAdmin->canSignIn(new TestIdentity()->addRole(
		new TestAclRole('operator')->allowResource(new TestAclResource(AclResourceNameEnum::BACKOFFICE_DASHBOARD->value)),
	)));
	Assert::true($fancyAdmin->canSignIn(new TestIdentity()->addRole(new TestAclRole('admin', isAdmin: true))));
});


test('single-tenant nepocita role profilu na uctu vybranem pred prepnutim', function () {
	// Profil na uctu dava pravo do backoffice, ale single-tenant ucet nevybira
	$identity = new TestIdentity();
	$account = new TestAccount('Firma');
	new TestProfile($identity, $account)->addRole(
		new TestAclRole('operator')->allowResource(new TestAclResource(AclResourceNameEnum::BACKOFFICE_DASHBOARD->value)),
	);
	$identity->setSelectedAccount($account);

	Assert::true(FancyAdminFactory::create()->canSignIn($identity));
	Assert::same($account, $identity->getSelectedAccount());

	Assert::false(FancyAdminFactory::create(['multiTenant' => false])->canSignIn($identity));
	Assert::null($identity->getSelectedAccount());
});


function customer(): TestAclRole
{
	return new TestAclRole('zakaznik')->allowResource(new TestAclResource(AclResourceNameEnum::CUSTOMER_DASHBOARD->value));
}


test('deaktivovany profil na vybranem uctu do portalu nepusti', function () {
	// SEC-007: identita s jedinym profilem, ktery deaktivovali
	$identity = new TestIdentity();
	$account = new TestAccount('Firma');
	new TestProfile($identity, $account)->addRole(customer())->setIsActive(false);
	$identity->setSelectedAccount($account);

	Assert::false(FancyAdminFactory::create()->canSignIn($identity));
});


test('vybrany ucet bez aktivniho profilu se pri prihlaseni prepne na ucet s aktivnim profilem', function () {
	// Ucet z adresy zapsany starsi verzi (SEC-014) nebo profil deaktivovany mimo portal -
	// identita by se jinak uz neprihlasila
	$identity = new TestIdentity();
	$vyrazen = new TestAccount('Vyrazen');
	$cizi = new TestAccount('Cizi');
	$vlastni = new TestAccount('Vlastni');
	new TestProfile($identity, $vyrazen)->addRole(customer())->setIsActive(false);
	new TestProfile($identity, $vlastni)->addRole(customer());
	$fancyAdmin = FancyAdminFactory::create();

	$identity->setSelectedAccount($vyrazen);
	Assert::true($fancyAdmin->canSignIn($identity));
	Assert::same($vlastni, $identity->getSelectedAccount());

	$identity->setSelectedAccount($cizi);
	Assert::true($fancyAdmin->canSignIn($identity));
	Assert::same($vlastni, $identity->getSelectedAccount());
});


test('vybrany ucet s aktivnim profilem nebo s pravem na vsechny ucty prihlaseni nemeni', function () {
	$identity = new TestIdentity();
	$vlastni = new TestAccount('Vlastni');
	new TestProfile($identity, new TestAccount('Prvni'))->addRole(customer());
	new TestProfile($identity, $vlastni)->addRole(customer());
	$identity->setSelectedAccount($vlastni);

	Assert::true(FancyAdminFactory::create()->canSignIn($identity));
	Assert::same($vlastni, $identity->getSelectedAccount());

	$admin = new TestIdentity()->addRole(new TestAclRole('admin', isAdmin: true));
	$cizi = new TestAccount('Cizi');
	$admin->setSelectedAccount($cizi);

	Assert::true(FancyAdminFactory::create()->canSignIn($admin));
	Assert::same($cizi, $admin->getSelectedAccount());
});


test('na ucet smi identita s aktivnim profilem na nem nebo na nadrazenem uctu a kdo ma plna data', function () {
	$fancyAdmin = FancyAdminFactory::create();
	$identity = new TestIdentity();
	$aktivni = new TestAccount('Aktivni');
	$deaktivovany = new TestAccount('Deaktivovany');
	$holding = new TestAccount('Holding');
	$pobocka = new TestAccount('Pobocka');
	$holding->addSubaccount($pobocka);
	new TestProfile($identity, $aktivni);
	new TestProfile($identity, $deaktivovany)->setIsActive(false);
	new TestProfile($identity, $holding);

	Assert::true($fancyAdmin->hasAccessToAccount($identity, $aktivni));
	Assert::false($fancyAdmin->hasAccessToAccount($identity, $deaktivovany));
	Assert::false($fancyAdmin->hasAccessToAccount($identity, new TestAccount('Cizi')));
	Assert::true($fancyAdmin->hasAccessToAccount($identity, $pobocka));

	$podpora = new TestIdentity()->addRole(
		new TestAclRole('podpora')->allowResource(new TestAclResource(AclResourceNameEnum::FULL_DATA->value)),
	);
	Assert::true($fancyAdmin->hasAccessToAccount($podpora, new TestAccount('Cizi')));
});


test('single-tenant odmitne zakaznika uz v autentizatoru', function () {
	$authenticator = new TestAuthenticator();
	$authenticator->setFancyAdmin(FancyAdminFactory::create(['multiTenant' => false]));

	$zakaznik = new TestIdentity()->addRole(
		new TestAclRole('zakaznik')->allowResource(new TestAclResource(AclResourceNameEnum::CUSTOMER_DASHBOARD->value)),
	);

	Assert::exception(
		fn() => $authenticator->callValidateIdentity($zakaznik),
		AuthenticationException::class,
		'Nemáte oprávnění pro přihlášení',
	);
});


test('rezim tenantu se uzivateli nastavuje zvenci, vychozi je vice tenantu', function () {
	// SecurityUser sestaveny mimo DI (testy, konzole) se chova jako pred zavedenim prepinace
	$user = new TestSecurityUserTraitHost();
	Assert::true($user->isMultiTenant());

	$user->setMultiTenant(false);
	Assert::false($user->isMultiTenant());
});


test('admin projde vzdy', function () {
	$authenticator = new TestAuthenticator();
	$authenticator->setFancyAdmin(FancyAdminFactory::create());

	Assert::noError(fn() => $authenticator->callValidateIdentity(new TestIdentity()->addRole(new TestAclRole('admin', isAdmin: true))));
});


function createSelectingUser(TestIdentity $identity, array $allowed = [], bool $multiTenant = true): TestSecurityUserTraitHost
{
	$user = new TestSecurityUserTraitHost($identity, createAuthorizator($allowed));
	$user->setFullDataAclResource(AclResourceNameEnum::FULL_DATA);
	$user->setBackofficeAclResource(AclResourceNameEnum::BACKOFFICE_DASHBOARD);
	$user->setMultiTenant($multiTenant);

	return $user;
}


test('vyber uctu nema uzivatel s jedinym uctem', function () {
	$identity = new TestIdentity();
	new TestProfile($identity, new TestAccount('Firma'));

	Assert::false(createSelectingUser($identity)->canSelectAccount());
});


test('vyber uctu ma uzivatel s vic ucty nebo s subucty', function () {
	$withTwoAccounts = new TestIdentity();
	new TestProfile($withTwoAccounts, new TestAccount('Firma'));
	new TestProfile($withTwoAccounts, new TestAccount('Druha firma'));

	$withSubaccount = new TestIdentity();
	new TestProfile($withSubaccount, new TestAccount('Holding')->addSubaccount(new TestAccount('Pobocka')));

	Assert::true(createSelectingUser($withTwoAccounts)->canSelectAccount());
	Assert::true(createSelectingUser($withSubaccount)->canSelectAccount());
});


test('vyber uctu nepocita ucty s deaktivovanym profilem', function () {
	// Stejne ucty, jake nabizi SelectAccountForm
	$identity = new TestIdentity();
	new TestProfile($identity, new TestAccount('Firma'));
	new TestProfile($identity, new TestAccount('Vyrazen')->addSubaccount(new TestAccount('Pobocka')))->setIsActive(false);

	Assert::false(createSelectingUser($identity)->canSelectAccount());
});


test('vyber uctu ma uzivatel s pravem do vsech uctu i s jedinym uctem', function () {
	$identity = new TestIdentity()->addRole(new TestAclRole('podpora'));
	new TestProfile($identity, new TestAccount('Firma'));

	Assert::true(createSelectingUser($identity, ['podpora' => ['fullData']])->canSelectAccount());
});


test('single-tenant vyber uctu nema', function () {
	$identity = new TestIdentity();
	new TestProfile($identity, new TestAccount('Firma'));
	new TestProfile($identity, new TestAccount('Druha firma'));

	Assert::false(createSelectingUser($identity, multiTenant: false)->canSelectAccount());
});
