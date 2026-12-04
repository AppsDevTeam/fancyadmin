<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Entities\Enums\AclResourceNameEnum;
use ADT\FancyAdmin\Model\Entities\Traits\UpdatedByInterface;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestAccount;
use ADT\FancyAdmin\Tests\Fixtures\TestAccountFieldListener;
use ADT\FancyAdmin\Tests\Fixtures\TestAclResource;
use ADT\FancyAdmin\Tests\Fixtures\TestAclRole;
use ADT\FancyAdmin\Tests\Fixtures\TestAppIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestAppSecurityUser;
use ADT\FancyAdmin\Tests\Fixtures\TestCreatedByEntity;
use ADT\FancyAdmin\Tests\Fixtures\TestCreatedByListener;
use ADT\FancyAdmin\Tests\Fixtures\TestEntityManager;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestProfile;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use ADT\FancyAdmin\Tests\Fixtures\TestSelectAccountListener;
use ADT\FancyAdmin\Tests\Fixtures\TestTimestampedEntity;
use ADT\FancyAdmin\Tests\Fixtures\TestUnitOfWork;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Tester\Assert;

/**
 * Doctrine posluchace dodavane balickem.
 */

require __DIR__ . '/bootstrap.php';


function prePersist(object $entity): PrePersistEventArgs
{
	return new PrePersistEventArgs($entity, new TestEntityManager());
}

function preUpdate(object $entity): PreUpdateEventArgs
{
	$changeSet = [];

	return new PreUpdateEventArgs($entity, new TestEntityManager(), $changeSet);
}


test('posluchac autorstvi se veze na persist i update', function () {
	$listener = new TestCreatedByListener(new TestAppSecurityUser());

	Assert::same([Events::prePersist, Events::preUpdate], $listener->getSubscribedEvents());
});


test('autor se doplni prihlasenemu uzivateli', function () {
	$identity = new TestAppIdentity();
	$listener = new TestCreatedByListener(new TestAppSecurityUser($identity));
	$entity = new TestTimestampedEntity();

	$listener->prePersistCallback(prePersist($entity));

	Assert::same($identity, $entity->getCreatedBy());
});


test('neprihlasenemu uzivateli se nepovinny autor nedoplnuje', function () {
	$listener = new TestCreatedByListener(new TestAppSecurityUser(isLoggedIn: false));
	$entity = new TestTimestampedEntity();

	$listener->prePersistCallback(prePersist($entity));

	Assert::null($entity->getCreatedBy());
});


test('u povinneho autora se identita doplnuje vzdy', function () {
	// Entita s traitou CreatedBy sloupec nesmi mit prazdny, takze se nastavuje
	// i bez prihlaseneho uzivatele - a bez nej to skonci chybou uz tady, ne az v databazi.
	$identity = new TestAppIdentity();
	$listener = new TestCreatedByListener(new TestAppSecurityUser($identity, isLoggedIn: false));
	$entity = new TestCreatedByEntity();

	$listener->prePersistCallback(prePersist($entity));

	Assert::same($identity, $entity->getCreatedBy());
});


test('entita bez rozhrani pro autorstvi se preskoci', function () {
	$listener = new TestCreatedByListener(new TestAppSecurityUser(new TestAppIdentity()));

	Assert::noError(fn() => $listener->prePersistCallback(prePersist(new TestAccount('Firma'))));
});


test('autor zmeny se doplni pri update', function () {
	$identity = new TestAppIdentity();
	$entity = new TestCreatedByEntity();
	$listener = new TestCreatedByListener(new TestAppSecurityUser($identity));

	$listener->preUpdateCallback(preUpdate($entity));

	Assert::same($identity, $entity->getUpdatedBy());
});


test('autor zmeny se prepise pri kazde dalsi zmene', function () {
	$prvni = new TestAppIdentity();
	$druhy = new TestAppIdentity();
	$entity = new TestCreatedByEntity();

	new TestCreatedByListener(new TestAppSecurityUser($prvni))->preUpdateCallback(preUpdate($entity));
	new TestCreatedByListener(new TestAppSecurityUser($druhy))->preUpdateCallback(preUpdate($entity));

	Assert::same($druhy, $entity->getUpdatedBy());
});


test('bez prihlaseneho uzivatele se autor zmeny vyprazdni', function () {
	// Sloupec je nullable, takze zmena z konzole nebo z fronty zustane bez autora.
	$entity = new TestCreatedByEntity()->setUpdatedBy(new TestAppIdentity());
	$listener = new TestCreatedByListener(new TestAppSecurityUser(isLoggedIn: false));

	$listener->preUpdateCallback(preUpdate($entity));

	Assert::null($entity->getUpdatedBy());
});


test('entita bez rozhrani pro autora zmeny se preskoci', function () {
	// Rozhrani se musi hledat ve spravnem namespace - bez use by se nazev vyhodnotil
	// v ADT\FancyAdmin\Model\Listeners a podminka by byla vzdy nepravdiva.
	Assert::true(interface_exists(UpdatedByInterface::class));
	Assert::false(interface_exists('ADT\FancyAdmin\Model\Listeners\UpdatedByInterface'));

	$listener = new TestCreatedByListener(new TestAppSecurityUser(new TestAppIdentity()));

	Assert::noError(fn() => $listener->preUpdateCallback(preUpdate(new TestAccount('Firma'))));
});


test('posluchac uctu se veze jen na persist', function () {
	$listener = new TestAccountFieldListener(new TestSecurityUser());

	Assert::same([Events::prePersist], $listener->getSubscribedEvents());
});


test('bez prihlaseneho uzivatele se ucet nedoplnuje', function () {
	$listener = new TestAccountFieldListener(new TestSecurityUser(isLoggedIn: false));

	Assert::noError(fn() => $listener->prePersistCallback(prePersist(new TestAccount('Firma'))));
});


test('entita bez setAccount() se preskoci', function () {
	$listener = new TestAccountFieldListener(new TestSecurityUser(identity: new TestIdentity()));

	Assert::noError(fn() => $listener->prePersistCallback(prePersist(new TestTimestampedEntity())));
});


test('posluchac vyberu uctu se veze na onFlush', function () {
	$listener = new TestSelectAccountListener(new TestSecurityUser(), FancyAdminFactory::create());

	Assert::same([Events::onFlush], $listener->getSubscribedEvents());
});


test('single-tenant ucet nevybira', function () {
	// Jinak by identite s profilem pri kazdem flushi ucet znovu nastavil. Testovaci
	// EntityManager nema UnitOfWork, takze se pozna, jestli se posluchac dostal ke zmenam.
	$identity = new TestIdentity();
	$args = new OnFlushEventArgs(new TestEntityManager());

	$singleTenant = new TestSelectAccountListener(new TestSecurityUser(identity: $identity), FancyAdminFactory::create(['multiTenant' => false]));
	Assert::noError(fn() => $singleTenant->onFlushCallback($args));
	Assert::same([], $singleTenant->entitiesToRecompute);

	$multiTenant = new TestSelectAccountListener(new TestSecurityUser(identity: $identity), FancyAdminFactory::create());
	Assert::exception(fn() => $multiTenant->onFlushCallback($args), Exception::class, 'TestEntityManager: UnitOfWork nenastaven%a%');
});


test('novy uzivatel s profilem dostane vybrany ucet (identita jeste bez id)', function () {
	// Uživatel přidaný v portálu klienta: identita i profil jsou při flushi teprve naplánované
	// k vložení, id ještě nemají (null jako klíč pole PHP 8.5 hlásí jako deprecated).
	$admin = new TestIdentity();
	$identity = new TestIdentity();
	$account = new TestAccount('Klient');
	$profile = new TestProfile($identity, $account);
	$em = new TestEntityManager();
	$em->unitOfWork = TestUnitOfWork::create(insertions: [$identity, $profile]);

	$listener = new TestSelectAccountListener(new TestSecurityUser(identity: $admin), FancyAdminFactory::create());
	$listener->onFlushCallback(new OnFlushEventArgs($em));

	Assert::same($account, $identity->getSelectedAccount());
	Assert::same([$identity], $listener->entitiesToRecompute);
});


test('vybira se prvni aktivni profil identity', function () {
	$listener = new TestSelectAccountListener(new TestSecurityUser(), FancyAdminFactory::create());
	$identity = new TestIdentity();
	$neaktivni = new TestProfile($identity, new TestAccount('Neaktivni'))->setIsActive(false);
	$aktivni = new TestProfile($identity, new TestAccount('Aktivni'));

	$method = new ReflectionMethod($listener, 'getFirstActiveProfile');

	Assert::same($aktivni, $method->invoke($listener, $identity));

	$aktivni->setIsActive(false);
	Assert::null($method->invoke($listener, $identity));
});


test('identita bez profilu zadny aktivni profil nema', function () {
	$listener = new TestSelectAccountListener(new TestSecurityUser(), FancyAdminFactory::create());

	Assert::null(new ReflectionMethod($listener, 'getFirstActiveProfile')->invoke($listener, new TestIdentity()));
});


/**
 * Flush s danymi zmenami - posluchac vyberu uctu se jen pta UnitOfWork, co se uklada a maze.
 *
 * @param list<object> $updates
 * @param list<object> $insertions
 * @param list<object> $deletions
 */
function flushSelectAccount(array $updates = [], array $insertions = [], array $deletions = [], array $allowedResources = []): TestSelectAccountListener
{
	$listener = new TestSelectAccountListener(new TestSecurityUser($allowedResources, identity: new TestIdentity()), FancyAdminFactory::create());
	$em = new TestEntityManager();
	$em->unitOfWork = TestUnitOfWork::create($insertions, $updates, $deletions);

	$listener->onFlushCallback(new OnFlushEventArgs($em));

	return $listener;
}


test('nove identity bez id dostanou kazda ucet sveho profilu', function () {
	// Nova identita id nema - jako klic pole ho PHP 8.5 nepusti a dve nove identity
	// by se pod jednim klicem prepsaly
	$prvni = new TestIdentity();
	$druha = new TestIdentity();
	$prvniUcet = new TestAccount('Prvni');
	$druhyUcet = new TestAccount('Druhy');
	$prvniProfil = new TestProfile($prvni, $prvniUcet);
	$druhyProfil = new TestProfile($druha, $druhyUcet);

	$listener = flushSelectAccount(insertions: [$prvni, $prvniProfil, $druha, $druhyProfil]);

	Assert::same($prvniUcet, $prvni->getSelectedAccount());
	Assert::same($druhyUcet, $druha->getSelectedAccount());
	Assert::same([$prvni, $druha], $listener->entitiesToRecompute);
});


test('deaktivace profilu prepne vybrany ucet na ucet s aktivnim profilem', function () {
	$identity = new TestIdentity()->setId(1);
	$vlastni = new TestAccount('Vlastni');
	$vyrazen = new TestAccount('Vyrazen');
	new TestProfile($identity, $vlastni);
	$profil = new TestProfile($identity, $vyrazen);
	$identity->setSelectedAccount($vyrazen);

	$profil->setIsActive(false);
	$listener = flushSelectAccount(updates: [$profil]);

	Assert::same($vlastni, $identity->getSelectedAccount());
	Assert::same([$identity], $listener->entitiesToRecompute);
});


test('smazani profilu prepne vybrany ucet, i kdyz profil v kolekci identity zustal', function () {
	$identity = new TestIdentity()->setId(1);
	$vlastni = new TestAccount('Vlastni');
	$smazany = new TestAccount('Smazany');
	$profil = new TestProfile($identity, $smazany);
	new TestProfile($identity, $vlastni);
	$identity->setSelectedAccount($smazany);

	flushSelectAccount(deletions: [$profil]);

	Assert::same($vlastni, $identity->getSelectedAccount());
});


test('bez dalsiho aktivniho profilu zustane identita bez vybraneho uctu', function () {
	$identity = new TestIdentity()->setId(1);
	$account = new TestAccount('Firma');
	$profil = new TestProfile($identity, $account);
	$identity->setSelectedAccount($account);

	$profil->setIsActive(false);
	flushSelectAccount(updates: [$profil]);

	Assert::null($identity->getSelectedAccount());
});


test('vybrany ucet s aktivnim profilem na nem nebo na nadrazenem uctu zustava', function () {
	$identity = new TestIdentity()->setId(1);
	$holding = new TestAccount('Holding');
	$pobocka = new TestAccount('Pobocka');
	$holding->addSubaccount($pobocka);
	new TestProfile($identity, new TestAccount('Prvni'));
	new TestProfile($identity, $holding);
	$identity->setSelectedAccount($pobocka);

	$listener = flushSelectAccount(updates: [$identity]);

	Assert::same($pobocka, $identity->getSelectedAccount());
	Assert::same([], $listener->entitiesToRecompute);
});


test('deaktivovany profil primo na uctu ma prednost pred aktivnim profilem nadrazeneho uctu', function () {
	// Stejne jako Identity::getRoles() - s pobockou by identita roli nemela
	$identity = new TestIdentity()->setId(1);
	$holding = new TestAccount('Holding');
	$pobocka = new TestAccount('Pobocka');
	$holding->addSubaccount($pobocka);
	new TestProfile($identity, $holding);
	$profil = new TestProfile($identity, $pobocka)->setIsActive(false);
	$identity->setSelectedAccount($pobocka);

	flushSelectAccount(updates: [$profil]);

	Assert::same($holding, $identity->getSelectedAccount());
});


test('identite s pravem na vsechny ucty se vybrany ucet nemeni', function () {
	$identity = new TestIdentity()->setId(1)->addRole(
		new TestAclRole('podpora')->allowResource(new TestAclResource(AclResourceNameEnum::FULL_DATA->value)),
	);
	$cizi = new TestAccount('Cizi');
	$identity->setSelectedAccount($cizi);

	$listener = flushSelectAccount(updates: [$identity]);

	Assert::same($cizi, $identity->getSelectedAccount());
	Assert::same([], $listener->entitiesToRecompute);
});


test('mazana identita se preskoci', function () {
	$identity = new TestIdentity()->setId(1);
	$account = new TestAccount('Firma');
	$profil = new TestProfile($identity, $account);
	$identity->setSelectedAccount($account);

	$listener = flushSelectAccount(deletions: [$profil, $identity]);

	Assert::same($account, $identity->getSelectedAccount());
	Assert::same([], $listener->entitiesToRecompute);
});
