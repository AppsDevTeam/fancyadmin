<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Core;

use ADT\FancyAdmin\Model\Entities\Account;
use ADT\Routing\Route;
use Doctrine\ORM\NoResultException;
use Nette\Application\BadRequestException;
use Nette\Application\ForbiddenRequestException;
use Nette\Routing\Route as RouteAlias;

class FancyAdminCustomerRouteList extends FancyAdminRouteList
{
	public function createRoute(string $mask, $metadata = [], int $flags = 0): Route
	{
		if (is_array($metadata)) {
			$metadata = array_merge(
				[
					'selectedAccount' => [
						RouteAlias::FilterIn => function (string $selectedAccount) {
							// nette vse natvrdo pretypovava na string
							$selectedAccount = (int) $selectedAccount;

							// Single-tenant účet nevybírá - adresa ho identitě nesmí podstrčit
							if ($this->administration->isMultiTenant() && $this->securityUser->isLoggedIn()) {
								$this->selectAccount($selectedAccount);
							}
							return $selectedAccount;
						},
					],
				],
				$metadata
			);
		}

		return parent::createRoute('<selectedAccount \d+>/' . $mask, $metadata, $flags);
	}

	/**
	 * Ucet z adresy se identite ulozi, az kdyz na nej smi (FancyAdmin::hasAccessToAccount()).
	 * Routovani bezi pred kontrolou opravneni presenteru, takze zapis bez kontroly by do
	 * databaze ulozil i cizi ucet - a s nim by se identita uz neprihlasila, staci ji poslat
	 * odkaz /<cizi id>/. Ucet, na ktery nesmi, skonci 403 a vybrany ucet zustane beze zmeny.
	 *
	 * @throws BadRequestException
	 */
	private function selectAccount(int $accountId): void
	{
		$identity = $this->securityUser->getIdentity();

		$account = $identity->getSelectedAccount();
		if ($account?->getId() !== $accountId) {
			try {
				/** @var Account $account */
				$account = $this->accountQueryFactory->create()->disableAccountFilter()->byId($accountId)->fetchOne();
			} catch (NoResultException) {
				throw new BadRequestException();
			}
		}

		// I uz vybrany ucet - profil na nem mohli mezitim deaktivovat
		if (!$this->administration->hasAccessToAccount($identity, $account)) {
			throw new ForbiddenRequestException();
		}

		if ($identity->getSelectedAccount() !== $account) {
			$identity->setSelectedAccount($account);
			$this->em->flush();
		}
	}
}
