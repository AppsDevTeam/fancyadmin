<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities;

use ADT\AiChat\Mcp\OAuth\OAuthTokenTrait;
use Doctrine\ORM\Mapping as ORM;

/**
 * Klient a refresh token tokenu vydaného přes OAuth (vedle AiMcpTokenTrait).
 */
trait AiMcpOAuthTokenTrait
{
	use OAuthTokenTrait;

	#[ORM\ManyToOne(targetEntity: 'AiMcpOAuthClient')]
	#[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
	protected ?AiMcpOAuthClient $oauthClient = null;

	public function getOAuthClient(): ?AiMcpOAuthClient
	{
		return $this->oauthClient;
	}

	public function setOAuthClient(?AiMcpOAuthClient $client): static
	{
		$this->oauthClient = $client;
		return $this;
	}
}
