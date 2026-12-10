<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Security\ApiKeyHasher;
use ADT\FancyAdmin\Model\Security\RequiresApiScope;
use ADT\FancyAdmin\Tests\Fixtures\TestApiKey;
use ADT\FancyAdmin\Tests\Fixtures\TestApiKeyQueryFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestApiKeyScope;
use ADT\FancyAdmin\UI\Presenters\Api\ApiKeyAuthentication;
use Nette\Application\BadRequestException;
use Nette\Application\Request;
use Nette\Application\Responses\JsonResponse;
use Nette\Application\UI\Presenter;
use Nette\Http\Request as HttpRequest;
use Nette\Http\Response as HttpResponse;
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

class ApiTestPresenter extends Presenter
{
	use ApiKeyAuthentication;

	public function actionRead(): void
	{
		$this->sendJson(['key' => $this->getApiKey()?->getName()]);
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
}

#[RequiresApiScope(TestApiKeyScope::OrdersRead)]
final class ApiOrdersTestPresenter extends ApiTestPresenter
{
}

final class ApiCustomHeaderTestPresenter extends ApiTestPresenter
{
	protected function getApiKeyHeader(): string
	{
		return 'Authorization-Key';
	}
}

function apiKeys(): TestApiKeyQueryFactory
{
	return new TestApiKeyQueryFactory([
		new TestApiKey('jen cteni')->setKey(ApiKeyHasher::hash(READ_KEY)),
		new TestApiKey('zapis')->setKey(ApiKeyHasher::hash(WRITE_KEY))->setScopes([TestApiKeyScope::CatalogWrite]),
		new TestApiKey('vse')->setKey(ApiKeyHasher::hash(FULL_KEY))->setScopes(TestApiKeyScope::cases()),
	]);
}

/** @param class-string<ApiTestPresenter> $class */
function runApi(string $action, array $headers = [], string $class = ApiTestPresenter::class, ?TestApiKeyQueryFactory $factory = null): JsonResponse
{
	$presenter = new $class();
	$presenter->injectPrimary(new HttpRequest(new UrlScript('https://example.com/api'), headers: $headers), new HttpResponse());
	new ReflectionProperty($presenter, '_apiKeyQueryFactory')->setValue($presenter, $factory ?? apiKeys());
	$presenter->autoCanonicalize = false;

	$response = $presenter->run(new Request('Api', 'GET', ['action' => $action]));
	Assert::type(JsonResponse::class, $response);

	return $response;
}

function assertDenied(int $code, callable $call): void
{
	$e = Assert::exception($call, BadRequestException::class);
	Assert::same($code, $e->getCode());
}

test('bez klice je 401', function () {
	assertDenied(401, fn () => runApi('read'));
	assertDenied(401, fn () => runApi('read', ['X-Api-Key' => '  ']));
});

test('neznamy klic je 401', function () {
	assertDenied(401, fn () => runApi('read', ['X-Api-Key' => 'nesmysl']));
});

test('platny klic projde a presenter ho ma k dispozici', function () {
	$factory = apiKeys();
	$response = runApi('read', ['X-Api-Key' => READ_KEY], factory: $factory);

	Assert::same(['key' => 'jen cteni'], $response->getPayload());
	// API pozadavek nema prihlaseneho uzivatele, filtry podle nej by klic nikdy nenasly
	Assert::true($factory->lastQuery->securityFilterDisabled);
	Assert::true($factory->lastQuery->accountFilterDisabled);
});

test('akce s opravnenim pusti jen klic, ktery ho ma', function () {
	assertDenied(403, fn () => runApi('write', ['X-Api-Key' => READ_KEY]));
	Assert::same(['written' => true], runApi('write', ['X-Api-Key' => WRITE_KEY])->getPayload());
});

test('vic opravneni v atributu musi mit klic vsechna', function () {
	assertDenied(403, fn () => runApi('both', ['X-Api-Key' => WRITE_KEY]));
	Assert::same(['both' => true], runApi('both', ['X-Api-Key' => FULL_KEY])->getPayload());
});

test('opravneni na tride plati pro vsechny akce', function () {
	assertDenied(403, fn () => runApi('read', ['X-Api-Key' => WRITE_KEY], ApiOrdersTestPresenter::class));
	Assert::same(['key' => 'vse'], runApi('read', ['X-Api-Key' => FULL_KEY], ApiOrdersTestPresenter::class)->getPayload());
});

test('hlavicka s klicem jde zmenit', function () {
	assertDenied(401, fn () => runApi('read', ['X-Api-Key' => READ_KEY], ApiCustomHeaderTestPresenter::class));
	Assert::same(['key' => 'jen cteni'], runApi('read', ['Authorization-Key' => READ_KEY], ApiCustomHeaderTestPresenter::class)->getPayload());
});
