<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Presenters\Api;

use ADT\FancyAdmin\DI\Injects\ApiKeyQueryFactoryInject;
use ADT\FancyAdmin\Model\Entities\ApiKey;
use ADT\FancyAdmin\Model\Security\RequiresApiScope;
use Nette\Application\BadRequestException;
use Nette\Http\IResponse;
use ReflectionClass;
use ReflectionMethod;

/**
 * Presenter API jen s platným API klíčem (README, kapitola 20.8). Nette volá checkRequirements()
 * pro třídu i každou action/render/handle metodu, proto se tam kontroluje i #[RequiresApiScope].
 */
trait ApiKeyAuthentication
{
	use ApiKeyQueryFactoryInject;

	private ?ApiKey $_apiKey = null;

	public function getApiKey(): ?ApiKey
	{
		return $this->_apiKey;
	}

	public function checkRequirements(ReflectionClass|ReflectionMethod $element): void
	{
		parent::checkRequirements($element);

		if ($element instanceof ReflectionClass) {
			$rawKey = trim((string) $this->getHttpRequest()->getHeader($this->getApiKeyHeader()));
			$this->_apiKey = $rawKey !== '' ? $this->findApiKey($rawKey) : null;

			if (!$this->_apiKey) {
				$this->denyApiRequest(IResponse::S401_Unauthorized, 'Chybí platný API klíč v hlavičce ' . $this->getApiKeyHeader() . '.');
			}
		}

		foreach ($element->getAttributes(RequiresApiScope::class) as $attribute) {
			foreach ($attribute->newInstance()->scopes as $scope) {
				if (!$this->_apiKey?->hasScope($scope)) {
					$this->denyApiRequest(IResponse::S403_Forbidden, 'API klíč nemá oprávnění ' . $scope->value . '.');
				}
			}
		}
	}

	protected function getApiKeyHeader(): string
	{
		return 'X-Api-Key';
	}

	/**
	 * Klíč patří k datům podle svého účtu, ne podle přihlášeného uživatele - API požadavek žádného nemá.
	 * Projekt s dalšími podmínkami (aktivní klíč, razítko použití) metodu přepíše.
	 */
	protected function findApiKey(string $rawKey): ?ApiKey
	{
		/** @var ApiKey|null */
		return $this->_apiKeyQueryFactory->create()
			->disableSecurityFilter()
			->disableAccountFilter()
			->byRawKey($rawKey)
			->fetchOneOrNull();
	}

	/** Projekt, který chce chybu jako JSON, metodu přepíše a pošle vlastní odpověď. */
	protected function denyApiRequest(int $httpCode, string $message): never
	{
		throw new BadRequestException($message, $httpCode);
	}
}
