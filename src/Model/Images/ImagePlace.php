<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Images;

/**
 * Místo, kde web nebo administrace ukazuje nahranou fotku: největší velikost v CSS px a způsob zmenšení. Náhled 1×
 * má tyto rozměry, 2× (retina) dvojnásobné.
 */
final readonly class ImagePlace
{
	public function __construct(
		public string $name,
		public int $width,
		public int $height,
		public ImageMode $mode,
		/** Popisek v administraci (náhled ořezu u výběru bodu), překládá se; null = název místa */
		public ?string $label = null,
	) {
	}
}
