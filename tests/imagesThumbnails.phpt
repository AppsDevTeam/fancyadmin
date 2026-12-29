<?php

declare(strict_types=1);

use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Model\Entities\File;
use ADT\FancyAdmin\Model\Entities\FileImageFocusTrait;
use ADT\FancyAdmin\Model\Entities\Traits\HasImageFocus;
use ADT\FancyAdmin\Model\Images\ImagePlaces;
use ADT\FancyAdmin\Model\Images\Thumbnails;
use ADT\Files\Entities\FileTrait;
use ADT\Files\Storage\LocalStorage;
use ADT\Files\Storage\Storage;
use Nette\DI\Container;
use Nette\Utils\FileSystem;
use Tester\Assert;
use Tester\Environment;

/**
 * Náhledy fotek (Thumbnails): adresa bez sahání na úložiště, výroba jen pro rozměry míst, otočení z EXIF, jen
 * zmenšení, originál z úložiště bez cesty na disku (S3), smazání a úklid.
 */

require __DIR__ . '/bootstrap.php';

if (!extension_loaded('imagick')) {
	Environment::skip('Náhledy dělá ImageMagick (rozšíření imagick).');
}

Tracy\Debugger::$logDirectory = sys_get_temp_dir() . '/fa-images-log-' . getmypid();
FileSystem::createDir(Tracy\Debugger::$logDirectory);

class ThumbFile implements File
{
	use FileTrait;

	public function getId(): int
	{
		return 1;
	}

	public function isNew(): bool
	{
		return false;
	}
}

class ThumbFocusFile extends ThumbFile implements HasImageFocus
{
	use FileImageFocusTrait;
}

/** Úložiště bez cesty na disku (S3) - originál jde přes read() */
final class StreamOnlyStorage implements Storage
{
	public function __construct(private readonly LocalStorage $inner)
	{
	}

	public function put(string $name, string $localPath, ?string $contentType = null, ?string $md5 = null): void
	{
		$this->inner->put($name, $localPath, $contentType, $md5);
	}

	public function read(string $name)
	{
		return $this->inner->read($name);
	}

	public function getSize(string $name): ?int
	{
		return $this->inner->getSize($name);
	}

	public function delete(string $name): void
	{
		$this->inner->delete($name);
	}

	public function getPath(string $name): string
	{
		return 's3://bucket/' . $name;
	}

	public function getUrl(string $name): ?string
	{
		return $this->inner->getUrl($name);
	}

	public function list(): iterable
	{
		return $this->inner->list();
	}
}

/**
 * JPEG s tagem EXIF Orientation jako z telefonu - ImageMagick ho do nového obrázku sám nezapíše. Segment APP1 hned za
 * SOI: „Exif\0\0“, hlavička TIFF (little endian), IFD0 s jedinou položkou 0x0112 (SHORT).
 */
function exifOrientation(string $jpeg, int $orientation): string
{
	$tiff = 'II' . pack('v', 42) . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);
	$payload = "Exif\0\0" . $tiff;
	return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
}

final class ThumbEnv
{
	public string $dir;
	public LocalStorage $originals;
	public LocalStorage $thumbs;
	public Thumbnails $thumbnails;

	public function __construct(?Storage $originals = null)
	{
		$this->dir = sys_get_temp_dir() . '/fa-thumbs-' . bin2hex(random_bytes(6));
		$this->originals = new LocalStorage($this->dir . '/files', '/data/files');
		$this->thumbs = new LocalStorage($this->dir . '/thumbs', '/data/thumbnails');
		$this->thumbnails = new Thumbnails(
			new ImagePlaces(['team' => [100, 80], 'logo' => [60, 30, 'fit', 'Logo v pásu'], 'banner' => [200, 40]]),
			$this->thumbs,
			$originals ?? $this->originals,
			$this->dir . '/temp',
			82,
			(new ReflectionClass(EntityManager::class))->newInstanceWithoutConstructor(),
			new Container(),
		);
	}

	public function __destruct()
	{
		FileSystem::delete($this->dir);
	}

	/** Originál v úložišti; orientace = hodnota EXIF Orientation */
	public function original(string $name, int $width, int $height, int $orientation = Imagick::ORIENTATION_TOPLEFT, string $format = 'jpeg'): ThumbFile
	{
		$image = new Imagick();
		$image->newImage($width, $height, new ImagickPixel('#3366cc'));
		$image->setImageFormat($format);
		$path = $this->dir . '/source-' . bin2hex(random_bytes(4));
		FileSystem::createDir($this->dir);
		$image->writeImage($path);
		if ($orientation !== Imagick::ORIENTATION_TOPLEFT) {
			FileSystem::write($path, exifOrientation(FileSystem::read($path), $orientation));
		}
		$this->originals->put($name, $path);
		unlink($path);
		return self::file($name, $this->originals);
	}

	public static function file(string $name, Storage $storage, string $class = ThumbFile::class): ThumbFile
	{
		/** @var ThumbFile $file */
		$file = new $class();
		$file->setFilename($name);
		$file->setStorage($storage);
		return $file;
	}

	/** @return array{int, int} */
	public function size(string $thumbnail): array
	{
		$image = new Imagick($this->dir . '/thumbs/' . $thumbnail);
		Assert::same('WEBP', $image->getImageFormat());
		return [$image->getImageWidth(), $image->getImageHeight()];
	}
}


test('adresa náhledu 1× a 2× bez sahání na úložiště, srcset s hustotami', function () {
	$env = new ThumbEnv();
	$file = ThumbEnv::file('12/345_ab12c_foto.jpg', $env->originals);

	Assert::same('/data/thumbnails/12/345_ab12c_foto_100x80_cover_jpg.webp', $env->thumbnails->url($file, 'team'));
	Assert::same('/data/thumbnails/12/345_ab12c_foto_200x160_cover_jpg.webp', $env->thumbnails->url($file, 'team', 2));
	Assert::same('/data/thumbnails/12/345_ab12c_foto_100x80_cover_jpg.webp 1x, /data/thumbnails/12/345_ab12c_foto_200x160_cover_jpg.webp 2x', $env->thumbnails->srcset($file, 'team'));
	Assert::same('/data/thumbnails/12/345_ab12c_foto_60x30_fit_jpg.webp', $env->thumbnails->url($file, 'logo'));
	Assert::false(is_dir($env->dir . '/thumbs'));
});


test('SVG a soubory bez přípony náhled nemají - originál, bez srcset; bez souboru prázdno', function () {
	$env = new ThumbEnv();
	$svg = ThumbEnv::file('1/logo.svg', $env->originals);

	Assert::same('/data/files/1/logo.svg', $env->thumbnails->url($svg, 'logo'));
	Assert::null($env->thumbnails->srcset($svg, 'logo'));
	Assert::same('', $env->thumbnails->url(null, 'team'));
	Assert::null($env->thumbnails->srcset(null, 'team'));
});


test('neznámé místo je chyba šablony', function () {
	$env = new ThumbEnv();
	Assert::exception(fn() => $env->thumbnails->url(ThumbEnv::file('1/a.jpg', $env->originals), 'hero'), InvalidArgumentException::class, "Neznámé místo fotky 'hero'%a%");
});


test('soukromý soubor náhled nedostane - byl by veřejný; adresa vede na originál jako bez modulu', function () {
	$env = new ThumbEnv();
	$file = ThumbEnv::file('1/a.jpg', $env->originals);
	$file->setIsPrivate(true);
	Assert::same('/data/files/1/a.jpg', $env->thumbnails->url($file, 'team'));
	Assert::null($env->thumbnails->srcset($file, 'team'));
	$env->thumbnails->warm($file, ['team']);
	Assert::same([], iterator_to_array($env->thumbs->list()));
});


test('úložiště náhledů uvnitř úložiště originálů Thumbnails odmítne - náhled náhledu by byla platná adresa', function () {
	$dir = sys_get_temp_dir() . '/fa-nested-' . bin2hex(random_bytes(4));
	$create = fn(LocalStorage $thumbs, LocalStorage $originals) => new Thumbnails(new ImagePlaces([]), $thumbs, $originals, $dir . '/temp', 82,
		(new ReflectionClass(EntityManager::class))->newInstanceWithoutConstructor(), new Container());
	Assert::exception(fn() => $create(new LocalStorage($dir . '/data/thumbnails', '/data/thumbnails'), new LocalStorage($dir . '/data', '/data')), LogicException::class, '%a%leží v úložišti originálů%a%');
	Assert::exception(fn() => $create(new LocalStorage($dir . '/data', '/data'), new LocalStorage($dir . '/data/', '/data')), LogicException::class);
	Assert::noError(fn() => $create(new LocalStorage($dir . '/data/thumbnails', '/data/thumbnails'), new LocalStorage($dir . '/data/files', '/data/files')));
	Assert::noError(fn() => $create(new LocalStorage($dir . '/data/files-thumbnails', '/x'), new LocalStorage($dir . '/data/files', '/data/files')));
});


test('bod ořezu jako object-position jen u souboru s HasImageFocus a vybraným bodem', function () {
	$env = new ThumbEnv();
	/** @var ThumbFocusFile $file */
	$file = ThumbEnv::file('1/a.jpg', $env->originals, ThumbFocusFile::class);

	Assert::null($env->thumbnails->focus($file));
	$file->setFocus(30, 70);
	Assert::same('object-position: 30% 70%', $env->thumbnails->focus($file));
	$file->setFocus(30, null);
	Assert::null($env->thumbnails->focus($file));
	Assert::null($env->thumbnails->focus(ThumbEnv::file('1/a.jpg', $env->originals)));
	Assert::null($env->thumbnails->focus(null));
});


test('rozbor jména: jen rozměry míst v hustotě 1× a 2×, bez cesty ven, jen rastrové originály', function () {
	$env = new ThumbEnv();
	$parsed = $env->thumbnails->parse('12/345_foto_200x160_cover_JPG.webp');
	Assert::same('12/345_foto.JPG', $parsed['original']);
	Assert::same([200, 160], [$parsed['width'], $parsed['height']]);

	Assert::null($env->thumbnails->parse('12/345_foto_300x240_cover_jpg.webp'), 'rozměr žádného místa');
	Assert::null($env->thumbnails->parse('12/345_foto_100x80_fit_jpg.webp'), 'jiný způsob');
	Assert::null($env->thumbnails->parse('../345_foto_100x80_cover_jpg.webp'));
	Assert::null($env->thumbnails->parse('12/../../345_foto_100x80_cover_jpg.webp'));
	Assert::null($env->thumbnails->parse('12/.env_100x80_cover_jpg.webp'));
	Assert::null($env->thumbnails->parse('12/345_foto_100x80_cover_svg.webp'));
	Assert::null($env->thumbnails->parse('12/345_foto.jpg'));
});


test('cover pokryje místo, fit se vejde; jen zmenšení, poměr stran zůstane', function () {
	$env = new ThumbEnv();
	$env->original('1/big.jpg', 1200, 900);
	$env->original('1/small.png', 50, 40, format: 'png');

	Assert::true($env->thumbnails->create('1/big_200x160_cover_jpg.webp'));
	Assert::same([213, 160], $env->size('1/big_200x160_cover_jpg.webp'));
	Assert::true($env->thumbnails->create('1/big_60x30_fit_jpg.webp'));
	Assert::same([40, 30], $env->size('1/big_60x30_fit_jpg.webp'));
	Assert::true($env->thumbnails->create('1/small_200x160_cover_png.webp'));
	Assert::same([50, 40], $env->size('1/small_200x160_cover_png.webp'), 'malá fotka se nezvětší');
});


test('otočení z EXIF i u originálu uloženého beze změny', function () {
	$env = new ThumbEnv();
	// na šířku uložené pixely, EXIF říká otočit o 90°
	$env->original('1/phone.jpg', 300, 200, Imagick::ORIENTATION_RIGHTTOP);

	Assert::true($env->thumbnails->create('1/phone_100x80_cover_jpg.webp'));
	[$width, $height] = $env->size('1/phone_100x80_cover_jpg.webp');
	Assert::true($height > $width, "náhled na výšku, je {$width}x{$height}");
});


test('otočení z EXIF prohodí strany: JPEG se dekóduje dost velký i pro místo na šířku z fotky na výšku', function () {
	$env = new ThumbEnv();
	// po otočení 300 × 400, místo 200 × 40 cover potřebuje šířku 200
	$env->original('1/tall.jpg', 400, 300, Imagick::ORIENTATION_RIGHTTOP);
	Assert::true($env->thumbnails->create('1/tall_200x40_cover_jpg.webp'));
	[$width, $height] = $env->size('1/tall_200x40_cover_jpg.webp');
	Assert::true($width >= 200 && $height > $width, "náhled {$width}x{$height}");
});


test('kodér podle přípony: SVG uložené jako .png se nevykreslí, chyba se hodinu znovu nezkouší', function () {
	$env = new ThumbEnv();
	FileSystem::write($env->dir . '/fake.png', '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300"><rect width="400" height="300"/></svg>');
	$env->originals->put('1/fake.png', $env->dir . '/fake.png');

	Assert::exception(fn() => $env->thumbnails->create('1/fake_100x80_cover_png.webp'), ImagickException::class, 'improper image header%a%');
	Assert::null($env->thumbs->getSize('1/fake_100x80_cover_png.webp'));
	Assert::exception(fn() => $env->thumbnails->create('1/fake_100x80_cover_png.webp'), ImagickException::class, '%a%nedávno nepodařilo%a%');
});


test('barevný profil RGB v náhledu zůstane', function () {
	$icc = '/usr/share/color/icc/ghostscript/a98.icc';
	if (!is_file($icc)) {
		return;
	}
	$env = new ThumbEnv();
	$image = new Imagick();
	$image->newImage(400, 300, new ImagickPixel('#3366cc'));
	$image->setImageFormat('jpeg');
	$image->profileImage('icc', FileSystem::read($icc));
	FileSystem::write($env->dir . '/p3.jpg', $image->getImageBlob());
	$env->originals->put('1/p3.jpg', $env->dir . '/p3.jpg');

	Assert::true($env->thumbnails->create('1/p3_100x80_cover_jpg.webp'));
	$thumbnail = new Imagick($env->dir . '/thumbs/1/p3_100x80_cover_jpg.webp');
	Assert::same(substr(FileSystem::read($icc), 0, 128), substr($thumbnail->getImageProfile('icc'), 0, 128));
	Assert::same([], $thumbnail->getImageProperties('exif:*'));
});


test('náhled nevznikne bez originálu ani pro cizí rozměry', function () {
	$env = new ThumbEnv();
	$env->original('1/a.jpg', 400, 300);

	Assert::false($env->thumbnails->create('1/missing_100x80_cover_jpg.webp'));
	Assert::false($env->thumbnails->create('1/a_123x45_cover_jpg.webp'));
	Assert::null($env->thumbs->getSize('1/a_123x45_cover_jpg.webp'));
});


test('originál z úložiště bez cesty na disku (S3) se stáhne do tempDir a po výrobě smaže', function () {
	$base = new ThumbEnv();
	$env = new ThumbEnv(new StreamOnlyStorage($base->originals));
	$base->original('1/a.jpg', 400, 300);

	Assert::true($env->thumbnails->create('1/a_100x80_cover_jpg.webp'));
	// JPEG se dekóduje rovnou zmenšený (libjpeg po osminách), šířka se tím může o 1 px lišit od přesného poměru
	[$width, $height] = $env->size('1/a_100x80_cover_jpg.webp');
	Assert::same(80, $height);
	Assert::true(abs($width - 107) <= 1, "šířka $width");
	Assert::same([], array_values(array_diff(scandir($env->dir . '/temp') ?: [], ['.', '..', 'locks'])), 'stažený originál a WebP z tempDir pryč');
});


test('warm vyrobí 1× i 2× chybějících, hotové nepřepisuje; deleteFor smaže náhledy všech míst', function () {
	$env = new ThumbEnv();
	$file = $env->original('1/a.jpg', 1200, 900);

	$env->thumbnails->warm($file, ['team', 'logo']);
	$names = ['1/a_100x80_cover_jpg.webp', '1/a_200x160_cover_jpg.webp', '1/a_60x30_fit_jpg.webp', '1/a_120x60_fit_jpg.webp'];
	foreach ($names as $name) {
		Assert::notNull($env->thumbs->getSize($name), $name);
	}
	touch($env->dir . '/thumbs/1/a_100x80_cover_jpg.webp', 1000);
	$env->thumbnails->warm($file, ['team']);
	Assert::same(1000, filemtime($env->dir . '/thumbs/1/a_100x80_cover_jpg.webp'));

	$env->thumbnails->deleteFor('1/a.jpg');
	foreach ($names as $name) {
		Assert::null($env->thumbs->getSize($name), $name);
	}
});


test('warm s místem, které konfigurace už nemá (přejmenované po uložení do fronty), jen zaloguje', function () {
	$env = new ThumbEnv();
	$file = $env->original('1/a.jpg', 400, 300);
	Assert::noError(fn() => $env->thumbnails->warm($file, ['hero', 'team']));
	Assert::notNull($env->thumbs->getSize('1/a_100x80_cover_jpg.webp'), 'ostatní místa vzniknou');
	Assert::contains("Neznámé místo fotky 'hero'", FileSystem::read(Tracy\Debugger::$logDirectory . '/warning.log'));
});


test('warm poškozené fotky jen zaloguje - uložení formuláře nesmí spadnout', function () {
	$env = new ThumbEnv();
	FileSystem::write($env->dir . '/broken.jpg', 'není to obrázek');
	$env->originals->put('1/broken.jpg', $env->dir . '/broken.jpg');

	Assert::noError(fn() => $env->thumbnails->warm(ThumbEnv::file('1/broken.jpg', $env->originals), ['team']));
	Assert::null($env->thumbs->getSize('1/broken_100x80_cover_jpg.webp'));
	Assert::contains('Náhled 1/broken_100x80_cover_jpg.webp se nepodařilo vytvořit', FileSystem::read(Tracy\Debugger::$logDirectory . '/warning.log'));
	Assert::exception(fn() => $env->thumbnails->create('1/broken_100x80_cover_jpg.webp'), ImagickException::class);
	Assert::same('/data/files/1/broken.jpg', $env->thumbnails->getOriginalUrl('1/broken_100x80_cover_jpg.webp'));
});


test('úklid: náhled bez originálu nebo s rozměry žádného místa je sirotek, cizí soubory ne', function () {
	$env = new ThumbEnv();
	$env->original('1/a.jpg', 400, 300);

	Assert::false($env->thumbnails->isOrphan('1/a_100x80_cover_jpg.webp'));
	Assert::true($env->thumbnails->isOrphan('1/a_300x240_cover_jpg.webp'));
	Assert::true($env->thumbnails->isOrphan('1/gone_100x80_cover_jpg.webp'));
	Assert::null($env->thumbnails->isOrphan('1/readme.txt'));
	Assert::null($env->thumbnails->isOrphan('.gitignore'));
});
