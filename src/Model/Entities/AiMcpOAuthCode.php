<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities;

use ADT\AiChat\Mcp\OAuth\OAuthCode;
use ADT\DoctrineComponents\Entities\Entity;
use DateTimeImmutable;

/**
 * Autorizační kód OAuth (jednorázový, platí minuty) - vzniká souhlasem uživatele, klient ho vymění za token.
 */
interface AiMcpOAuthCode extends Entity, OAuthCode
{
	public function setClient(AiMcpOAuthClient $client): static;

	public function getIdentity(): Identity;

	public function setIdentity(Identity $identity): static;

	public function setCodeHash(string $codeHash): static;

	public function setRedirectUri(string $redirectUri): static;

	public function setCodeChallenge(string $codeChallenge): static;

	public function setScope(?string $scope): static;

	public function setExpiresAt(DateTimeImmutable $expiresAt): static;
}
