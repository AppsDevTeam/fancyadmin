<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities;

use ADT\AiChat\Mcp\OAuth\OAuthClient;
use ADT\AiChat\Mcp\OAuth\OAuthCodeTrait;
use Doctrine\ORM\Mapping as ORM;

trait AiMcpOAuthCodeTrait
{
	use OAuthCodeTrait;

	#[ORM\ManyToOne(targetEntity: 'AiMcpOAuthClient')]
	#[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
	protected AiMcpOAuthClient $client;

	#[ORM\ManyToOne(targetEntity: 'Identity')]
	#[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
	protected Identity $identity;

	public function getClient(): OAuthClient
	{
		return $this->client;
	}

	public function setClient(AiMcpOAuthClient $client): static
	{
		$this->client = $client;
		return $this;
	}

	public function getIdentity(): Identity
	{
		return $this->identity;
	}

	public function setIdentity(Identity $identity): static
	{
		$this->identity = $identity;
		return $this;
	}

	public function getOwner(): Identity
	{
		return $this->identity;
	}
}
