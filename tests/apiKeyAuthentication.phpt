<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Security\ApiKeyAuthenticator;
use ADT\FancyAdmin\Model\Security\ApiKeyHasher;
use ADT\FancyAdmin\Model\Security\RequiresApiScope;
use ADT\FancyAdmin\Tests\Fixtures\TestAccount;
use ADT\FancyAdmin\Tests\Fixtures\TestApiKey;
use ADT\FancyAdmin\Tests\Fixtures\TestApiKeyQuery;
use ADT\FancyAdmin\Tests\Fixtures\TestApiKeyQueryFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestApiKeyScope;
use ADT\FancyAdmin\Tests\Fixtures\TestHttpResponse;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use ADT\FancyAdmin\UI\Presenters\Api\ApiKeyAuthentication;
use Nette\Application\Request;
use Nette\Application\Responses\JsonResponse;
use Nette\Application\UI\Presenter;
use Nette\Http\Request as HttpRequest;
use Nette\Http\UrlScript;
use Tester\Assert;

/**
 * Presenter API chraneny API klicem (ApiKeyAuthentication) a opravneni z #[RequiresApiScope].
 *
 * Bez platneho klice je 401, klic bez opravneni akce dostane 403 - drive, nez se akce zavola.
 */

require __DIR__ . '/bootstrap.php';

const READ_KEY = 'read-key';
const WRITE_KEY = 'write-key';
const FULL_KEY = 'full-key';
const ACCOUNT_KEY = 'account-key';

class ApiTestPresenter extends Presenter
{
	use ApiKeyAuthentication;

	public function actionRead(): void
	{
		$this->sendJson(['key' => $this->getApiKey()->getName()]);
	}

	#[RequiresApiScope(TestApiKeyScope::CatalogWrite)]
	public function actionWrite(): void
	{
		$this->sendJson(['written' => true]);
	}

	#[RequiresApiScope(TestApiKeyScope::CatalogWrite, TestApiKeyScope::OrdersRead)]
	public function actionBoth(): void
	{
		$this->sendJson(['both' => true]);
	}

	public function actionAccount(): void
	{
		$query = $this->restrictToApiKeyAccount(new TestApiKeyQuery());
		$this->sendJson(['securityFilterDisabled' => $query->securityFilterDisabled, 'account' => $query->restrictedAccount?->getName()]);
	}
}

#[RequiresApiScope(TestApiKeyScope::OrdersRead)]
class ApiOrdersTestPresenter extends ApiTestPresenter
{
}

final class ApiOrdersChildTestPresenter extends ApiOrdersTestPresenter
{
}

function apiKeys(): TestApiKeyQueryFactory
{
	return new TestApiKeyQueryFactory([
		new TestApiKey('jen cteni')->setKey(ApiKeyHasher::hash(READ_KEY)),
		new TestApiKey('zapis')->setKey(ApiKeyHasher::hash(WRITE_KEY))->setScopes([TestApiKeyScope::CatalogWrite]),
		new TestApiKey('vse')->setKey(ApiKeyHasher::hash(FULL_KEY))->setScopes(TestApiKeyScope::cases()),
		new TestApiKey('firma')->setKey(ApiKeyHasher::hash(ACCOUNT_KEY))->setAccount(new TestAccount('Firma')),
	]);
}

/**
 * @param class-string<ApiTestPresenter> $class
 * @return array{0: array<string, mixed>, 1: TestHttpResponse, 2: TestSecurityUser}
 */
function runApi(string $action, array $headers = [], string $class = ApiTestPresenter::class, ?TestApiKeyQueryFactory $factory = null, string $header = 'X-Api-Key', string $path = '/api/test'): array
{
	$httpRequest = new HttpRequest(new UrlScript('https://example.com' . $path), headers: $headers);
	$httpResponse = new TestHttpResponse();
	$securityUser = new TestSecurityUser(isLoggedIn: false);
	$presenter = new $class();
	$presenter->injectPrimary($httpRequest, $httpResponse);
	new ReflectionProperty($presenter, '_apiKeyAuthenticator')->setValue($presenter, new ApiKeyAuthenticator('/api/', $header, $factory ?? apiKeys(), $securityUser, $httpRequest));
	$presenter->autoCanonicalize = false;

	$response = $presenter->run(new Request('Api', 'GET', ['action' => $action]));
	Assert::type(JsonResponse::class, $response);

	return [$response->getPayload(), $httpResponse, $securityUser];
}

function assertDenied(int $code, string $action, array $headers = [], string $class = ApiTestPresenter::class): TestHttpResponse
{
	[$payload, $httpResponse, $securityUser] = runApi($action, $headers, $class);
	Assert::same($code, $httpResponse->getCode());
	Assert::type('string', $payload['error']);
	if ($code === 401) {
		Assert::null($securityUser->apiKey);
	}

	return $httpResponse;
}

test('bez klice je 401 s hlavickou WWW-Authenticate', function () {
	$httpResponse = assertDenied(401, 'read');
	Assert::same('ApiKey header="X-Api-Key"', $httpResponse->headers['WWW-Authenticate']);

	assertDenied(401, 'read', ['X-Api-Key' => '  ']);
});

test('neznamy klic je 401', function () {
	assertDenied(401, 'read', ['X-Api-Key' => 'nesmysl']);
});

test('platny klic projde a presenter ho ma k dispozici', function () {
	$factory = apiKeys();
	[$payload, $httpResponse, $securityUser] = runApi('read', ['X-Api-Key' => READ_KEY], factory: $factory);

	Assert::same(['key' => 'jen cteni'], $payload);
	Assert::same(200, $httpResponse->getCode());
	// filtr uctu query objektu pak omezi vsechny dotazy pozadavku na ucet klice
	Assert::same('jen cteni', $securityUser->apiKey?->getName());
	// API pozadavek nema prihlaseneho uzivatele, filtry podle nej by klic nikdy nenasly
	Assert::true($factory->lastQuery->securityFilterDisabled);
	Assert::true($factory->lastQuery->accountFilterDisabled);
});

test('klic pred overenim neexistuje', function () {
	Assert::exception(fn () => new ApiTestPresenter()->getApiKey(), LogicException::class);
});

test('akce s opravnenim pusti jen klic, ktery ho ma', function () {
	assertDenied(403, 'write', ['X-Api-Key' => READ_KEY]);
	Assert::same(['written' => true], runApi('write', ['X-Api-Key' => WRITE_KEY])[0]);
});

test('vic opravneni v atributu musi mit klic vsechna', function () {
	assertDenied(403, 'both', ['X-Api-Key' => WRITE_KEY]);
	Assert::same(['both' => true], runApi('both', ['X-Api-Key' => FULL_KEY])[0]);
});

test('opravneni na tride plati pro vsechny akce', function () {
	assertDenied(403, 'read', ['X-Api-Key' => WRITE_KEY], ApiOrdersTestPresenter::class);
	Assert::same(['key' => 'vse'], runApi('read', ['X-Api-Key' => FULL_KEY], ApiOrdersTestPresenter::class)[0]);
});

test('opravneni na tride plati i pro potomky', function () {
	// PHP atributy rodicovskych trid nededi, spolecny zaklad API by jinak nechranil nic
	assertDenied(403, 'read', ['X-Api-Key' => WRITE_KEY], ApiOrdersChildTestPresenter::class);
	Assert::same(['key' => 'vse'], runApi('read', ['X-Api-Key' => FULL_KEY], ApiOrdersChildTestPresenter::class)[0]);
});

test('dotaz se omezi na ucet klice, globalni klic vidi vsechny ucty', function () {
	Assert::same(['securityFilterDisabled' => true, 'account' => 'Firma'], runApi('account', ['X-Api-Key' => ACCOUNT_KEY])[0]);
	Assert::same(['securityFilterDisabled' => true, 'account' => null], runApi('account', ['X-Api-Key' => READ_KEY])[0]);
});

test('hlavicka s klicem jde zmenit', function () {
	[$payload, $httpResponse] = runApi('read', ['X-Api-Key' => READ_KEY], header: 'Authorization-Key');
	Assert::same(401, $httpResponse->getCode());
	Assert::same('ApiKey header="Authorization-Key"', $httpResponse->headers['WWW-Authenticate']);
	Assert::same(['key' => 'jen cteni'], runApi('read', ['Authorization-Key' => READ_KEY], header: 'Authorization-Key')[0]);
});

test('presenter mimo pathPrefix je chyba, ne tichy pruchod', function () {
	// Routing by tam entity z URL prevadel bez uctu klice
	Assert::exception(fn () => runApi('read', ['X-Api-Key' => READ_KEY], path: '/jinde'), LogicException::class);
});
