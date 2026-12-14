<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Presenters\Api;

use ADT\FancyAdmin\DI\Injects\ApiKeyAuthenticatorInject;
use ADT\FancyAdmin\Model\Entities\ApiKey;
use ADT\FancyAdmin\Model\Queries\Abstract\BaseQuery;
use ADT\FancyAdmin\Model\Security\ApiKeyScope;
use ADT\FancyAdmin\Model\Security\RequiresApiScope;
use LogicException;
use Nette\Http\IResponse;
use ReflectionClass;
use ReflectionMethod;

/**
 * Presenter API jen s platným API klíčem (README, kapitola 20.8). Nette volá checkRequirements()
 * pro třídu i každou action/render/handle metodu, proto se tam kontroluje i #[RequiresApiScope].
 * Klíč ověřuje ApiKeyAuthenticator už před routingem, tady se jen převezme a odmítne.
 */
trait ApiKeyAuthentication
{
	use ApiKeyAuthenticatorInject;

	private ?ApiKey $_apiKey = null;

	public function getApiKey(): ApiKey
	{
		return $this->_apiKey ?? throw new LogicException('API klíč se ověřuje až v checkRequirements() presenteru.');
	}

	public function checkRequirements(ReflectionClass|ReflectionMethod $element): void
	{
		parent::checkRequirements($element);

		if ($element instanceof ReflectionClass) {
			// mimo pathPrefix by routing převáděl entity z URL bez účtu klíče
			if (!$this->_apiKeyAuthenticator->isApiRequest()) {
				throw new LogicException('Presenter s ApiKeyAuthentication musí být pod cestou z fancyadmin: apiKeys: pathPrefix.');
			}

			$this->_apiKey = $this->_apiKeyAuthenticator->authenticate();
			if (!$this->_apiKey) {
				$this->denyApiRequest(IResponse::S401_Unauthorized, 'Chybí platný API klíč v hlavičce ' . $this->_apiKeyAuthenticator->getHeader() . '.');
			}
		}

		foreach ($this->getRequiredApiScopes($element) as $scope) {
			if (!$this->getApiKey()->hasScope($scope)) {
				$this->denyApiRequest(IResponse::S403_Forbidden, 'API klíč nemá oprávnění ' . $scope->value . '.');
			}
		}
	}

	/**
	 * Navíc vypne security filtr, který patří k přihlášenému uživateli. Globální klíč vidí všechny účty.
	 *
	 * @template T of BaseQuery
	 * @param T $query
	 * @return T
	 */
	protected function restrictToApiKeyAccount(BaseQuery $query): BaseQuery
	{
		return $query->disableSecurityFilter()->forAccount($this->getApiKey()->getAccount());
	}

	/** Jiný tvar chyby než JSON {"error": "..."} = přepsat. */
	protected function denyApiRequest(int $httpCode, string $message): never
	{
		$this->getHttpResponse()->setCode($httpCode);
		if ($httpCode === IResponse::S401_Unauthorized) {
			$this->getHttpResponse()->setHeader('WWW-Authenticate', 'ApiKey header="' . $this->_apiKeyAuthenticator->getHeader() . '"');
		}

		$this->sendJson(['error' => $message]);
	}

	/**
	 * Atribut na třídě platí i pro potomky - PHP atributy rodičovských tříd nedědí.
	 *
	 * @return list<ApiKeyScope>
	 */
	private function getRequiredApiScopes(ReflectionClass|ReflectionMethod $element): array
	{
		$scopes = [];
		do {
			foreach ($element->getAttributes(RequiresApiScope::class) as $attribute) {
				array_push($scopes, ...$attribute->newInstance()->scopes);
			}
		} while ($element instanceof ReflectionClass && $element = $element->getParentClass());

		return $scopes;
	}
}
