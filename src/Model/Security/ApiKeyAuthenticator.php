<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Security;

use ADT\FancyAdmin\Model\Entities\ApiKey;
use ADT\FancyAdmin\Model\Queries\Factories\ApiKeyQueryFactory;
use Nette\Http\IRequest;

/**
 * Ověří API klíč už v Application::$onStartup, před routingem, a předá ho SecurityUser - převod ID z URL
 * na entitu (FancyAdminRouter::createFilterByQueryObject()) tak už filtruje podle účtu klíče. README 20.8.
 */
class ApiKeyAuthenticator
{
	private bool $authenticated = false;

	private ?ApiKey $apiKey = null;

	public function __construct(
		private readonly string $pathPrefix,
		private readonly string $header,
		private readonly ApiKeyQueryFactory $apiKeyQueryFactory,
		private readonly SecurityUser $securityUser,
		private readonly IRequest $httpRequest,
	) {
	}

	public function getHeader(): string
	{
		return $this->header;
	}

	public function isApiRequest(): bool
	{
		return str_starts_with($this->httpRequest->getUrl()->getPath(), $this->pathPrefix);
	}

	public function onStartup(): void
	{
		if ($this->isApiRequest()) {
			$this->authenticate();
		}
	}

	public function authenticate(): ?ApiKey
	{
		if (!$this->authenticated) {
			$this->authenticated = true;
			$rawKey = trim((string) $this->httpRequest->getHeader($this->header));
			$this->apiKey = $rawKey !== '' ? $this->findApiKey($rawKey) : null;
			$this->securityUser->setApiKey($this->apiKey);
		}

		return $this->apiKey;
	}

	/** Další podmínky (aktivní klíč, razítko použití) = potomek zaregistrovaný místo této služby. */
	protected function findApiKey(string $rawKey): ?ApiKey
	{
		/** @var ApiKey|null */
		return $this->apiKeyQueryFactory->create()
			->disableSecurityFilter()
			->disableAccountFilter()
			->byRawKey($rawKey)
			->fetchOneOrNull();
	}
}
