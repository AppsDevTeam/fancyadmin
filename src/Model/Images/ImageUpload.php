<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Images;

use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Model\Entities\File;
use finfo;
use Imagick;
use Nette\Forms\Controls\UploadControl;
use Nette\Forms\Form;
use Nette\Forms\Helpers;
use Nette\Http\FileUpload;
use Nette\Utils\FileSystem;
use Nette\Utils\Strings;
use Throwable;
use Tracy\Debugger;
use Tracy\ILogger;

/**
 * Nahraná fotka v originální kvalitě: web ukazuje jen náhledy (Thumbnails), uložená fotka je jejich zdroj, proto se
 * změní, jen když musí:
 * - HEIC/HEIF (fotky z iPhonu; prohlížeče ho neumí) na JPEG,
 * - delší strana nad maxEdge se zmenší,
 * - orientace z EXIF se otočí do pixelů (fotka z telefonu by jinak byla mimo náhledy na boku).
 * Zpracovaná fotka je bez metadat (včetně GPS) a v sRGB nebo se svým barevným profilem (ImagickImage::forWeb()), ostatní
 * (a SVG, PDF a jiné soubory) se uloží beze změny.
 *
 * Paměť: JPEG se dekóduje rovnou zmenšený (jpeg:size), co se do paměti ImageMagicku nevejde, jde do tempDir na disk -
 * fotka 8000 × 6000 v plné velikosti jinak zaplní malý /tmp kontejneru.
 */
final class ImageUpload
{
	public const array HEIC_MIME_TYPES = ['image/heic', 'image/heif'];

	/** Rastrové formáty, které umí prohlížeče i ImageMagick */
	public const array IMAGE_MIME_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

	public const string SVG_MIME_TYPE = 'image/svg+xml';

	/** @var array<string, string> MIME typ obsahu => přípona uloženého souboru */
	private const array EXTENSIONS = [
		'image/jpeg' => 'jpg',
		'image/png' => 'png',
		'image/gif' => 'gif',
		'image/webp' => 'webp',
		'image/heic' => 'heic',
		'image/heif' => 'heif',
		self::SVG_MIME_TYPE => 'svg',
	];

	private const int JPEG_QUALITY = 90;

	/** Paměť ImageMagicku na jednu fotku, zbytek na disk do tempDir (nejvýš TEMP_DISK) */
	private const int MEMORY = 512 * 1024 * 1024;

	private const int TEMP_DISK = 2 * 1024 * 1024 * 1024;


	public function __construct(
		private readonly EntityManager $em,
		private readonly string $tempDir,
		private readonly int $maxEdge,
		private readonly int $maxPixels,
		private readonly int $maxFileSize,
	) {
	}


	/** maxFileSize, nejvýš upload_max_filesize - větší soubor PHP nepřijme a na vyšší pravidlo by Nette varovalo */
	public function getMaxFileSize(): int
	{
		$ini = Helpers::iniGetSize('upload_max_filesize');
		return $ini > 0 ? min($this->maxFileSize, $ini) : $this->maxFileSize;
	}


	/**
	 * Pravidla nahrávacího pole: obrázek (nebo HEIC, s $svg i SVG), velikost souboru, počet pixelů. Typ podle obsahu
	 * souboru (finfo), ne podle jména od uživatele.
	 */
	public function addRules(UploadControl $control, bool $svg = false): UploadControl
	{
		$types = [...self::IMAGE_MIME_TYPES, ...self::HEIC_MIME_TYPES, ...($svg ? [self::SVG_MIME_TYPE] : [])];
		return $control
			->addRule(Form::MimeType, 'fcadmin.images.errors.image', $types)
			->addRule(Form::MaxFileSize, 'fcadmin.images.errors.tooLarge', $this->getMaxFileSize())
			->addRule($this->fitsPixels(...), 'fcadmin.images.errors.pixels')
			->setHtmlAttribute('accept', implode(',', [...$types, '.heic', '.heif']));
	}


	/** Validátor pole: rozměry obrázku do maxPixels (getimagesize obrázek nedekóduje). HEIC rozměry nezjistí, projde. */
	public function fitsPixels(UploadControl $control): bool
	{
		$value = $control->getValue();
		foreach (is_array($value) ? $value : [$value] as $upload) {
			if ($upload instanceof FileUpload && $upload->isOk() && !$this->fitsPixelsFile($upload->getTemporaryFile())) {
				return false;
			}
		}
		return true;
	}


	/** Soubor do maxPixels (obrázek z editoru); co getimagesize nepřečte (HEIC, jiný soubor), projde */
	public function fitsPixelsFile(string $path): bool
	{
		$size = @getimagesize($path);
		return $size === false || $size[0] * $size[1] <= $this->maxPixels;
	}


	public function createFile(FileUpload $upload): File
	{
		$contentType = (string) $upload->getContentType();
		[$path, $name] = $this->prepare($upload->getTemporaryFile(), self::fileName($upload->getUntrustedName(), $contentType), $contentType);
		$file = $this->newFile();
		$file->setTemporaryFile($path, $name);
		return $file;
	}


	/**
	 * Soubor z disku stejnou cestou jako nahrání ve formuláři (jednorázový import). Zdroj se nejdřív zkopíruje do
	 * tempDir: kód releasu bývá jen pro čtení a File::setTemporaryFile() soubor přesouvá.
	 */
	public function createFileFromPath(string $path, string $name): File
	{
		FileSystem::createDir($this->tempDir);
		$copy = $this->tempDir . '/' . bin2hex(random_bytes(8)) . '_' . basename($path);
		FileSystem::copy($path, $copy);
		$contentType = (string) (new finfo(FILEINFO_MIME_TYPE))->file($copy);
		[$copy, $name] = $this->prepare($copy, self::fileName($name, $contentType), $contentType);
		$file = $this->newFile();
		$file->setTemporaryFile($copy, $name);
		return $file;
	}


	/**
	 * Jméno uloženého souboru: část před příponou přes webalize, přípona podle obsahu. Ne FileUpload::getSanitizedName() -
	 * volá isImage(), které potřebuje ext-gd.
	 */
	public static function fileName(string $untrustedName, string $contentType): string
	{
		$base = Strings::webalize(pathinfo($untrustedName, PATHINFO_FILENAME), lower: false);
		$extension = self::EXTENSIONS[$contentType] ?? Strings::webalize(pathinfo($untrustedName, PATHINFO_EXTENSION));
		return ($base === '' ? 'file' : $base) . ($extension !== '' ? '.' . $extension : '');
	}


	/**
	 * Soubor připravený k uložení: obrázek, který je potřeba zpracovat (HEIC, nad maxEdge, otočený v EXIF), jako nový
	 * soubor v tempDir s příponou podle výsledku; ostatní soubory beze změny.
	 *
	 * @return array{string, string} cesta, jméno souboru
	 */
	public function prepare(string $path, string $name, string $contentType): array
	{
		$heic = in_array($contentType, self::HEIC_MIME_TYPES, true);
		if (!$heic && !in_array($contentType, self::IMAGE_MIME_TYPES, true)) {
			return [$path, $name];
		}
		$size = @getimagesize($path);
		$source = ImagickImage::source($path, self::EXTENSIONS[$contentType]);
		if (!$heic && $size !== false && max($size[0], $size[1]) <= $this->maxEdge && !self::isRotated($source)) {
			return [$path, $name];
		}

		try {
			[$target, $extension] = $this->process($source, $heic, $size);
		} catch (Throwable $e) {
			// fotku, kterou ImageMagick nezvládne (poškozená, nad limit policy), uloží, jak přišla
			Debugger::log('Fotku ' . $name . ' se nepodařilo zpracovat, uložena původní: ' . $e->getMessage(), ILogger::WARNING);
			return [$path, $name];
		}
		return [$target, (string) preg_replace('~\.[a-z0-9]+$~i', '', $name) . '.' . $extension];
	}


	private function newFile(): File
	{
		$class = $this->em->findEntityClassByInterface(File::class);
		/** @var File */
		return new $class();
	}


	/** Orientace z EXIF jiná než výchozí (jen hlavička, obrázek se nedekóduje); $source z ImagickImage::source() */
	private static function isRotated(string $source): bool
	{
		try {
			$image = new Imagick();
			$image->pingImage($source);
			$orientation = $image->getImageOrientation();
			$image->clear();
			return $orientation > Imagick::ORIENTATION_TOPLEFT;
		} catch (Throwable) {
			return false;
		}
	}


	/**
	 * @param string $source z ImagickImage::source()
	 * @param array<int|string, mixed>|false $size getimagesize()
	 * @return array{string, string} cesta, přípona
	 */
	private function process(string $source, bool $heic, array|false $size): array
	{
		ImagickLimits::apply($this->tempDir, self::MEMORY, self::TEMP_DISK);

		$image = new Imagick();
		try {
			if (!$heic && $size !== false && ($size[2] ?? null) === IMAGETYPE_JPEG && max((int) $size[0], (int) $size[1]) > $this->maxEdge) {
				// libjpeg dekóduje rovnou zmenšené (1/2, 1/4, 1/8) na nejmenší velikost aspoň takovou
				$ratio = $this->maxEdge / max((int) $size[0], (int) $size[1]);
				$image->setOption('jpeg:size', (int) ceil((int) $size[0] * $ratio) . 'x' . (int) ceil((int) $size[1] * $ratio));
			}
			$image->readImage($source);
			$image->autoOrient();
			if (max($image->getImageWidth(), $image->getImageHeight()) > $this->maxEdge) {
				$image->resizeImage($this->maxEdge, $this->maxEdge, Imagick::FILTER_LANCZOS, 1, true);
			}
			// průhlednost (PNG, WebP, GIF) zůstane v PNG, fotka jde do JPEG
			$extension = !$heic && $image->getImageAlphaChannel() ? 'png' : 'jpg';
			$image->setImageFormat($extension === 'png' ? 'png' : 'jpeg');
			$image->setImageCompressionQuality(self::JPEG_QUALITY);
			ImagickImage::forWeb($image);
			$target = $this->tempDir . '/' . bin2hex(random_bytes(8)) . '.' . $extension;
			$image->writeImage($target);
		} finally {
			$image->clear();
		}
		return [$target, $extension];
	}
}
