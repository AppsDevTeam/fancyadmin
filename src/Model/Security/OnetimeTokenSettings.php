<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Security;

use ADT\DoctrineAuthenticator\OTP\OnetimeToken;
use ADT\FancyAdmin\Model\Entities\Configuration;
use ADT\FancyAdmin\Model\Queries\Factories\ConfigurationQueryFactory;
use Nette\Utils\Json;
use Nette\Utils\JsonException;

/**
 * Jednorázové kódy a odkazy - Configuration klíč `onetimeTokens` (JSON, zakládá ho migrace balíčku), edituje
 * se v Nastavení. Jako callback OnetimeTokenService::setInvalidateOtherTokensCallback() rozhoduje, jestli
 * použitý token zneplatní ostatní tokeny příjemce. Projekt bez tabulky configuration ho dá napevno do
 * konfigurace (fancyadmin: onetimeTokens: [invalidateOtherTokens: true]).
 */
class OnetimeTokenSettings
{
	public const string CONFIG_KEY = 'onetimeTokens';

	public const array DEFAULTS = [
		'invalidateOtherTokens' => false,
	];

	/** @var array<string, mixed>|null Cache v rámci requestu */
	private ?array $values = null;

	/** @param array<string, bool>|null $fixedValues nastavení z konfigurace, databáze se pak nečte */
	public function __construct(
		private readonly ?ConfigurationQueryFactory $configurationQueryFactory = null,
		private readonly ?array $fixedValues = null,
	) {
	}

	public function __invoke(OnetimeToken $onetimeToken): bool
	{
		return $this->isInvalidateOtherTokens();
	}

	public function isInvalidateOtherTokens(): bool
	{
		$value = $this->getValues()['invalidateOtherTokens'] ?? null;
		return is_bool($value) ? $value : self::DEFAULTS['invalidateOtherTokens'];
	}

	/** @return array<string, mixed> Chybějící nebo rozbitý řádek = výchozí hodnoty */
	protected function getValues(): array
	{
		if ($this->values !== null) {
			return $this->values;
		}

		if ($this->fixedValues !== null || !$this->configurationQueryFactory) {
			return $this->values = $this->fixedValues ?? [];
		}

		/** @var Configuration|null $configuration */
		$configuration = $this->configurationQueryFactory->create()
			->byKey(self::CONFIG_KEY)
			->fetchOneOrNull();

		try {
			$decoded = Json::decode((string) $configuration?->getValue(), forceArrays: true);
		} catch (JsonException) {
			$decoded = null;
		}

		return $this->values = is_array($decoded) ? $decoded : [];
	}
}
