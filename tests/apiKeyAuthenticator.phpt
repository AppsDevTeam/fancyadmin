<?php

declare(strict_types=1);

use ADT\FancyAdmin\DI\FancyAdminExtension;
use ADT\FancyAdmin\Model\Queries\Abstract\BaseQuery;
use ADT\FancyAdmin\Model\Security\ApiKeyAuthenticator;
use ADT\FancyAdmin\Model\Security\ApiKeyHasher;
use ADT\FancyAdmin\Tests\Fixtures\Queries\OrderQuery;
use ADT\FancyAdmin\Tests\Fixtures\TestAccount;
use ADT\FancyAdmin\Tests\Fixtures\TestApiKey;
use ADT\FancyAdmin\Tests\Fixtures\TestApiKeyQueryFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use Doctrine\ORM\QueryBuilder;
use Nette\Application\Application;
use Nette\DI\Compiler;
use Nette\Http\Request as HttpRequest;
use Nette\Http\UrlScript;
use Nette\Schema\Processor;
use Nette\Schema\ValidationException;
use Tester\Assert;

/**
 * Overeni API klice pred routingem (Application::$onStartup).
 *
 * Routing prevadi ID z URL na entitu pres query objekty drive, nez se spusti presenter -
 * klic proto musi byt v SecurityUser uz tehdy, jinak filtr uctu neomezi nic.
 */

require __DIR__ . '/bootstrap.php';

const AUTH_KEY = 'firma-key';

const AUTH_COLORS = [
	'backgroundColor' => '#fff', 'dashboardAccentColor' => '#fff', 'primaryColor' => '#fff',
	'primaryColorDark' => '#fff', 'primaryColorDark20' => '#fff', 'secondaryColor' => '#fff',
	'secondaryColorDark' => '#fff', 'secondaryColorDarker' => '#fff', 'ternaryColor' => '#fff',
	'ternaryTextColor' => '#fff', 'loginBackground' => '#fff', 'loginInputTextColor' => '#fff',
	'loginBackgroundInput' => '#fff', 'loginBackgroundInputFocus' => '#fff', 'inputBorder' => '#fff',
	'inputFocusBorder' => '#fff', 'inputFocusBackground' => '#fff',
];

/** @return array{0: ApiKeyAuthenticator, 1: TestSecurityUser, 2: TestApiKeyQueryFactory, 3: TestAccount} */
function createAuthenticator(string $path, array $headers = ['X-Api-Key' => AUTH_KEY]): array
{
	$account = new TestAccount('Firma');
	$factory = new TestApiKeyQueryFactory([new TestApiKey('firma')->setKey(ApiKeyHasher::hash(AUTH_KEY))->setAccount($account)]);
	$securityUser = new TestSecurityUser(isLoggedIn: false);
	$httpRequest = new HttpRequest(new UrlScript('https://example.com' . $path), headers: $headers);

	return [new ApiKeyAuthenticator('/api/', 'X-Api-Key', $factory, $securityUser, $httpRequest), $securityUser, $factory, $account];
}

function createApiKeysExtension(array $apiKeys): FancyAdminExtension
{
	$extension = new FancyAdminExtension();
	$extension->setCompiler(new Compiler(), 'fancyadmin');
	$extension->setConfig(new Processor()->process(
		$extension->getConfigSchema(),
		['locksDir' => '/var/lock', 'colors' => AUTH_COLORS, 'apiKeys' => $apiKeys],
	));

	return $extension;
}

function invokePrivate(FancyAdminExtension $extension, string $method): void
{
	new ReflectionMethod($extension, $method)->invoke($extension);
}

test('mimo cestu API se klic neoveruje', function () {
	[$authenticator, $securityUser, $factory] = createAuthenticator('/admin/orders/1');
	$authenticator->onStartup();

	Assert::false($authenticator->isApiRequest());
	Assert::null($securityUser->apiKey);
	Assert::null($factory->lastQuery);
});

test('na ceste API se klic overi pred routingem a filtr uctu uz plati', function () {
	[$authenticator, $securityUser, , $account] = createAuthenticator('/api/orders/123');
	$authenticator->onStartup();

	Assert::same('firma', $securityUser->apiKey?->getName());

	// stejny dotaz, jaky routing pouzije na prevod ID z URL na entitu
	$query = new OrderQuery();
	$query->setSecurityUser($securityUser);
	$query->init();
	($query->filter[BaseQuery::ACCOUNT_FILTER])(new ReflectionClass(QueryBuilder::class)->newInstanceWithoutConstructor());
	Assert::same([$account], $query->accountFilterCalls);
});

test('klic se v pozadavku hleda jen jednou', function () {
	[$authenticator, , $factory] = createAuthenticator('/api/orders');
	$authenticator->onStartup();
	$query = $factory->lastQuery;

	Assert::same('firma', $authenticator->authenticate()?->getName());
	Assert::same($query, $factory->lastQuery);
});

test('neplatny klic SecurityUser nenastavi', function () {
	[$authenticator, $securityUser] = createAuthenticator('/api/orders', ['X-Api-Key' => 'nesmysl']);
	$authenticator->onStartup();

	Assert::null($authenticator->authenticate());
	Assert::null($securityUser->apiKey);
});

test('konfigurace: bez pathPrefix se overovani neregistruje', function () {
	$extension = createApiKeysExtension([]);
	$extension->getContainerBuilder()->addDefinition('application')->setType(Application::class);
	invokePrivate($extension, 'loadApiKeyConfiguration');
	invokePrivate($extension, 'wireApiKeyAuthenticator');

	Assert::false($extension->getContainerBuilder()->hasDefinition('fancyadmin.apiKeyAuthenticator'));
	Assert::same([], $extension->getContainerBuilder()->getDefinition('application')->getSetup());
});

test('konfigurace: s pathPrefix se klic overi v Application::$onStartup', function () {
	$extension = createApiKeysExtension(['pathPrefix' => '/api/', 'header' => 'Authorization-Key']);
	$builder = $extension->getContainerBuilder();
	$builder->addDefinition('application')->setType(Application::class);
	invokePrivate($extension, 'loadApiKeyConfiguration');
	invokePrivate($extension, 'wireApiKeyAuthenticator');

	$arguments = $builder->getDefinition('fancyadmin.apiKeyAuthenticator')->getFactory()->arguments;
	Assert::same(['pathPrefix' => '/api/', 'header' => 'Authorization-Key'], $arguments);

	$setup = $builder->getDefinition('application')->getSetup();
	Assert::count(1, $setup);
	Assert::same('$onStartup[]', $setup[0]->getEntity()[1]);
	Assert::same([['@fancyadmin.apiKeyAuthenticator', 'onStartup']], $setup[0]->arguments);
});

test('konfigurace: pathPrefix musi byt cesta od korene', function () {
	Assert::exception(fn () => createApiKeysExtension(['pathPrefix' => 'api/']), ValidationException::class);
});
