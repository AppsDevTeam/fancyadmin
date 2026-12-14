<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Queries\Abstract;

use ADT\Components\AjaxSelect\Traits\OrByIdFilterTrait;
use ADT\DoctrineComponents\QueryObject\Filters\IsActiveFilter;
use ADT\DoctrineComponents\QueryObject\Filters\IsActiveFilterTrait;
use ADT\DoctrineComponents\QueryObject\QueryObjectByMode;
use ADT\FancyAdmin\Model\Entities\Account;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use Doctrine\ORM\QueryBuilder;

trait BaseQueryTrait
{
	use OrByIdFilterTrait;
	use IsActiveFilterTrait;

	abstract protected function applySecurityFilter(): void;
	abstract protected function applyAccountFilter(QueryBuilder $qb, Account $account): void;

	protected SecurityUser $securityUser;

	public function init(): void
	{
		parent::init();

		$this->applySecurityFilter();

		if ($this instanceof IsActiveFilter) {
			$this->filter[IsActiveFilter::IS_ACTIVE_FILTER] = fn() => $this->byIsActive();
		}

		$this->filter[BaseQuery::ACCOUNT_FILTER] = function (QueryBuilder $qb) {
			// API požadavek nemá uživatele, data omezuje účet klíče; globální klíč (bez účtu) vidí všechny účty
			if ($apiKey = $this->securityUser->getApiKey()) {
				if ($this->securityUser->isMultiTenant() && ($account = $apiKey->getAccount())) {
					$this->applyAccountFilter($qb, $account);
				}
				return;
			}

			// Single-tenant: vybraný účet neexistuje; kontrola i tady, aby filtr nesáhl
			// na účet, který identitě zůstal v databázi z doby před přepnutím režimu.
			// Až za běhu dotazu - init() běží v konstruktoru, dřív než setSecurityUser().
			if (
				$this->securityUser->isMultiTenant()
				&&
				$this->securityUser->isLoggedIn()
				&&
				($account = $this->securityUser->getIdentity()->getSelectedAccount())
			) {
				$this->applyAccountFilter($qb, $account);
			}
		};
	}

	/**
	 * @return string
	 */
	public function getEntityClass(): string
	{
		$fullClassQueryName = get_class($this);
		$fullClassEntityName = str_replace("Queries", "Entities", $fullClassQueryName);
		$fullClassEntityName = str_replace("Query", "", $fullClassEntityName);
		return $fullClassEntityName;
	}

	public function setSecurityUser(SecurityUser $securityUser): static
	{
		$this->securityUser = $securityUser;
		return $this;
	}

	public function disableSecurityFilter(): static
	{
		unset($this->filter[BaseQuery::SECURITY_FILTER]);
		return $this;
	}

	public function disableAccountFilter(): static
	{
		unset($this->filter[BaseQuery::ACCOUNT_FILTER]);
		return $this;
	}

	/** Data účtu nezávisle na přihlášeném uživateli (API klíč nemá vybraný účet), null = všechny účty. */
	public function forAccount(?Account $account): static
	{
		if (!$account) {
			return $this->disableAccountFilter();
		}

		$this->filter[BaseQuery::ACCOUNT_FILTER] = function (QueryBuilder $qb) use ($account) {
			if ($this->securityUser->isMultiTenant()) {
				$this->applyAccountFilter($qb, $account);
			}
		};
		return $this;
	}

	public function fetchPairs(?string $value = 'name', ?string $key = 'id'): array
	{
		return parent::fetchPairs($value, $key);
	}

	public function byIdNot(int|array|null $id): static
	{
		$id = (array) $id;
		$id = array_filter($id);
		if (!$id) {
			return $this;
		}

		return $this->by('id', $id, QueryObjectByMode::NOT_IN_ARRAY);
	}

	public function byId($id): static
	{
		if ($this instanceof IsActiveFilter) {
			$this->disableIsActiveFilter();
		}

		return parent::byId($id);
	}

	final protected function addFilter(callable $callback, ?string $name = null): static
	{
		if ($name) {
			$this->filter[$name] = $callback;
		} else {
			$this->filter[] = $callback;
		}
		return $this;
	}

	protected function getSecurityUser(): SecurityUser
	{
		return $this->securityUser;
	}
}
