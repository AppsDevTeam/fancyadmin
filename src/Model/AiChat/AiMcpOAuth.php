<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\AiChat;

use ADT\AiChat\Mcp\McpResponse;
use ADT\AiChat\Mcp\McpTokenPolicy;
use ADT\AiChat\Mcp\OAuth\OAuthServer;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\FancyAdmin;
use Nette\Application\LinkGenerator;

/**
 * Přihlášení MCP klientů přes OAuth (fancyadmin.mcpOAuth): OAuthServer z adt/ai-chat s adresami
 * z routeru - metadata a token na kořeni domény administrace, souhlas na Portal:AiMcpAuthorize.
 * Klient (konektor claude.ai) pak potřebuje jen adresu MCP endpointu.
 */
class AiMcpOAuth
{
	private ?OAuthServer $server = null;

	/**
	 * @param string $resource cíl odkazu na MCP endpoint (např. 'Web:Mcp:default') nebo absolutní URL
	 */
	public function __construct(
		private readonly LinkGenerator $linkGenerator,
		private readonly AiMcpOAuthStore $store,
		private readonly FancyAdmin $fancyAdmin,
		private readonly string $resource,
		private readonly ?McpTokenPolicy $policy = null,
		private readonly int $accessTokenTtlSeconds = 3600,
		private readonly int $refreshTokenTtlSeconds = 90 * 86400,
		private readonly ?string $resourceName = null,
	) {
	}

	public function getServer(): OAuthServer
	{
		if ($this->server === null) {
			$tokenEndpoint = $this->linkGenerator->link('Portal:AiMcpOAuth:token');
			$parts = (array) parse_url($tokenEndpoint);
			$issuer = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

			$this->server = new OAuthServer(
				$this->store,
				issuer: $issuer,
				resource: str_contains($this->resource, '://') ? $this->resource : $this->linkGenerator->link($this->resource),
				authorizationEndpoint: $this->linkGenerator->link('Portal:AiMcpAuthorize:default'),
				tokenEndpoint: $tokenEndpoint,
				registrationEndpoint: $this->linkGenerator->link('Portal:AiMcpOAuth:register'),
				policy: $this->policy,
				accessTokenTtlSeconds: $this->accessTokenTtlSeconds,
				refreshTokenTtlSeconds: $this->refreshTokenTtlSeconds,
				resourceName: $this->resourceName ?? $this->fancyAdmin->getProjectName(),
			);
		}

		return $this->server;
	}

	public function getResourceMetadataUrl(): string
	{
		return $this->getServer()->getResourceMetadataUrl();
	}

	/** 401 MCP endpointu s odkazem na metadata - klient podle něj spustí přihlášení. */
	public function unauthorized(string $message = 'Unauthorized'): McpResponse
	{
		return $this->getServer()->unauthorized($message);
	}

	/** Smí identita MCP používat (souhlasná stránka; refresh tokenu kontroluje OAuthServer sám). */
	public function isAllowed(Identity $identity): bool
	{
		return $this->policy === null || ($this->policy->canSignIn($identity) && $this->policy->isAllowed($identity));
	}
}
