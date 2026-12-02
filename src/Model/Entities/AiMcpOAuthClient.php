<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities;

use ADT\AiChat\Mcp\OAuth\OAuthClient;
use ADT\DoctrineComponents\Entities\Entity;
use DateTimeImmutable;

/**
 * MCP klient zaregistrovaný přes OAuth (konektor claude.ai, Claude Desktop, Claude Code ...), viz README
 * (AI asistent - MCP přes OAuth).
 */
interface AiMcpOAuthClient extends Entity, OAuthClient
{
	public function setClientId(string $clientId): static;

	public function setClientName(string $clientName): static;

	/** @param list<string> $redirectUris */
	public function setRedirectUris(array $redirectUris): static;

	public function setRegisteredAt(DateTimeImmutable $registeredAt): static;
}
