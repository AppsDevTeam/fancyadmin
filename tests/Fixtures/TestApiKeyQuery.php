<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Tests\Fixtures;

use ADT\DoctrineComponents\QueryObject\QueryObjectByMode;
use ADT\FancyAdmin\Model\Entities\Account;
use ADT\FancyAdmin\Model\Entities\ApiKey;
use ADT\FancyAdmin\Model\Queries\ApiKeyQuery;
use ADT\FancyAdmin\Model\Queries\Factories\ApiKeyQueryFactory;
use ADT\FancyAdmin\Model\Security\ApiKeyHasher;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use Generator;
use LogicException;

/** API klice v pameti, hledane podle otisku jako v databazi. */
final class TestApiKeyQuery implements ApiKeyQuery
{
	public bool $securityFilterDisabled = false;

	public bool $accountFilterDisabled = false;

	public ?Account $restrictedAccount = null;

	private ?string $askedHash = null;

	/** @param list<ApiKey> $apiKeys */
	public function __construct(private readonly array $apiKeys = [])
	{
	}

	public function byRawKey(string $rawKey): static
	{
		$this->askedHash = ApiKeyHasher::hash($rawKey);
		return $this;
	}

	public function byName(string $name): static
	{
		return $this;
	}

	public function disableSecurityFilter(): static
	{
		$this->securityFilterDisabled = true;
		return $this;
	}

	public function disableAccountFilter(): static
	{
		$this->accountFilterDisabled = true;
		return $this;
	}

	public function forAccount(?Account $account): static
	{
		$this->restrictedAccount = $account;
		return $this;
	}

	public function fetchOneOrNull(bool $strict = true): ?object
	{
		foreach ($this->apiKeys as $apiKey) {
			if ($apiKey->getKey() === $this->askedHash) {
				return $apiKey;
			}
		}

		return null;
	}

	public function fetchOne(bool $strict = true): object
	{
		return $this->fetchOneOrNull() ?? throw new LogicException('Zaznam nenalezen.');
	}

	public function fetch(?int $limit = null): array
	{
		return $this->apiKeys;
	}

	public function by(array|string $column, mixed $value, QueryObjectByMode $mode = QueryObjectByMode::AUTO): static
	{
		return $this;
	}

	public function byId($id): static
	{
		return $this;
	}

	public function byIdNot(int|array $id): static
	{
		return $this;
	}

	public function orderBy(array|string $field, ?string $order = null): static
	{
		return $this;
	}

	public function fetchIterable(): Generator
	{
		yield from $this->fetch();
	}

	public function fetchPairs(?string $value = 'name', ?string $key = 'id'): array
	{
		return [];
	}

	public function fetchField(string $field): array
	{
		return [];
	}

	public function init(): void
	{
	}

	public function setSecurityUser(SecurityUser $securityUser): static
	{
		return $this;
	}
}

final class TestApiKeyQueryFactory implements ApiKeyQueryFactory
{
	public ?TestApiKeyQuery $lastQuery = null;

	/** @param list<ApiKey> $apiKeys */
	public function __construct(private readonly array $apiKeys = [])
	{
	}

	public function create(): ApiKeyQuery
	{
		return $this->lastQuery = new TestApiKeyQuery($this->apiKeys);
	}
}
