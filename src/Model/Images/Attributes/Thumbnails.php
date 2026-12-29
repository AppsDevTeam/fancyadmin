<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Images\Attributes;

use Attribute;

/**
 * Místa (fancyadmin.images.places), kde web ukazuje fotku z této vlastnosti entity (File). Podle něj vzniknou
 * náhledy hned po uložení ve formuláři (ImageFieldsTrait::saveImages()) i hromadně (fancyadmin:images:warm).
 *
 *     #[ORM\OneToOne(targetEntity: File::class, cascade: ['persist'], orphanRemoval: true)]
 *     #[Thumbnails(['team', 'profile'])]
 *     protected ?File $photo = null;
 *
 * Místo ImagePlaces::WIDTHS ('widths') = varianty šířek (images.widths) pro srcset s `w` (API).
 * async: náhledy po uložení vyrobí fronta (galerie s mnoha fotkami), formulář na ně nečeká.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Thumbnails
{
	/**
	 * @param list<string> $places
	 */
	public function __construct(
		public array $places,
		public bool $async = false,
	) {
	}
}
