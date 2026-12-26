<?php

declare(strict_types=1);

use ADT\FancyAdmin\Core\FancyAdminRouter;
use ADT\FancyAdmin\Model\UrlIdentifier;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestAccount;
use ADT\FancyAdmin\Tests\Fixtures\TestAccountQueryFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestEntityManager;
use ADT\FancyAdmin\Tests\Fixtures\TestNumberedAccount;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Tester\Assert;

/**
 * Identifikatory v adresach (UrlIdentifiable): entita je v adrese pod svym sloupcem, v kodu zustava id. Bez rozhrani
 * nebo s prazdnym sloupcem je v adrese id.
 */

require __DIR__ . '/bootstrap.php';


function identifierRouter(array $accounts): FancyAdminRouter
{
	return new FancyAdminRouter(
		FancyAdminFactory::create(),
		new TestSecurityUser(isLoggedIn: false),
		new TestEntityManager(),
		new TestAccountQueryFactory($accounts),
	);
}

function matchUrl(FancyAdminRouter $router, string $path): ?array
{
	return $router->getRouteList()->match(new Request(new UrlScript('https://admin.example.com' . $path)));
}

function urlOf(FancyAdminRouter $router, string $presenter, array $params): ?string
{
	return $router->getRouteList()->constructUrl(['presenter' => $presenter] + $params + ['action' => 'default'], new UrlScript('https://admin.example.com/'));
}


test('identifikator entity: sloupec, jinak id', function () {
	Assert::same('4839201746', UrlIdentifier::of(new TestNumberedAccount(6, '4839201746')));
	Assert::same('6', UrlIdentifier::of(new TestNumberedAccount(6, null)));
	Assert::same('6', UrlIdentifier::of(new TestAccount()->setId(6)));
});


test('ucet je v adrese pod svym sloupcem a v parametrech jako id', function () {
	$router = identifierRouter([new TestNumberedAccount(6, '4839201746')]);

	Assert::same('https://admin.example.com/4839201746/apps', urlOf($router, 'PortalCustomer:Apps', ['selectedAccount' => 6]));
	Assert::same(6, matchUrl($router, '/4839201746/apps')['selectedAccount']);
	Assert::notSame('PortalCustomer:Apps', matchUrl($router, '/6/apps')['presenter'] ?? null, 'id uctu s identifikatorem neplati');
});


test('identifikator muze byt i text a nezakryje backoffice', function () {
	$router = identifierRouter([new TestNumberedAccount(6, 'apps-dev-team')]);

	Assert::same('https://admin.example.com/apps-dev-team/apps', urlOf($router, 'PortalCustomer:Apps', ['selectedAccount' => 6]));
	Assert::same(6, matchUrl($router, '/apps-dev-team/apps')['selectedAccount']);
	Assert::same('PortalBackoffice:Users', matchUrl($router, '/users/5')['presenter']);
});


test('ucet s prazdnym sloupcem ma v adrese id', function () {
	$router = identifierRouter([new TestNumberedAccount(6, null)]);

	Assert::same('https://admin.example.com/6/apps', urlOf($router, 'PortalCustomer:Apps', ['selectedAccount' => 6]));
	Assert::same(6, matchUrl($router, '/6/apps')['selectedAccount']);
});


test('ucet bez rozhrani ma v adrese id a nic se nehleda', function () {
	$router = identifierRouter([new TestAccount()->setId(6)]);

	Assert::same('https://admin.example.com/7/apps', urlOf($router, 'PortalCustomer:Apps', ['selectedAccount' => 7]));
	Assert::same(7, matchUrl($router, '/7/apps')['selectedAccount']);
	Assert::notSame('PortalCustomer:Apps', matchUrl($router, '/firma/apps')['presenter'] ?? null);
});


test('mimo zakaznickou cast je identifikator i v query stringu', function () {
	$router = identifierRouter([new TestNumberedAccount(6, '4839201746')]);

	Assert::same('https://admin.example.com/users?selectedAccount=4839201746', urlOf($router, 'PortalBackoffice:Users', ['selectedAccount' => 6]));
	$match = fn(string $account) => $router->getRouteList()->match(new Request(new UrlScript('https://admin.example.com/users?selectedAccount=' . $account)));
	Assert::same(6, $match('4839201746')['selectedAccount']);
	Assert::null($match('6'));
});


test('projekt prida routu pro entitu s textovym identifikatorem', function () {
	$router = identifierRouter([new TestNumberedAccount(6, '4839201746')]);
	$router->getCustomerRouteList()->addRoute('apps/<id ' . UrlIdentifier::PATTERN . '>/<action>', ['presenter' => 'Apps']);

	$url = urlOf($router, 'PortalCustomer:Apps', ['selectedAccount' => 6, 'id' => 'drescher-cz', 'action' => 'accessLogs']);
	Assert::same('https://admin.example.com/4839201746/apps/drescher-cz/access-logs', $url);
	$params = matchUrl($router, '/4839201746/apps/drescher-cz/access-logs');
	Assert::same(['PortalCustomer:Apps', 'drescher-cz', 'accessLogs'], [$params['presenter'], $params['id'], $params['action']]);
	Assert::same('new', matchUrl($router, '/4839201746/apps/new')['action']);
});
