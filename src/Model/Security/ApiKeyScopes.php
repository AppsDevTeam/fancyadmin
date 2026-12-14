<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Security;

use InvalidArgumentException;
use ReflectionEnum;

/**
 * Seznam oprávnění API klíčů projektu (enum z `fancyadmin: apiKeys: scopeEnum:`).
 * Bez enumu je vypnutý a formulář ani grid API klíčů oprávnění nezobrazují.
 */
final class ApiKeyScopes
{
	/** @param class-string<ApiKeyScope>|null $enumClass */
	public function __construct(
		private readonly ?string $enumClass = null,
	) {
		if ($enumClass !== null) {
			self::assertEnumClass($enumClass);
		}
	}

	public static function assertEnumClass(string $enumClass): void
	{
		if (!enum_exists($enumClass) || !is_a($enumClass, ApiKeyScope::class, true)) {
			throw new InvalidArgumentException('fancyadmin: apiKeys.scopeEnum "' . $enumClass . '" musí být enum implementující ' . ApiKeyScope::class . '. Viz README, kapitola 20.7.');
		}

		if (new ReflectionEnum($enumClass)->getBackingType()?->getName() !== 'string') {
			throw new InvalidArgumentException('fancyadmin: apiKeys.scopeEnum "' . $enumClass . '" musí mít řetězcové hodnoty (enum ... : string), ukládají se do JSON sloupce scopes.');
		}
	}

	public function isEnabled(): bool
	{
		return $this->enumClass !== null;
	}

	/** @return list<ApiKeyScope> */
	public function getCases(): array
	{
		return $this->enumClass !== null ? $this->enumClass::cases() : [];
	}

	/** @return array<string, string> hodnota => popisek, v pořadí enumu */
	public function getItems(): array
	{
		$items = [];
		foreach ($this->getCases() as $scope) {
			$items[$scope->value] = $scope->getLabel();
		}

		return $items;
	}

	/**
	 * Popisky uložených hodnot v pořadí enumu. Hodnota, kterou enum už nezná, se vynechá.
	 *
	 * @param string[] $values
	 * @return list<string>
	 */
	public function getLabels(array $values): array
	{
		return array_values(array_intersect_key($this->getItems(), array_flip($values)));
	}
}
