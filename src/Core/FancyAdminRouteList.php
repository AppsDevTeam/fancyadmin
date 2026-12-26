<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Core;

use ADT\FancyAdmin\Model\Entities\Account;
use ADT\FancyAdmin\Model\Entities\UrlIdentifiable;
use ADT\FancyAdmin\Model\FancyAdmin;
use ADT\FancyAdmin\Model\Queries\Factories\AccountQueryFactory;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use ADT\FancyAdmin\Model\UrlIdentifier;
use ADT\Routing\Route;
use ADT\Routing\RouteList;
use Doctrine\ORM\EntityManagerInterface;
use Nette\Routing\Route as RouteAlias;

class FancyAdminRouteList extends RouteList
{
	private ?bool $accountIdentifiable = null;

	/** @var array<int, Account|null> účty z odkazů - ne jejich identifikátory, ty se můžou v požadavku změnit */
	private array $accounts = [];

	public function __construct(
		string $module,
		protected FancyAdmin $administration,
		protected SecurityUser $securityUser,
		protected EntityManagerInterface $em,
		protected AccountQueryFactory $accountQueryFactory,
	) {
		parent::__construct($module);
	}

	public function getAdminHost(): string
	{
		$adminHostPath = $this->administration->getAdminHostPath();

		$host = explode('/', $adminHostPath);
		if ($host[0] !== '') {
			$adminHostPath = 'https://' . $adminHostPath;
		}

		return $adminHostPath;
	}

	public function createRoute(string $mask, $metadata = [], int $flags = 0): Route
	{
		// Mimo zákaznické routy nese vybraný účet query string (persistentní parametr presenteru)
		if (is_array($metadata) && $this->isAccountIdentifiable()) {
			$metadata['selectedAccount'] = ($metadata['selectedAccount'] ?? []) + [
				RouteAlias::FilterIn => $this->accountIdFromUrl(...),
				RouteAlias::FilterOut => $this->accountIdToUrl(...),
			];
		}

		return parent::createRoute($this->getAdminHost() . '/' . $mask, $metadata, $flags);
	}

	/** Účet je v adrese pod vlastním identifikátorem (UrlIdentifiable), ne pod id */
	protected function isAccountIdentifiable(): bool
	{
		return $this->accountIdentifiable ??= $this->administration->isMultiTenant()
			&& is_a($this->accountQueryFactory->create()->getEntityClass(), UrlIdentifiable::class, true);
	}

	/** Id účtu z adresy, se kterým pracuje zbytek administrace; null = účet neexistuje a routa neodpovídá */
	protected function accountIdFromUrl(string $selectedAccount): ?int
	{
		if (!$this->isAccountIdentifiable()) {
			return (int) $selectedAccount;
		}
		if (!preg_match('~^' . UrlIdentifier::PATTERN . '$~D', $selectedAccount)) {
			return null;
		}

		return $this->accountQueryFactory->create()
			->disableAccountFilter()
			->disableSecurityFilter()
			->byUrlIdentifier($selectedAccount)
			->fetchOneOrNull()
			?->getId();
	}

	private function accountIdToUrl(int|string $id): string
	{
		$id = (int) $id;
		$selected = $this->securityUser->isLoggedIn() ? $this->securityUser->getIdentity()?->getSelectedAccount() : null;
		if ($selected?->getId() === $id) {
			return UrlIdentifier::of($selected);
		}
		if (!array_key_exists($id, $this->accounts)) {
			$this->accounts[$id] = $this->accountQueryFactory->create()
				->disableAccountFilter()
				->disableSecurityFilter()
				->byId($id)
				->fetchOneOrNull();
		}

		return $this->accounts[$id] !== null ? UrlIdentifier::of($this->accounts[$id]) : (string) $id;
	}
}
