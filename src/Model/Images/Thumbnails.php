<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Images;

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Model\Entities\File;
use ADT\FancyAdmin\Model\Entities\Traits\HasImageFocus;
use ADT\Files\Storage\Storage;
use Imagick;
use ImagickException;
use LogicException;
use Nette\DI\Container;
use Nette\Utils\FileSystem;
use Throwable;
use Tracy\Debugger;
use Tracy\ILogger;

/**
 * WebP náhledy nahraných fotek pro místa z konfigurace (ImagePlaces), 1× a 2× (retina):
 *
 *     <img src={$file|thumbnail:team} srcset={$file|thumbnailSrcset:team} style={$file|thumbnailFocus} alt="">
 *
 * Šablona jen poskládá adresu - na úložiště (disk, S3) při vykreslení nesahá. Náhled vznikne:
 * - po uložení fotky ve formuláři (schedule(), ThumbnailListener), u galerií přes frontu,
 * - při prvním požadavku na jeho adresu (ThumbnailPresenter, create()) - když po uložení nevznikl nebo se změnily
 *   rozměry místa,
 * - hromadně příkazem fancyadmin:images:warm.
 * Náhled se jen zmenšuje (nikdy nezvětšuje ani neořezává) a má stejný poměr stran jako originál, ořez a bod ořezu dělá
 * CSS. Otočení z EXIF se použije i u fotek uložených beze změny. Soukromé a archivované soubory náhledy nemají (byly by
 * veřejné) - adresa vede na originál jako bez modulu.
 */
final class Thumbnails
{
	/** Callback fronty (náhledy galerií po uložení) */
	public const string QUEUE_CALLBACK = 'fancyadminWarmThumbnails';

	/** Přípony originálů, ze kterých vzniká náhled; ostatní (SVG, PDF) web ukazuje jako originál */
	public const array SOURCE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif'];

	/** <jméno originálu bez přípony>_<šířka>x<výška>_<způsob>_<přípona originálu>.webp */
	private const string NAME = '~^(?<original>[A-Za-z0-9_][A-Za-z0-9_./-]*)_(?<width>[1-9]\d{0,4})x(?<height>[1-9]\d{0,4})_(?<mode>cover|fit)_(?<extension>[A-Za-z0-9]+)\.webp$~D';

	/** Paměť ImageMagicku na jeden náhled, zbytek na disk do tempDir */
	private const int MEMORY = 256 * 1024 * 1024;

	private const int TEMP_DISK = 1024 * 1024 * 1024;

	/** Jak dlouho se náhled, který nešel vyrobit, znovu nezkouší - poškozená fotka by se jinak dekódovala s každou stránkou */
	private const int FAILED_TTL = 3600;

	/** @var list<array{File, list<string>, bool}> náhledy k výrobě po flush */
	private array $scheduled = [];


	public function __construct(
		private readonly ImagePlaces $places,
		private readonly Storage $thumbnailStorage,
		private readonly Storage $originalStorage,
		private readonly string $tempDir,
		private readonly int $quality,
		private readonly EntityManager $em,
		// fronta až při použití: služby fronty můžou záviset na službách, které chtějí náhledy (filtry v šablonách e-mailů)
		private readonly Container $container,
	) {
		// náhledy uvnitř úložiště originálů: adresa náhledu náhledu by byla platná a dala by se zanořovat donekonečna
		$originals = rtrim($originalStorage->getPath(''), '/') . '/';
		if (str_starts_with(rtrim($thumbnailStorage->getPath(''), '/') . '/', $originals)) {
			throw new LogicException("fancyadmin: úložiště náhledů leží v úložišti originálů ($originals) - nastavte images.thumbnailStorage mimo něj. Viz docs/images.md.");
		}
	}


	public function getPlaces(): ImagePlaces
	{
		return $this->places;
	}


	/** Latte filtr thumbnail: adresa náhledu pro místo; fotka, ze které náhled nevzniká (SVG), jako originál */
	public function url(?File $file, string $place, int $density = 1): string
	{
		if ($file === null) {
			return '';
		}
		$name = $this->name($file, $this->places->get($place), $density);
		return $name !== null ? ($this->thumbnailStorage->getUrl($name) ?? $file->getUrl()) : $file->getUrl();
	}


	/** Latte filtr thumbnailSrcset: „<1×> 1x, <2×> 2x“; null = bez srcset (Latte atribut vynechá) */
	public function srcset(?File $file, string $place): ?string
	{
		if ($file === null || $this->name($file, $this->places->get($place), 1) === null) {
			return null;
		}
		return implode(', ', array_map(fn(int $density) => $this->url($file, $place, $density) . ' ' . $density . 'x', ImagePlaces::DENSITIES));
	}


	/**
	 * Latte filtr thumbnailFocus: bod ořezu jako `object-position` (soubor s HasImageFocus); bez bodu null a Latte
	 * atribut vynechá. Náhled má stejný poměr stran jako originál, procenta na něm sedí.
	 */
	public function focus(?File $file): ?string
	{
		$position = $this->objectPosition($file);
		return $position === null ? null : 'object-position: ' . $position;
	}


	/**
	 * Bod ořezu jako hodnota CSS `object-position` („30% 70%“), null = bez bodu. Pro stránky s CSP bez 'unsafe-inline'
	 * (atribut style prohlížeč zahodí): do data atributu a nastavit přes CSSOM (el.style.objectPosition).
	 */
	public function objectPosition(?File $file): ?string
	{
		return $file instanceof HasImageFocus ? $file->getObjectPosition() : null;
	}


	/**
	 * Jméno náhledu v úložišti; null = z tohoto souboru náhled nevzniká (SVG, PDF, bez přípony, ještě neuložený,
	 * soukromý nebo archivovaný - náhled by byl veřejný)
	 */
	public function name(File $file, ImagePlace $place, int $density): ?string
	{
		if ($file->getIsPrivate() || $file->getIsArchived()) {
			return null;
		}
		return $this->nameFor($file->getFilename(), $place, $density);
	}


	/**
	 * Rozbor jména náhledu (adresa z url()).
	 *
	 * @return array{original: string, width: int, height: int, mode: ImageMode}|null null = není to náhled některého místa
	 */
	public function parse(string $thumbnail): ?array
	{
		if (!preg_match(self::NAME, $thumbnail, $m) || str_contains($thumbnail, '..') || str_contains($thumbnail, '/.')
			|| !in_array(strtolower($m['extension']), self::SOURCE_EXTENSIONS, true)
		) {
			return null;
		}
		$mode = ImageMode::from($m['mode']);
		if (!$this->places->matches((int) $m['width'], (int) $m['height'], $mode)) {
			return null;
		}
		return ['original' => $m['original'] . '.' . $m['extension'], 'width' => (int) $m['width'], 'height' => (int) $m['height'], 'mode' => $mode];
	}


	/**
	 * Vyrobí náhled podle jména, pokud ještě není (ThumbnailPresenter). Souběžné požadavky na stejný náhled ho vyrobí
	 * jednou, náhled, který nešel vyrobit (chyba se zaloguje), se hodinu znovu nezkouší.
	 *
	 * @return bool false = jméno není náhled některého místa, nebo k němu není originál
	 * @throws ImagickException originál nejde přečíst
	 */
	public function create(string $thumbnail): bool
	{
		$parsed = $this->parse($thumbnail);
		if ($parsed === null || $this->originalStorage->getSize($parsed['original']) === null) {
			return false;
		}
		if ($this->exists($thumbnail)) {
			return true;
		}

		$failed = $this->tempDir . '/failed/' . sha1($thumbnail);
		if (@filemtime($failed) > time() - self::FAILED_TTL) {
			throw new ImagickException('Náhled ' . $thumbnail . ' se nedávno nepodařilo vyrobit, další pokus až za hodinu.');
		}
		$lock = $this->lock($thumbnail);
		try {
			// souběžný požadavek ho mezitím mohl vyrobit
			if (!$this->exists($thumbnail)) {
				$this->generate($parsed['original'], $thumbnail, $parsed['width'], $parsed['height'], $parsed['mode']);
			}
		} catch (ImagickException $e) {
			Debugger::log($e, ILogger::WARNING);
			FileSystem::write($failed, '');
			throw $e;
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
		return true;
	}


	/**
	 * Náhledy míst fotky (1× i 2×), které ještě nejsou. Chyba jednoho náhledu (poškozená fotka, nedostupné úložiště) se
	 * jen zaloguje - vznikne při prvním požadavku, případně se tam ukáže originál.
	 *
	 * @param list<string> $places
	 */
	public function warm(File $file, array $places): void
	{
		foreach (array_unique($places) as $placeName) {
			foreach (ImagePlaces::DENSITIES as $density) {
				$name = null;
				try {
					// místo z #[Thumbnails] přejmenované v konfiguraci nesmí shodit uložení ani úlohu fronty
					$place = $this->places->get($placeName);
					$name = $this->name($file, $place, $density);
					if ($name === null) {
						return;
					}
					if ($this->thumbnailStorage->getSize($name) === null) {
						$this->generate($file->getFilename(), $name, $place->width * $density, $place->height * $density, $place->mode);
					}
				} catch (Throwable $e) {
					Debugger::log('Náhled ' . ($name ?? $file->getFilename() . ' (' . $placeName . ')') . ' se nepodařilo vytvořit: ' . $e->getMessage(), ILogger::WARNING);
				}
			}
		}
	}


	/**
	 * Náhledy k výrobě po uložení - soubor je v úložišti až po flush, ThumbnailListener je pak vyrobí (s $async fronta).
	 *
	 * @param list<string> $places
	 */
	public function schedule(File $file, array $places, bool $async = false): void
	{
		$this->scheduled[] = [$file, $places, $async];
	}


	/** @internal ThumbnailListener po flush */
	public function processScheduled(): void
	{
		$scheduled = $this->scheduled;
		$this->scheduled = [];
		foreach ($scheduled as [$file, $places, $async]) {
			// soubor se nakonec neuložil (výjimka, odebrán před flush); soukromé soubory náhledy nemají
			if ($file->getId() === null || $file->getFilename() === '' || $file->getIsPrivate() || $file->getIsArchived()) {
				continue;
			}
			if ($async) {
				$this->container->getByType(BackgroundQueue::class)->publish(self::QUEUE_CALLBACK, ['fileId' => $file->getId(), 'places' => array_values($places)]);
			} else {
				$this->warm($file, $places);
			}
		}
	}


	/**
	 * Callback fronty QUEUE_CALLBACK.
	 *
	 * @param list<string> $places
	 */
	public function process(int|string $fileId, array $places): void
	{
		/** @var class-string<File> $class */
		$class = $this->em->findEntityClassByInterface(File::class);
		$file = $this->em->find($class, $fileId);
		if ($file instanceof File) {
			$this->warm($file, $places);
		}
	}


	/** Smaže náhledy souboru pro všechna místa z konfigurace (ThumbnailListener po smazání souboru) */
	public function deleteFor(string $filename): void
	{
		foreach ($this->places->all() as $place) {
			foreach (ImagePlaces::DENSITIES as $density) {
				$name = $this->nameFor($filename, $place, $density);
				if ($name === null) {
					return;
				}
				try {
					$this->thumbnailStorage->delete($name);
				} catch (Throwable $e) {
					Debugger::log('Náhled ' . $name . ' se nepodařilo smazat: ' . $e->getMessage(), ILogger::WARNING);
				}
			}
		}
	}


	/**
	 * Náhled v úložišti, který už nikdo nepotřebuje (fancyadmin:images:cleanup): rozměry nejsou žádného místa, nebo
	 * chybí originál. null = soubor není náhled (jiné jméno) - úklid na něj nesahá.
	 */
	public function isOrphan(string $thumbnail): ?bool
	{
		if (!preg_match(self::NAME, $thumbnail, $m)) {
			return null;
		}
		$parsed = $this->parse($thumbnail);
		return $parsed === null || $this->originalStorage->getSize($parsed['original']) === null;
	}


	public function getThumbnailStorage(): Storage
	{
		return $this->thumbnailStorage;
	}


	/** Adresa originálu náhledu (fotka, ze které náhled nejde vyrobit - prohlížeč ji ukázat může) */
	public function getOriginalUrl(string $thumbnail): ?string
	{
		$parsed = $this->parse($thumbnail);
		return $parsed !== null && $this->originalStorage->getSize($parsed['original']) !== null ? $this->originalStorage->getUrl($parsed['original']) : null;
	}


	private function nameFor(string $filename, ImagePlace $place, int $density): ?string
	{
		$extension = pathinfo($filename, PATHINFO_EXTENSION);
		if ($filename === '' || !in_array(strtolower($extension), self::SOURCE_EXTENSIONS, true)) {
			return null;
		}
		return substr($filename, 0, -strlen($extension) - 1)
			. '_' . ($place->width * $density) . 'x' . ($place->height * $density) . '_' . $place->mode->value . '_' . $extension . '.webp';
	}


	/** @throws ImagickException */
	private function generate(string $original, string $thumbnail, int $width, int $height, ImageMode $mode): void
	{
		ImagickLimits::apply($this->tempDir, self::MEMORY, self::TEMP_DISK);
		$target = $this->tempDir . '/' . bin2hex(random_bytes(8)) . '.webp';
		$path = $this->originalStorage->getPath($original);
		// ImageMagick nečte s3:// ani jiné proudy - originál z takového úložiště jde nejdřív do tempDir
		$copy = str_contains($path, '://') ? $this->download($original) : null;

		$source = ImagickImage::source($copy ?? $path, pathinfo($original, PATHINFO_EXTENSION));
		$image = new Imagick();
		try {
			$decodeSize = self::decodeSize($source, $width, $height, $mode);
			if ($decodeSize !== null) {
				$image->setOption('jpeg:size', $decodeSize);
			}
			$image->readImage($source);
			$image->autoOrient();
			$ratio = self::ratio($image, $width, $height, $mode);
			if ($decodeSize !== null && $ratio > 1) {
				// sestavení ImageMagicku jpeg:size chápou různě a některé dekódují menší, než je potřeba - pak celé
				$image->clear();
				$image = new Imagick();
				$image->readImage($source);
				$image->autoOrient();
				$ratio = self::ratio($image, $width, $height, $mode);
			}
			[$sourceWidth, $sourceHeight] = [$image->getImageWidth(), $image->getImageHeight()];
			if ($ratio < 1) {
				$image->resizeImage(max(1, (int) round($sourceWidth * $ratio)), max(1, (int) round($sourceHeight * $ratio)), Imagick::FILTER_LANCZOS, 1);
			}
			$image->setImageFormat('webp');
			$image->setImageCompressionQuality($this->quality);
			ImagickImage::forWeb($image);
			$image->writeImage($target);
			$this->thumbnailStorage->put($thumbnail, $target, 'image/webp');
		} finally {
			$image->clear();
			@unlink($target);
			if ($copy !== null) {
				@unlink($copy);
			}
		}
	}


	/** Zmenšení fotky na náhled: cover pokryje místo, fit se do něj vejde; nad 1 = fotka je menší než místo */
	private static function ratio(Imagick $image, int $width, int $height, ImageMode $mode): float
	{
		[$sourceWidth, $sourceHeight] = [$image->getImageWidth(), $image->getImageHeight()];
		return $mode === ImageMode::Cover
			? max($width / $sourceWidth, $height / $sourceHeight)
			: min($width / $sourceWidth, $height / $sourceHeight);
	}


	/**
	 * jpeg:size pro JPEG: celá fotka zmenšená na velikost, kterou náhled potřebuje (po otočení z EXIF) - libjpeg ji
	 * dekóduje rovnou zmenšenou (po osminách). Rozměry celé fotky, ne náhledu: verze ImageMagicku chápou jpeg:size různě
	 * (aspoň v obou rozměrech, nebo v jednom), u celé fotky vyjde obojí stejně. Kdyby i tak dekódoval menší, generate()
	 * fotku přečte celou.
	 */
	private static function decodeSize(string $source, int $width, int $height, ImageMode $mode): ?string
	{
		$ping = new Imagick();
		try {
			$ping->pingImage($source);
			if ($ping->getImageFormat() !== 'JPEG') {
				return null;
			}
			[$sourceWidth, $sourceHeight] = [$ping->getImageWidth(), $ping->getImageHeight()];
			$rotated = in_array($ping->getImageOrientation(), [Imagick::ORIENTATION_LEFTTOP, Imagick::ORIENTATION_RIGHTTOP, Imagick::ORIENTATION_RIGHTBOTTOM, Imagick::ORIENTATION_LEFTBOTTOM], true);
		} catch (ImagickException) {
			return null;
		} finally {
			$ping->clear();
		}
		[$orientedWidth, $orientedHeight] = $rotated ? [$sourceHeight, $sourceWidth] : [$sourceWidth, $sourceHeight];
		$ratio = $mode === ImageMode::Cover
			? max($width / $orientedWidth, $height / $orientedHeight)
			: min($width / $orientedWidth, $height / $orientedHeight);
		return $ratio < 1 ? (int) ceil($sourceWidth * $ratio) . 'x' . (int) ceil($sourceHeight * $ratio) : null;
	}


	private function download(string $original): string
	{
		$copy = $this->tempDir . '/' . bin2hex(random_bytes(8)) . '_' . basename($original);
		$source = $this->originalStorage->read($original);
		$target = fopen($copy, 'wb');
		try {
			if ($target === false || stream_copy_to_stream($source, $target) === false) {
				@unlink($copy);
				throw new LogicException("Originál $original se nepodařilo stáhnout do $copy.");
			}
		} finally {
			if (is_resource($target)) {
				fclose($target);
			}
			if (is_resource($source)) {
				fclose($source);
			}
		}
		return $copy;
	}


	/** @phpstan-impure */
	private function exists(string $thumbnail): bool
	{
		return $this->thumbnailStorage->getSize($thumbnail) !== null;
	}


	/**
	 * Zámek výroby náhledu - souběžné požadavky na tentýž chybějící náhled počkají a vezmou hotový. 256 souborů zámků
	 * (podle začátku hashe jména), ne soubor na náhled: náhledy různých fotek se se stejným zámkem vyrábějí po sobě.
	 *
	 * @return resource
	 */
	private function lock(string $thumbnail)
	{
		FileSystem::createDir($this->tempDir . '/locks');
		$lock = fopen($this->tempDir . '/locks/' . substr(sha1($thumbnail), 0, 2), 'c');
		if ($lock === false || !flock($lock, LOCK_EX)) {
			throw new LogicException('Zámek náhledu ' . $thumbnail . ' v ' . $this->tempDir . '/locks nejde vytvořit.');
		}
		return $lock;
	}
}
