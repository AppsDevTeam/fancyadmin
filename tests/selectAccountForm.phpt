<?php

declare(strict_types=1);

use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestAccount;
use ADT\FancyAdmin\Tests\Fixtures\TestAccountQueryFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestEntityManager;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestProfile;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use ADT\FancyAdmin\UI\Components\Forms\SelectAccount\SelectAccountFormTrait;
use Nette\Application\ForbiddenRequestException;
use Nette\Application\UI\Control;
use Tester\Assert;

/**
 * Prepinac uctu - ulozi jen ucet, na ktery identita smi, stejne jako ucet z adresy.
 *
 * Backoffice nabizi vsechny ucty a hodnotu jde odeslat i rucne, ulozeni bez kontroly by
 * identite nechalo ucet, na kterem nema aktivni profil.
 */

require __DIR__ . '/bootstrap.php';


class TestSelectAccountForm extends Control
{
	use SelectAccountFormTrait;

	/** @param list<TestAccount> $accounts */
	public function __construct(TestIdentity $identity, array $accounts, public readonly TestEntityManager $em)
	{
		$this->_fancyAdmin = FancyAdminFactory::create();
		$this->_securityUser = new TestSecurityUser(identity: $identity);
		$this->_accountQueryFactory = new TestAccountQueryFactory($accounts);
		$this->_em = $em;
	}
}


test('ucet, na kterem identita nema aktivni profil, prepinac neulozi', function () {
	$identity = new TestIdentity();
	$vlastni = new TestAccount('Vlastni')->setId(1);
	$vyrazen = new TestAccount('Vyrazen')->setId(2);
	$cizi = new TestAccount('Cizi')->setId(3);
	new TestProfile($identity, $vlastni);
	new TestProfile($identity, $vyrazen)->setIsActive(false);
	$identity->setSelectedAccount($vlastni);
	$form = new TestSelectAccountForm($identity, [$vlastni, $vyrazen, $cizi], new TestEntityManager());

	Assert::exception(fn() => $form->processForm(['account' => 2]), ForbiddenRequestException::class);
	Assert::exception(fn() => $form->processForm(['account' => 3]), ForbiddenRequestException::class);
	Assert::same($vlastni, $identity->getSelectedAccount());
	Assert::same(0, $form->em->flushCount);
});
