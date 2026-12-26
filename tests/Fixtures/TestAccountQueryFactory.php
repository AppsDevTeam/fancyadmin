<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Tests\Fixtures;

use ADT\DoctrineComponents\Entities\Entity;
use ADT\DoctrineComponents\QueryObject\QueryObjectByMode;
use ADT\FancyAdmin\Model\Entities\Account;
use ADT\FancyAdmin\Model\Queries\AccountQuery;
use ADT\FancyAdmin\Model\Queries\Factories\AccountQueryFactory;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use ADT\FancyAdmin\Model\UrlIdentifier;
use Doctrine\ORM\NoResultException;
use Generator;
use LogicException;

/**
 * Dotaz tovarny bez uctu nema v testovanych cestach co hledat - kdyz se prece jen spusti,
 * je to chyba. S ucty vraci dotaz, ktery mezi nimi hleda podle id.
 */
final class TestAccountQueryFactory implements AccountQueryFactory
{
	/** @param list<Account>|null $accounts */
	public function __construct(
		private readonly ?array $accounts = null,
	) {
	}

	public function create(): AccountQuery
	{
		return new TestAccountQuery($this->accounts);
	}
}

/** Dotaz na ucty drzene v pameti - umi jen hledani podle id a identifikatoru z adresy. */
final class TestAccountQuery implements AccountQuery
{
	private mixed $id = null;

	private ?string $urlIdentifier = null;

	/** @param list<Account>|null $accounts */
	public function __construct(
		private readonly ?array $accounts,
	) {
	}

	public function byId($id): static
	{
		$this->id = $id;
		return $this;
	}

	public function fetchOneOrNull(bool $strict = true): ?object
	{
		foreach ($this->accounts ?? throw new LogicException('AccountQuery se v tomhle testu nema pouzit.') as $account) {
			if ($this->urlIdentifier !== null ? UrlIdentifier::of($account) === $this->urlIdentifier : $account->getId() === (int) $this->id) {
				return $account;
			}
		}

		return null;
	}

	public function getEntityClass(): string
	{
		return isset($this->accounts[0]) ? $this->accounts[0]::class : TestAccount::class;
	}

	public function byUrlIdentifier(string $value): static
	{
		$this->urlIdentifier = $value;
		return $this;
	}

	public function fetchOne(bool $strict = true): object
	{
		return $this->fetchOneOrNull() ?? throw new NoResultException();
	}

	public function byIdOrParentId(string|Entity $idOrParentId): static
	{
		return $this;
	}

	public function by(array|string $column, mixed $value, QueryObjectByMode $mode = QueryObjectByMode::AUTO): static
	{
		return $this;
	}

	public function orderBy(array|string $field, ?string $order = null): static
	{
		return $this;
	}

	public function fetch(?int $limit = null): array
	{
		return $this->accounts ?? [];
	}

	public function fetchIterable(): Generator
	{
		yield from $this->accounts ?? [];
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

	public function disableSecurityFilter(): static
	{
		return $this;
	}

	public function disableAccountFilter(): static
	{
		return $this;
	}

	public function forAccount(?Account $account): static
	{
		return $this;
	}

	public function byIdNot(int|array $id): static
	{
		return $this;
	}
}
