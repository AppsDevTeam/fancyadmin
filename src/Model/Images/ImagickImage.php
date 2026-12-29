<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Images;

use Imagick;
use ImagickException;
use InvalidArgumentException;

/** Čtení a zápis fotek přes ImageMagick společné pro nahrání (ImageUpload) a náhledy (Thumbnails) */
final class ImagickImage
{
	/** @var array<string, string> přípona => kodér ImageMagicku */
	private const array CODERS = ['jpg' => 'JPEG', 'jpeg' => 'JPEG', 'png' => 'PNG', 'gif' => 'GIF', 'webp' => 'WEBP', 'heic' => 'HEIC', 'heif' => 'HEIC'];


	/**
	 * Cesta pro readImage() / pingImage() s kodérem podle přípony a prvním snímkem (animovaný GIF nebo WebP by se jinak
	 * zapsal jako sekvence). Bez kodéru volí ImageMagick podle obsahu - SVG nebo MVG uložené jako .png by vykreslil.
	 */
	public static function source(string $path, string $extension): string
	{
		$coder = self::CODERS[strtolower($extension)] ?? throw new InvalidArgumentException("Fotka s příponou '$extension' se nezpracovává.");
		return $coder . ':' . $path . '[0]';
	}


	/**
	 * Fotka pro web: CMYK na sRGB, bez metadat (EXIF včetně GPS, XMP, komentáře). Barevný profil RGB nebo šedi zůstane -
	 * fotka z iPhonu (Display P3) by bez něj v prohlížeči vybledla; profil CMYK po převodu k pixelům nepatří.
	 */
	public static function forWeb(Imagick $image): void
	{
		$icc = $image->getImageProfiles('icc', true)['icc'] ?? null;
		if ($image->getImageColorspace() === Imagick::COLORSPACE_CMYK) {
			$image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
			$icc = null;
		}
		$image->stripImage();
		// datový barevný prostor profilu (hlavička ICC, bajty 16-19) musí sedět na pixely, jinak ho ImageMagick odmítne
		$space = $image->getImageColorspace() === Imagick::COLORSPACE_GRAY ? 'GRAY' : 'RGB ';
		if (is_string($icc) && substr($icc, 16, 4) === $space) {
			try {
				$image->profileImage('icc', $icc);
			} catch (ImagickException) {
				// poškozený profil - fotka bez něj je pořád lepší než žádná
			}
		}
	}
}
