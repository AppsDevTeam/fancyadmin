<?php

declare(strict_types=1);

use ADT\DoctrineAuthenticator\DoctrineAuthenticator;
use ADT\FancyAdmin\DI\FancyAdminExtension;
use ADT\FancyAdmin\Model\Security\TrustedDevice;
use Nette\DI\Compiler;
use Nette\DI\ContainerBuilder;
use Nette\DI\Definitions\Statement;
use Nette\Schema\Processor;
use Nette\Schema\ValidationException;
use Tester\Assert;

/**
 * Brzda prihlasovani a zamceni uctu z configu fancyadminu (README 33).
 *
 * Bez loginProtection.maxAttempts se autentizatoru nesmi nic pridat: projekty, ktere si brzdu
 * nastavuji v neonu samy (nebo ji nemaji), se po aktualizaci nesmi chovat jinak.
 */

require __DIR__ . '/bootstrap.php';


abstract class LoginProtectionAuthenticator extends DoctrineAuthenticator
{
}

function processLoginProtection(array $loginProtection = []): object
{
	return new Processor()->process(new FancyAdminExtension()->getConfigSchema(), [
		'locksDir' => '/var/lock',
		'colors' => array_fill_keys([
			'backgroundColor', 'dashboardAccentColor', 'primaryColor', 'primaryColorDark', 'primaryColorDark20',
			'secondaryColor', 'secondaryColorDark', 'secondaryColorDarker', 'ternaryColor', 'ternaryTextColor',
			'loginBackground', 'loginInputTextColor', 'loginBackgroundInput', 'loginBackgroundInputFocus',
			'inputBorder', 'inputFocusBorder', 'inputFocusBackground',
		], '#000000'),
		'loginProtection' => $loginProtection,
	]);
}

/** @return array<string, list<array>> setup autentizatoru: metoda => argumenty */
function wireLoginProtection(array $loginProtection, bool $withAuthenticator = true): array
{
	$builder = new ContainerBuilder();
	if ($withAuthenticator) {
		$builder->addDefinition('authenticator')->setType(LoginProtectionAuthenticator::class);
	}

	$extension = new FancyAdminExtension();
	$extension->setCompiler(new Compiler($builder), 'fancyadmin');
	new ReflectionProperty($extension, 'config')->setValue($extension, processLoginProtection($loginProtection));
	new ReflectionMethod($extension, 'wireLoginProtection')->invoke($extension, $builder);

	if (!$withAuthenticator) {
		return [];
	}

	$setup = [];
	foreach ($builder->getDefinition('authenticator')->getSetup() as $statement) {
		$entity = $statement->getEntity();
		$setup[is_array($entity) ? $entity[1] : $entity][] = $statement->arguments;
	}

	return $setup;
}


test('vychozi stav brzdu nenastavuje', function () {
	$config = processLoginProtection();

	Assert::null($config->loginProtection->maxAttempts);
	Assert::same('-30 minutes', $config->loginProtection->window);
	Assert::null($config->loginProtection->maxAccountAttempts);
	Assert::null($config->loginProtection->maxSprayedAccounts);
	Assert::same(4, $config->loginProtection->trustedMultiplier);
	Assert::same('-30 days', $config->loginProtection->trustedPeriod);
	Assert::true($config->loginProtection->trustedDevice);
	Assert::true($config->loginProtection->notifyOnLock);

	Assert::same([], wireLoginProtection([]));
	// bez autentizatoru je vypnuta brzda v poradku, neni co nastavovat
	Assert::noError(fn() => wireLoginProtection([], withAuthenticator: false));
});


test('okna jsou casy do minulosti a limity kladne', function () {
	Assert::exception(fn() => processLoginProtection(['window' => '30 minutes']), ValidationException::class);
	Assert::exception(fn() => processLoginProtection(['trustedPeriod' => '+30 days']), ValidationException::class);
	Assert::exception(fn() => processLoginProtection(['maxAttempts' => 0]), ValidationException::class);
	Assert::exception(fn() => processLoginProtection(['maxAccountAttempts' => 0]), ValidationException::class);
	Assert::exception(fn() => processLoginProtection(['trustedMultiplier' => 0]), ValidationException::class);
	Assert::exception(fn() => processLoginProtection(['unknown' => 1]), ValidationException::class);
});


test('zapnuta brzda nastavi autentizator, zarizeni i e-mail pri zamceni', function () {
	$setup = wireLoginProtection([
		'maxAttempts' => 5,
		'maxAccountAttempts' => 10,
		'maxSprayedAccounts' => 20,
	]);

	Assert::same([[
		'maxAttempts' => 5,
		'timeout' => '-30 minutes',
		'maxAccountAttempts' => 10,
		'maxSprayedAccounts' => 20,
		'trustedIpMultiplier' => 4,
		'trustedIpPeriod' => '-30 days',
	]], $setup['setLoginAttemptProtection']);

	Assert::equal([[new Statement('Closure::fromCallable', [TrustedDevice::class . '::resolve'])]], $setup['setTrustedDeviceResolver']);
	Assert::same([[['@fancyadmin.accountLockedNotifier', 'notify']]], $setup['$onAccountLocked[]']);
});


test('zarizeni a e-mail jdou vypnout', function () {
	$setup = wireLoginProtection(['maxAttempts' => 5, 'trustedDevice' => false, 'notifyOnLock' => false]);

	Assert::same(['setLoginAttemptProtection'], array_keys($setup));
});


test('zapnuta brzda bez autentizatoru z doctrine-authenticatoru je chyba', function () {
	Assert::exception(
		fn() => wireLoginProtection(['maxAttempts' => 5], withAuthenticator: false),
		RuntimeException::class,
		'%a%loginProtection.maxAttempts%a%',
	);
});
