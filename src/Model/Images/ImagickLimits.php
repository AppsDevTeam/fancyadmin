<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Images;

use Imagick;
use Nette\Utils\FileSystem;

/** Limity ImageMagicku pro proces: paměť a disk pro to, co se do paměti nevejde (tempDir místo malého /tmp) */
final class ImagickLimits
{
	public static function apply(string $tempDir, int $memory, int $disk): void
	{
		FileSystem::createDir($tempDir);
		Imagick::setRegistry('temporary-path', $tempDir);
		Imagick::setResourceLimit(Imagick::RESOURCETYPE_MEMORY, $memory);
		Imagick::setResourceLimit(Imagick::RESOURCETYPE_DISK, $disk);
	}
}
