<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Presenters\AiMcpOAuth;

use ADT\AiChat\Mcp\McpResponse;
use ADT\FancyAdmin\Model\AiChat\AiMcpOAuth;
use Nette\Application\Request;
use Nette\Application\Response;
use Nette\Application\Responses\CallbackResponse;
use Nette\DI\Attributes\Inject;
use Nette\Http\IRequest;
use Nette\Http\IResponse;

/**
 * Strojové endpointy OAuth MCP klientů (metadata, registrace klienta, token) jako holý presenter -
 * bez session, CSRF a přihlášení, stejně jako MCP endpoint (AiMcpPresenterTrait). Akce: resource,
 * server, register, token.
 */
trait AiMcpOAuthPresenterTrait
{
	#[Inject]
	public AiMcpOAuth $aiMcpOAuth;

	#[Inject]
	public IRequest $aiMcpOAuthHttpRequest;

	public function run(Request $request): Response
	{
		$server = $this->aiMcpOAuth->getServer();
		$httpRequest = $this->aiMcpOAuthHttpRequest;
		$method = $httpRequest->getMethod();
		$preflight = $method === 'OPTIONS';

		$response = match ($request->getParameter('action')) {
			'resource' => $preflight ? $server->preflight() : $server->protectedResourceMetadata(),
			'server' => $preflight ? $server->preflight() : $server->authorizationServerMetadata(),
			'register' => $server->register($method, (string) $httpRequest->getRawBody()),
			'token' => $server->token($method, $httpRequest->getPost(), $httpRequest->getHeader('Authorization')),
			default => new McpResponse(404),
		};

		return new CallbackResponse(static function (IRequest $httpRequest, IResponse $httpResponse) use ($response): void {
			$httpResponse->setCode($response->status);
			// i u odpovědí bez těla, jinak by je Tracy brala jako HTML a připojila panel
			$httpResponse->setContentType('application/json', 'utf-8');
			foreach ($response->headers as $_name => $_value) {
				$httpResponse->setHeader($_name, $_value);
			}
			if ($response->body !== null) {
				echo $response->body;
			}
		});
	}
}
