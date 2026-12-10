<?php

namespace ADT\FancyAdmin\Model\Security;

use ADT\FancyAdmin\Model\Entities\AclRole;
use ADT\FancyAdmin\Model\Entities\ApiKey;
use Doctrine\ORM\EntityManagerInterface;
use Nette\Http\Request;
use Nette\Security\AuthenticationException;
use Nette\Security\Authorizator;
use Nette\Security\IAuthenticator;
use Nette\Security\IIdentity;
use Nette\Security\Permission;
use Nette\Security\Resource;
use Nette\Security\UserStorage;
use SensitiveParameter;

trait SecurityUserTrait
{
	abstract protected function getAuthorizator(): Authorizator;
	abstract public function getIdentity(): ?IIdentity;

	protected Resource $fullDataAclResource;
	protected Resource $backofficeAclResource;
	protected Resource $personalDataAclResource;

	// Výchozí true, aby se SecurityUser sestavený mimo DI (testy, konzole) choval jako dřív
	protected bool $multiTenant = true;

	protected ?ApiKey $apiKey = null;

	public function isAllowed($resource = Authorizator::All, $privilege = Authorizator::All): bool
	{
		return array_any(
			$this->getIdentity()->getRoles(),
			fn(AclRole $role) => $role->getIsAdmin() || $this->getAuthorizator()->isAllowed($role->getRoleId(), $resource, $privilege)
		);
	}

	public function isAdmin(): bool
	{
		return array_any(
			$this->getIdentity()->getRoles(),
			fn(AclRole $role) => $role->getIsAdmin()
		);
	}

	/**
	 * @throws AuthenticationException
	 */
	public function login(
		string|IIdentity $username,
		#[SensitiveParameter]
		?string $password = null,
		?string $context = null,
		array $metadata = []
	): void
	{
		if (empty($context)) {
			throw new \Exception('Context is required.');
		}

		parent::login($username, $password, $context, $metadata);
	}

	public function setFullDataAclResource(Resource $aclResource): void
	{
		$this->fullDataAclResource = $aclResource;
	}

	public function isAllowedFullDataAclResource(): bool
	{
		return $this->isAllowed($this->fullDataAclResource);
	}

	public function setBackofficeAclResource(Resource $aclResource): void
	{
		$this->backofficeAclResource = $aclResource;
	}

	public function isAllowedBackoffice(): bool
	{
		return $this->isAllowed($this->backofficeAclResource);
	}

	public function setPersonalDataAclResource(Resource $aclResource): void
	{
		$this->personalDataAclResource = $aclResource;
	}

	// Dokud neproběhla migrace balíčku, resource v authorizátoru chybí a isAllowed() by na
	// něj vyhodil InvalidStateException - neznámý resource proto bereme jako povoleno.
	public function isAllowedPersonalData(): bool
	{
		$authorizator = $this->getAuthorizator();

		if ($authorizator instanceof Permission && !$authorizator->hasResource($this->personalDataAclResource->getResourceId())) {
			return true;
		}

		return $this->isAllowed($this->personalDataAclResource);
	}

	/** Klíč API požadavku (ApiKeyAuthenticator) - query objekty pak filtrují podle jeho účtu. */
	public function setApiKey(?ApiKey $apiKey): void
	{
		$this->apiKey = $apiKey;
	}

	public function getApiKey(): ?ApiKey
	{
		return $this->apiKey;
	}

	public function setMultiTenant(bool $multiTenant): void
	{
		$this->multiTenant = $multiTenant;
	}

	/**
	 * Více účtů v jedné databázi - query objekty podle toho přidávají filtry
	 * podle účtu (DefaultFilters, BaseQueryTrait). Nastavuje FancyAdminExtension
	 * z konfigurace `multiTenant`.
	 */
	public function isMultiTenant(): bool
	{
		return $this->multiTenant;
	}

	/**
	 * Vidí uživatel v layoutu výběr účtu - přepíná mezi víc účty (podúčty), nebo smí do
	 * všech účtů (plná data, backoffice). S jediným účtem výběr nemá a ten účet je vybraný.
	 */
	public function canSelectAccount(): bool
	{
		if (!$this->isMultiTenant()) {
			return false;
		}

		if ($this->isAllowedFullDataAclResource() || $this->isAllowedBackoffice()) {
			return true;
		}

		// Stejne ucty, jake nabizi SelectAccountForm - jen s aktivnim profilem
		return count($this->getIdentity()->getActiveAccounts()) + count($this->getIdentity()->getActiveSubaccounts()) > 1;
	}
}
