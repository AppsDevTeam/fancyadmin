<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Entities\Enums\AclRoleTypeEnum;
use ADT\FancyAdmin\Model\Security\PrivilegeCeiling;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestAccount;
use ADT\FancyAdmin\Tests\Fixtures\TestAclResource;
use ADT\FancyAdmin\Tests\Fixtures\TestAclRole;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestProfile;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use Tester\Assert;

/**
 * Strop oprávnění delegované správy (nález SEC-002): privilegované oprávnění (Backoffice, plná
 * data) přidělí, změní nebo převezme jen ten, kdo ho má; administrátorskou roli jen administrátor.
 * Oprávnění zákaznické zóny platí jen v rámci účtu a přiděluje je každý správce uživatelů.
 */

require __DIR__ . '/bootstrap.php';


function ceiling(array $allowed, bool $isAdmin = false): PrivilegeCeiling
{
	return new PrivilegeCeiling(new TestSecurityUser($allowed, isAdmin: $isAdmin), FancyAdminFactory::create());
}

function role(string $name, array $resources, bool $isAdmin = false, AclRoleTypeEnum $type = AclRoleTypeEnum::IDENTITY): TestAclRole
{
	$role = new TestAclRole($name, $isAdmin, $type);
	foreach ($resources as $resource) {
		$role->allowResource(new TestAclResource($resource));
	}

	return $role;
}

const SUPPORT = ['portalBackoffice.dashboard', 'portalBackoffice.identities', 'portalBackoffice.identities.signAs'];


test('privilegovane jsou resources Backoffice a plna data', function () {
	$ceiling = ceiling([]);

	Assert::true($ceiling->isPrivileged(new TestAclResource('portalBackoffice.acl')));
	Assert::true($ceiling->isPrivileged(new TestAclResource('portalBackoffice.dashboard')));
	Assert::true($ceiling->isPrivileged(new TestAclResource('fullData')));
	Assert::false($ceiling->isPrivileged(new TestAclResource('customer.dashboard')));
	Assert::false($ceiling->isPrivileged(new TestAclResource('portalCustomer.apiKeys')));
});


test('administratorskou roli prideli jen administrator', function () {
	$admin = role('admin', [], isAdmin: true);

	Assert::false(ceiling(SUPPORT)->canGrantRole($admin));
	Assert::true(ceiling([], isAdmin: true)->canGrantRole($admin));
});


test('roli s Backoffice opravnenim, ktere volajici nema, neprideli', function () {
	$acl = role('acl', ['portalBackoffice.dashboard', 'portalBackoffice.acl']);
	$plnaData = role('vsechny ucty', ['customer.dashboard', 'fullData'], type: AclRoleTypeEnum::PROFILE);

	Assert::false(ceiling(SUPPORT)->canGrantRole($acl));
	Assert::false(ceiling(SUPPORT)->canGrantRole($plnaData));
	Assert::true(ceiling([...SUPPORT, 'portalBackoffice.acl'])->canGrantRole($acl));
});


test('roli zakaznicke zony prideli i ten, kdo jeji opravneni nema', function () {
	$zakaznik = role('zakaznik', ['customer.dashboard', 'portalCustomer.apiKeys'], type: AclRoleTypeEnum::PROFILE);

	Assert::true(ceiling(SUPPORT)->canGrantRole($zakaznik));
	Assert::true(ceiling(['customer.dashboard'])->canGrantRole($zakaznik));
});


test('neaktivni opravneni role se nepocita', function () {
	$role = new TestAclRole('acl')->allowResource(new TestAclResource('portalBackoffice.acl'), isActive: false);

	Assert::true(ceiling(SUPPORT)->canGrantRole($role));
});


test('identitu prevezme jen kdo smi pridelit vsechny jeji role, i ze vsech profilu', function () {
	$zakaznik = new TestIdentity();
	new TestProfile($zakaznik, new TestAccount())->addRole(role('zakaznik', ['customer.dashboard'], type: AclRoleTypeEnum::PROFILE));

	$superProfil = new TestIdentity();
	new TestProfile($superProfil, new TestAccount())->addRole(role('zakaznik', ['customer.dashboard'], type: AclRoleTypeEnum::PROFILE));
	new TestProfile($superProfil, new TestAccount())->addRole(role('vsechny ucty', ['fullData'], type: AclRoleTypeEnum::PROFILE));

	$spravceAcl = new TestIdentity()->addRole(role('acl', ['portalBackoffice.dashboard', 'portalBackoffice.acl']));
	$admin = new TestIdentity()->addRole(role('admin', [], isAdmin: true));

	Assert::true(ceiling(SUPPORT)->canActAs($zakaznik));
	Assert::false(ceiling(SUPPORT)->canActAs($superProfil));
	Assert::false(ceiling(SUPPORT)->canActAs($spravceAcl));
	Assert::false(ceiling(SUPPORT)->canActAs($admin));
	Assert::true(ceiling([], isAdmin: true)->canActAs($admin));
});


test('backoffice resource bez tecky nechyti resource s delsim nazvem', function () {
	$ceiling = new PrivilegeCeiling(
		new TestSecurityUser([]),
		FancyAdminFactory::create(['backofficeAclResource' => new ADT\FancyAdmin\Model\Menu\StringResource('backoffice')]),
	);

	Assert::true($ceiling->isPrivileged(new TestAclResource('backoffice')));
	Assert::true($ceiling->isPrivileged(new TestAclResource('backoffice.acl')));
	Assert::false($ceiling->isPrivileged(new TestAclResource('backofficeX')));
});
