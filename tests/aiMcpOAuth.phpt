<?php

declare(strict_types=1);

use ADT\FancyAdmin\Core\FancyAdminRouter;
use ADT\FancyAdmin\DI\FancyAdminExtension;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestAccountQueryFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestEntityManager;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use ADT\FancyAdmin\UI\Presenters\Defaults;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Tester\Assert;

/**
 * Přihlášení MCP klientů přes OAuth (mcpOAuth): routy jen se zapnutou volbou, metadata na kořeni
 * domény i u administrace pod cestou, výchozí presentery modulu Portal.
 */

require __DIR__ . '/bootstrap.php';


function createOAuthRouter(array $config = []): FancyAdminRouter
{
	return new FancyAdminRouter(
		FancyAdminFactory::create($config),
		new TestSecurityUser(),
		new TestEntityManager(),
		new TestAccountQueryFactory(),
	);
}

function matchUrl(FancyAdminRouter $router, string $url, string $method = 'GET'): ?array
{
	return $router->getRouteList()->match(new Request(new UrlScript($url, '/'), method: $method));
}


test('bez mcpOAuth žádné routy OAuth', function () {
	$router = createOAuthRouter();

	Assert::null($router->getMcpOAuthWellKnownRouteList());
	Assert::notSame('Portal:AiMcpOAuth', matchUrl($router, 'https://admin.example.com/oauth/token', 'POST')['presenter'] ?? null);
	Assert::null(matchUrl($router, 'https://admin.example.com/.well-known/oauth-authorization-server'));
});


test('metadata na kořeni domény, i když administrace běží pod cestou', function () {
	$router = createOAuthRouter(['adminHostPath' => 'example.com/admin', 'mcpOAuthEnabled' => true]);

	$resource = matchUrl($router, 'https://example.com/.well-known/oauth-protected-resource/mcp');
	Assert::same('Portal:AiMcpOAuth', $resource['presenter']);
	Assert::same('resource', $resource['action']);

	Assert::same('resource', matchUrl($router, 'https://example.com/.well-known/oauth-protected-resource')['action']);
	Assert::same('server', matchUrl($router, 'https://example.com/.well-known/oauth-authorization-server')['action']);
	Assert::null(matchUrl($router, 'https://example.com/admin/.well-known/oauth-authorization-server'));
});


test('souhlas, token a registrace pod administrací', function () {
	$router = createOAuthRouter(['adminHostPath' => 'example.com/admin', 'mcpOAuthEnabled' => true]);

	Assert::same(['presenter' => 'Portal:AiMcpAuthorize', 'action' => 'default'], array_intersect_key(matchUrl($router, 'https://example.com/admin/oauth/authorize?client_id=x') ?? [], ['presenter' => 1, 'action' => 1]));
	Assert::same('token', matchUrl($router, 'https://example.com/admin/oauth/token', 'POST')['action']);
	Assert::same('register', matchUrl($router, 'https://example.com/admin/oauth/register', 'POST')['action']);
	Assert::notSame('Portal:AiMcpOAuth', matchUrl($router, 'https://example.com/admin/oauth/other')['presenter'] ?? null);
});


test('výchozí presentery OAuth v modulu Portal', function () {
	$map = FancyAdminExtension::mcpOAuthPresenterMap();

	Assert::same(Defaults\Portal\AiMcpOAuthPresenter::class, $map['Portal:AiMcpOAuth']);
	Assert::same(Defaults\Portal\AiMcpAuthorizePresenter::class, $map['Portal:AiMcpAuthorize']);
	foreach ($map as $class) {
		Assert::true((new ReflectionClass($class))->implementsInterface(\Nette\Application\IPresenter::class), $class);
	}
	Assert::true(is_file(__DIR__ . '/../src/UI/Presenters/AiMcpAuthorize/default.latte'));
});
