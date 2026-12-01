<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\AiChat;

use ADT\AiChat\Mcp\OAuth\OAuthClient;
use ADT\AiChat\Mcp\OAuth\OAuthCode;
use ADT\AiChat\Mcp\OAuth\OAuthStore;
use ADT\AiChat\Mcp\OAuth\OAuthToken;
use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Model\Entities\AiMcpOAuthClient;
use ADT\FancyAdmin\Model\Entities\AiMcpOAuthCode;
use ADT\FancyAdmin\Model\Entities\AiMcpOAuthToken;
use ADT\FancyAdmin\Model\Entities\Identity;
use DateTimeImmutable;
use RuntimeException;

/**
 * Úložiště OAuth serveru MCP (adt/ai-chat OAuthServer) nad entitami projektu AiMcpOAuthClient,
 * AiMcpOAuthCode a AiMcpToken (implementující AiMcpOAuthToken). Repozitáře, ne query objekty -
 * požadavky klientů běží bez přihlášeného uživatele.
 */
class AiMcpOAuthStore implements OAuthStore
{
	public function __construct(
		private readonly EntityManager $em,
	) {
	}

	public function createClient(string $clientId, string $clientName, array $redirectUris): OAuthClient
	{
		$class = $this->entityClass(AiMcpOAuthClient::class);
		/** @var AiMcpOAuthClient $client */
		$client = new $class();
		$client->setClientId($clientId)
			->setClientName($clientName)
			->setRedirectUris($redirectUris)
			->setRegisteredAt(new DateTimeImmutable());
		$this->em->persist($client);
		$this->em->flush();

		return $client;
	}

	public function findClient(string $clientId): ?OAuthClient
	{
		$client = $this->em->getRepository($this->entityClass(AiMcpOAuthClient::class))->findOneBy(['clientId' => $clientId]);

		return $client instanceof AiMcpOAuthClient ? $client : null;
	}

	public function createCode(OAuthClient $client, mixed $owner, string $codeHash, string $redirectUri, string $codeChallenge, ?string $scope, DateTimeImmutable $expiresAt): void
	{
		if (!$client instanceof AiMcpOAuthClient || !$owner instanceof Identity) {
			throw new RuntimeException('AiMcpOAuthStore: kód patří klientovi AiMcpOAuthClient a identitě');
		}

		$codeClass = $this->entityClass(AiMcpOAuthCode::class);
		// nevyměněné kódy po vypršení nikdo nepotřebuje
		$this->em->createQueryBuilder()
			->delete($codeClass, 'c')
			->where('c.expiresAt < :now')
			->setParameter('now', new DateTimeImmutable())
			->getQuery()
			->execute();

		/** @var AiMcpOAuthCode $code */
		$code = new $codeClass();
		$code->setClient($client)
			->setIdentity($owner)
			->setCodeHash($codeHash)
			->setRedirectUri($redirectUri)
			->setCodeChallenge($codeChallenge)
			->setScope($scope)
			->setExpiresAt($expiresAt);
		$this->em->persist($code);
		$this->em->flush();
	}

	public function consumeCode(string $codeHash): ?OAuthCode
	{
		$code = $this->em->getRepository($this->entityClass(AiMcpOAuthCode::class))->findOneBy(['codeHash' => $codeHash]);
		if (!$code instanceof AiMcpOAuthCode) {
			return null;
		}
		$this->em->remove($code);
		$this->em->flush();

		return $code;
	}

	public function createToken(OAuthClient $client, mixed $owner, string $tokenHash, DateTimeImmutable $expiresAt, string $refreshTokenHash, DateTimeImmutable $refreshExpiresAt): OAuthToken
	{
		if (!$client instanceof AiMcpOAuthClient || !$owner instanceof Identity) {
			throw new RuntimeException('AiMcpOAuthStore: token patří klientovi AiMcpOAuthClient a identitě');
		}

		$class = $this->entityClass(AiMcpOAuthToken::class);
		/** @var AiMcpOAuthToken $token */
		$token = new $class();
		$token->setName($client->getClientName())
			->setIdentity($owner)
			->setOAuthClient($client)
			->setTokenHash($tokenHash)
			->setExpiresAt($expiresAt)
			->setRefreshTokenHash($refreshTokenHash)
			->setRefreshExpiresAt($refreshExpiresAt);
		$this->em->persist($token);
		$this->em->flush();

		return $token;
	}

	public function findTokenByRefreshHash(string $refreshTokenHash): ?OAuthToken
	{
		$token = $this->em->getRepository($this->entityClass(AiMcpOAuthToken::class))->findOneBy(['refreshTokenHash' => $refreshTokenHash]);

		return $token instanceof AiMcpOAuthToken ? $token : null;
	}

	public function saveToken(OAuthToken $token): void
	{
		$this->em->flush();
	}

	/**
	 * @param class-string $interface
	 * @return class-string
	 */
	private function entityClass(string $interface): string
	{
		return $this->em->findEntityClassByInterface($interface);
	}
}
