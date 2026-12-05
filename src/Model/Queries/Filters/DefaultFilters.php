<?php

namespace ADT\FancyAdmin\Model\Queries\Filters;

use ADT\FancyAdmin\Model\Entities\Account;
use ADT\FancyAdmin\Model\Queries\Abstract\BaseQuery;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use Doctrine\ORM\QueryBuilder;

trait DefaultFilters
{
	abstract protected function addFilter(callable $callback, ?string $name = null): static;
	abstract public function orderBy(array|string $field, ?string $order = null): static;
	abstract protected function getSecurityUser(): SecurityUser;
	abstract protected function getPrimaryEntityAlias(): ?string;
	abstract protected function innerJoin(QueryBuilder $qb, string $join, string $alias, ?string $conditionType = null, ?string $condition = null, ?string $indexBy = null): static;

	public function applySecurityFilter(): void
	{
		$this->addFilter(function (QueryBuilder $qb) {
			if (!$this->getSecurityUser()->isLoggedIn()) {
				$qb->andWhere('e.id IS NULL');
				return;
			}

			// Single-tenant: data v databázi patří jedinému tenantovi a entity vazbu na účet
			// mít nemusí (join na `account` by spadl na DQL chybě). Oddělení tenantů drží
			// databáze, přístup k sekcím ACL - zůstává jen pojistka pro nepřihlášeného výše.
			if (!$this->getSecurityUser()->isMultiTenant()) {
				return;
			}

			if (! $this->getSecurityUser()->isAllowedFullDataAclResource()) {
				if ($this->getPrimaryEntityAlias()) {
					if ($this->getPrimaryEntityAlias() !== 'e') {
						$this->innerJoin($qb, 'e.' . trim($this->getPrimaryEntityAlias(), '_'), $this->getPrimaryEntityAlias());
					}
					$this->innerJoin($qb, $this->getPrimaryEntityAlias() . '.account', 'account');

					$qb->andWhere($this->getPrimaryEntityAlias() . '.account IN (:securityAccounts)');
				} else {
					$qb->andWhere('e IN (:securityAccounts)');
				}
				// Jen ucty s aktivnim profilem - deaktivovany profil k datum uctu nepousti
				// ani v dotazech s vypnutym uctovym filtrem. Vlastni nazev parametru: uctovy filtr
				// nastavuje `:account` a se stejnym nazvem by hodnotu bezpecnostniho filtru prepsal.
				// Vcetne podrizenych uctu do libovolne hloubky: majitel holdingu otevre podrizeny ucet
				// a uctovy filtr pak ukaze i jeho podrizene ucty - ty musi bezpecnostni filtr pustit taky.
				// Seznam uz podrizene ucty obsahuje, takze staci IN nad vlastnim sloupcem, viz applyAccountFilter().
				$qb->setParameter('securityAccounts', self::withSubaccounts($this->getSecurityUser()->getIdentity()->getActiveAccounts()));
			}
		}, BaseQuery::SECURITY_FILTER);
	}

	/**
	 * @param Account[] $accounts
	 * @return Account[]
	 */
	private static function withSubaccounts(array $accounts): array
	{
		$result = [];
		while ($accounts) {
			$account = array_shift($accounts);
			$key = spl_object_id($account);
			if (isset($result[$key])) {
				continue;
			}
			$result[$key] = $account;
			array_push($accounts, ...$account->getSubaccounts());
		}

		return array_values($result);
	}

	/**
	 * Ucet a jeho prime podrizene ucty jako seznam, ne `account = :account OR account.parent = :account`.
	 * Obe podminky vyberou totez, ale OR pres joinnutou tabulku databazi nepusti na index
	 * `account_id` filtrovane entity: musi projit radky vsech uctu a filtrovat az potom.
	 * Join na `account` zustava - na alias `account` se odkazuji filtry projektu.
	 */
	protected function applyAccountFilter(QueryBuilder $qb, Account $account): void
	{
		if ($this->getPrimaryEntityAlias()) {
			if ($this->getPrimaryEntityAlias() !== 'e') {
				$this->innerJoin($qb, 'e.' . trim($this->getPrimaryEntityAlias(), '_'), $this->getPrimaryEntityAlias());
			}
			$this->innerJoin($qb, $this->getPrimaryEntityAlias() . '.account', 'account');

			$qb->andWhere($this->getPrimaryEntityAlias() . '.account IN (:account)');
		} else {
			$qb->andWhere('e IN (:account)');
		}
		$qb->setParameter('account', [$account, ...$account->getSubaccounts()]);
	}

	public function byAccount(int|Account|array $account): static
	{
		if ($this->getPrimaryEntityAlias() !== 'e') {
			return $this->by($this->getPrimaryEntityAlias() . '.account', $account);
		} else {
			return $this->by('account', $account);
		}
	}
}
