<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Images;

/** Jak se fotka vejde do místa (ImagePlace) - náhled se jen zmenšuje, nikdy neořezává ani nezvětšuje */
enum ImageMode: string
{
	/** Pokryje celé místo. Ořez dělá CSS (object-fit: cover), bod ořezu je object-position (filtr thumbnailFocus). */
	case Cover = 'cover';

	/** Vejde se celé do místa (logo, výběr bodu ořezu) */
	case Fit = 'fit';
}
