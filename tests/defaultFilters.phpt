<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Queries\Abstract\BaseQuery;
use ADT\FancyAdmin\Tests\Fixtures\Queries\ShipmentQuery;
use ADT\FancyAdmin\Tests\Fixtures\TestAccount;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestProfile;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\QueryBuilder;
use Tester\Assert;

/**
 * DefaultFilters - výchozí bezpečnostní a účtový filtr dotazů.
 *
 * Při více tenantech filtr omezuje data na účty uživatele. Single-tenant entity vazbu
 * na účet mít nemusí, takže filtr na účet nesmí sáhnout vůbec - jinak by dotaz spadl na DQL.
 */

require __DIR__ . '/bootstrap.php';


function createQueryBuilder(): QueryBuilder
{
	// Filtr jen skládá DQL, EntityManager nepotřebuje
	$qb = new ReflectionClass(QueryBuilder::class)->newInstanceWithoutConstructor();
	$qb->setParameters(new ArrayCollection());

	return $qb;
}


/** @return array{ShipmentQuery, QueryBuilder} */
function applyFilter(string $filter, TestSecurityUser $securityUser): array
{
	$query = new ShipmentQuery();
	$query->setSecurityUser($securityUser);
	$query->init();

	$qb = createQueryBuilder();
	($query->filter[$filter])($qb);

	return [$query, $qb];
}


test('vice tenantu: bez plneho pristupu se data omezi na ucty uzivatele', function () {
	[$query, $qb] = applyFilter(BaseQuery::SECURITY_FILTER, new TestSecurityUser(identity: new TestIdentity()));

	Assert::same(['e.account'], $query->joins);
	Assert::same('e.account IN (:securityAccounts)', (string) $qb->getDQLPart('where'));
	Assert::notNull($qb->getParameter('securityAccounts'));
});


test('vice tenantu: ucet s deaktivovanym profilem do bezpecnostniho filtru nepatri', function () {
	// SEC-007: dotazy s vypnutym uctovym filtrem omezuje jen bezpecnostni filtr
	$identity = new TestIdentity();
	$aktivni = new TestAccount('Aktivni');
	new TestProfile($identity, $aktivni);
	new TestProfile($identity, new TestAccount('Vyrazen'))->setIsActive(false);

	[, $qb] = applyFilter(BaseQuery::SECURITY_FILTER, new TestSecurityUser(identity: $identity));

	Assert::same([$aktivni], $qb->getParameter('securityAccounts')->getValue());
});


test('vice tenantu: s plnym pristupem se data neomezuji', function () {
	[$query, $qb] = applyFilter(BaseQuery::SECURITY_FILTER, new TestSecurityUser(['fullData'], identity: new TestIdentity()));

	Assert::same([], $query->joins);
	Assert::null($qb->getDQLPart('where'));
});


test('single-tenant: bezpecnostni filtr na ucet nesaha', function () {
	[$query, $qb] = applyFilter(BaseQuery::SECURITY_FILTER, new TestSecurityUser(identity: new TestIdentity(), isMultiTenant: false));

	Assert::same([], $query->joins);
	Assert::null($qb->getDQLPart('where'));
	Assert::count(0, $qb->getParameters());
});


test('nepřihlášený nevidí nic v žádném režimu', function () {
	foreach ([true, false] as $isMultiTenant) {
		[$query, $qb] = applyFilter(BaseQuery::SECURITY_FILTER, new TestSecurityUser(isLoggedIn: false, isMultiTenant: $isMultiTenant));

		Assert::same([], $query->joins);
		Assert::same('e.id IS NULL', (string) $qb->getDQLPart('where'));
	}
});


test('vice tenantu: bezpecnostni filtr pusti podrizene ucty do libovolne hloubky', function () {
	// Majitel holdingu (profil na H) otevre podrizeny ucet S1 a uctovy filtr ukaze i S2 pod nim -
	// bezpecnostni filtr ho musi pustit taky, jinak by data S2 nevidel nikde
	$identity = new TestIdentity();
	$holding = new TestAccount('H');
	$s1 = new TestAccount('S1');
	$s2 = new TestAccount('S2');
	$holding->addSubaccount($s1);
	$s1->addSubaccount($s2);
	new TestProfile($identity, $holding);
	new TestProfile($identity, new TestAccount('Vyrazen'))->setIsActive(false);

	[, $qb] = applyFilter(BaseQuery::SECURITY_FILTER, new TestSecurityUser(identity: $identity));

	Assert::same([$holding, $s1, $s2], $qb->getParameter('securityAccounts')->getValue());
});


test('vice tenantu: bezpecnostni a uctovy filtr v jednom dotazu si parametry neprepisou', function () {
	// SEC-043: oba filtry nastavovaly `:account` - hodnota uctoveho filtru (vybrany ucet)
	// prepsala ucty bezpecnostniho filtru, takze ten v dotazu s obema filtry nic neomezoval
	$identity = new TestIdentity();
	$aktivni = new TestAccount('Aktivni');
	$vyrazen = new TestAccount('Vyrazen');
	new TestProfile($identity, $aktivni);
	new TestProfile($identity, $vyrazen)->setIsActive(false);
	$identity->setSelectedAccount($vyrazen);

	$query = new ShipmentQuery();
	$query->setSecurityUser(new TestSecurityUser(identity: $identity));
	$query->init();
	$qb = createQueryBuilder();
	($query->filter[BaseQuery::SECURITY_FILTER])($qb);
	($query->filter[BaseQuery::ACCOUNT_FILTER])($qb);

	Assert::same([$aktivni], $qb->getParameter('securityAccounts')->getValue());
	Assert::same([$vyrazen], $qb->getParameter('account')->getValue());
});


test('vice tenantu: uctovy filtr omezi data na vybrany ucet', function () {
	// prime podrizene ucty ano, jejich podrizene ne - jako `account = :account OR account.parent = :account`
	$firma = new TestAccount('Firma');
	$pobocka = new TestAccount('Pobocka');
	$firma->addSubaccount($pobocka);
	$pobocka->addSubaccount(new TestAccount('Poducet pobocky'));
	$identity = new TestIdentity()->setSelectedAccount($firma);
	[$query, $qb] = applyFilter(BaseQuery::ACCOUNT_FILTER, new TestSecurityUser(identity: $identity));

	Assert::same(['e.account'], $query->joins);
	Assert::same('e.account IN (:account)', (string) $qb->getDQLPart('where'));
	Assert::same([$firma, $pobocka], $qb->getParameter('account')->getValue());
});


test('single-tenant: uctovy filtr ucet z doby pred prepnutim ignoruje', function () {
	$identity = new TestIdentity()->setSelectedAccount(new TestAccount('Firma'));
	[$query, $qb] = applyFilter(BaseQuery::ACCOUNT_FILTER, new TestSecurityUser(identity: $identity, isMultiTenant: false));

	Assert::same([], $query->joins);
	Assert::null($qb->getDQLPart('where'));
});
