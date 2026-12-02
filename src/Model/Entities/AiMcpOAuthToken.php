<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities;

use ADT\AiChat\Mcp\OAuth\OAuthToken;

/**
 * MCP token, který umí vydávat i OAuth (připojený klient) - entita AiMcpToken projektu ho implementuje
 * navíc a použije AiMcpOAuthTokenTrait. Ruční tokeny klienta nemají.
 */
interface AiMcpOAuthToken extends AiMcpToken, OAuthToken
{
	public function setOAuthClient(?AiMcpOAuthClient $client): static;
}
