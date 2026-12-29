<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Images;

use InvalidArgumentException;

/**
 * Místa fotek z konfigurace (`fancyadmin.images.places`) a místa administrace. Náhled vznikne jen pro rozměry
 * některého z nich (1× nebo 2×) - adresa náhledu se tak nedá zneužít k výrobě libovolných velikostí.
 */
final class ImagePlaces
{
	/** Náhled ve formuláři a v gridu administrace */
	public const string PREVIEW = 'preview';

	/** Celá fotka pro výběr bodu ořezu */
	public const string FOCUS = 'focus';

	/** @var array<string, array{int, int, string}> místa administrace; projekt je může v konfiguraci přepsat */
	public const array DEFAULTS = [
		self::PREVIEW => [160, 120, 'cover'],
		self::FOCUS => [480, 360, 'fit'],
	];

	/** @var list<int> hustoty pixelů náhledů (srcset 1x a 2x) */
	public const array DENSITIES = [1, 2];

	/** @var array<string, ImagePlace> */
	private array $places = [];


	/**
	 * @param array<string, array<int|string, mixed>> $places místo => [šířka, výška, způsob, popisek] (způsob cover|fit,
	 *        výchozí cover; popisek volitelný)
	 */
	public function __construct(array $places)
	{
		foreach ($places + self::DEFAULTS as $name => $place) {
			$this->places[$name] = self::create((string) $name, $place);
		}
	}


	public function get(string $name): ImagePlace
	{
		return $this->places[$name] ?? throw new InvalidArgumentException("Neznámé místo fotky '$name' (fancyadmin.images.places).");
	}


	public function has(string $name): bool
	{
		return isset($this->places[$name]);
	}


	/** @return array<string, ImagePlace> */
	public function all(): array
	{
		return $this->places;
	}


	/** Rozměry náhledu (v pixelech) odpovídají některému místu v některé hustotě */
	public function matches(int $width, int $height, ImageMode $mode): bool
	{
		foreach ($this->places as $place) {
			foreach (self::DENSITIES as $density) {
				if ($place->mode === $mode && $place->width * $density === $width && $place->height * $density === $height) {
					return true;
				}
			}
		}
		return false;
	}


	/** @param array<int|string, mixed> $place */
	private static function create(string $name, array $place): ImagePlace
	{
		$place = array_values($place);
		[$width, $height] = [$place[0] ?? null, $place[1] ?? null];
		if (!preg_match('~^[A-Za-z][A-Za-z0-9_-]*$~', $name)) {
			throw new InvalidArgumentException("Místo fotky '$name': název jen z písmen, číslic, _ a - (fancyadmin.images.places).");
		}
		if (!is_int($width) || !is_int($height) || $width < 1 || $height < 1) {
			throw new InvalidArgumentException("Místo fotky '$name': čekám [šířka, výška] v kladných celých px (fancyadmin.images.places).");
		}
		$mode = ImageMode::tryFrom((string) ($place[2] ?? ImageMode::Cover->value))
			?? throw new InvalidArgumentException("Místo fotky '$name': způsob jen " . implode(' nebo ', array_column(ImageMode::cases(), 'value')) . ' (fancyadmin.images.places).');
		$label = $place[3] ?? null;
		if ($label !== null && !is_string($label)) {
			throw new InvalidArgumentException("Místo fotky '$name': popisek musí být text (fancyadmin.images.places).");
		}
		return new ImagePlace($name, $width, $height, $mode, $label);
	}
}
