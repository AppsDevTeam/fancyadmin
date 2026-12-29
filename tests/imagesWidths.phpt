<?php

declare(strict_types=1);

use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Model\Entities\File;
use ADT\FancyAdmin\Model\Images\ImagePlaces;
use ADT\FancyAdmin\Model\Images\Thumbnails;
use ADT\FancyAdmin\UI\Presenters\Defaults\Portal\ThumbnailPresenter;
use ADT\Files\Entities\FileTrait;
use ADT\Files\Storage\LocalStorage;
use Nette\Application\Request;
use Nette\Application\Responses\CallbackResponse;
use Nette\Caching\Storages\MemoryStorage;
use Nette\DI\Container;
use Nette\Utils\FileSystem;
use Tester\Assert;
use Tester\Environment;

/**
 * Varianty šířek (images.widths) pro srcset s `w`: plán podle šířky fotky (nic se nezvětšuje, WebP v plné šířce je
 * originál), rozměry s otočením z EXIF a SVG, cache rozměrů, výroba podle jména, mazání a úklid.
 */

require __DIR__ . '/bootstrap.php';

if (!extension_loaded('imagick')) {
	Environment::skip('Varianty dělá ImageMagick (rozšíření imagick).');
}

Tracy\Debugger::$logDirectory = sys_get_temp_dir() . '/fa-widths-log-' . getmypid();
FileSystem::createDir(Tracy\Debugger::$logDirectory);

class WidthFile implements File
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

/** JPEG s tagem EXIF Orientation (viz imagesThumbnails.phpt) */
function widthsExifOrientation(string $jpeg, int $orientation): string
{
	$tiff = 'II' . pack('v', 42) . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);
	$payload = "Exif\0\0" . $tiff;
	return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
}

final class WidthEnv
{
	public string $dir;
	public LocalStorage $originals;
	public LocalStorage $thumbs;
	public Thumbnails $thumbnails;
	public MemoryStorage $cache;

	public function __construct(array $widths = [480, 800, 1200, 1600, 2560])
	{
		$this->dir = sys_get_temp_dir() . '/fa-widths-' . bin2hex(random_bytes(6));
		$this->originals = new LocalStorage($this->dir . '/files', '/data/files');
		$this->thumbs = new LocalStorage($this->dir . '/thumbs', '/data/thumbnails');
		$this->cache = new MemoryStorage();
		$this->thumbnails = $this->create($widths);
	}

	public function create(array $widths): Thumbnails
	{
		return new Thumbnails(new ImagePlaces(['team' => [100, 80]], $widths), $this->thumbs, $this->originals, $this->dir . '/temp', 82,
			(new ReflectionClass(EntityManager::class))->newInstanceWithoutConstructor(), new Container(), $this->cache);
	}

	public function __destruct()
	{
		FileSystem::delete($this->dir);
	}

	public function original(string $name, int $width, int $height, string $format = 'jpeg', ?int $orientation = null): WidthFile
	{
		$image = new Imagick();
		$image->newImage($width, $height, new ImagickPixel('#3366cc'));
		$image->setImageFormat($format);
		$blob = $image->getImageBlob();
		FileSystem::write($this->dir . '/source', $orientation !== null ? widthsExifOrientation($blob, $orientation) : $blob);
		$this->originals->put($name, $this->dir . '/source');
		return self::file($name, $this->originals);
	}

	public static function file(string $name, LocalStorage $storage): WidthFile
	{
		$file = new WidthFile();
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


test('šířky: vzestupně bez duplicit, jen kladná celá čísla, název místa widths patří jim', function () {
	Assert::same([480, 800, 1200], (new ImagePlaces([], [1200, 480, 800, 480]))->getWidths());
	Assert::same([], (new ImagePlaces([]))->getWidths());
	Assert::exception(fn() => new ImagePlaces([], [0]), InvalidArgumentException::class, '%a%images.widths%a%');
	Assert::exception(fn() => new ImagePlaces([], ['800']), InvalidArgumentException::class);
	Assert::exception(fn() => new ImagePlaces([ImagePlaces::WIDTHS => [100, 100]]), InvalidArgumentException::class, '%a%patří variantám šířek%a%');
});


test('fotka širší než nejširší varianta: všechny šířky, plná šířka ne', function () {
	$env = new WidthEnv();
	$file = $env->original('1/a.jpg', 3000, 2000);
	Assert::same([
		480 => '/data/thumbnails/1/a_480w_jpg.webp',
		800 => '/data/thumbnails/1/a_800w_jpg.webp',
		1200 => '/data/thumbnails/1/a_1200w_jpg.webp',
		1600 => '/data/thumbnails/1/a_1600w_jpg.webp',
		2560 => '/data/thumbnails/1/a_2560w_jpg.webp',
	], $env->thumbnails->widthVariants($file));
	Assert::same([3000, 2000], $env->thumbnails->dimensions($file));
});


test('užší fotka: menší šířky a fotka v plné šířce, nic se nezvětšuje; srcset s adresou webu', function () {
	$env = new WidthEnv();
	$file = $env->original('1/b.png', 1000, 500, 'png');
	Assert::same([480 => '/data/thumbnails/1/b_480w_png.webp', 800 => '/data/thumbnails/1/b_800w_png.webp', 1000 => '/data/thumbnails/1/b_full_png.webp'], $env->thumbnails->widthVariants($file));
	Assert::same(
		'https://admin.example/data/thumbnails/1/b_480w_png.webp 480w, https://admin.example/data/thumbnails/1/b_800w_png.webp 800w, https://admin.example/data/thumbnails/1/b_full_png.webp 1000w',
		$env->thumbnails->widthSrcset($file, 'https://admin.example'),
	);
});


test('WebP v plné šířce je originál; šířka rovná variantě se nezdvojí', function () {
	$env = new WidthEnv();
	Assert::same([480 => '/data/thumbnails/1/c_480w_webp.webp', 800 => '/data/files/1/c.webp'], $env->thumbnails->widthVariants($env->original('1/c.webp', 800, 600, 'webp')));
});


test('bez variant: SVG, GIF, PDF, soukromý soubor, nečitelná fotka, bez images.widths; rozměry SVG z viewBox', function () {
	$env = new WidthEnv();
	FileSystem::write($env->dir . '/logo.svg', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 145.4 65" width="10" height="10"/>');
	$env->originals->put('1/logo.svg', $env->dir . '/logo.svg');
	$svg = WidthEnv::file('1/logo.svg', $env->originals);
	Assert::same([], $env->thumbnails->widthVariants($svg));
	Assert::null($env->thumbnails->widthSrcset($svg));
	Assert::same([145, 65], $env->thumbnails->dimensions($svg));
	Assert::same([20, 10], Thumbnails::svgSize('<svg width="20px" height="10"></svg>'));
	Assert::null(Thumbnails::svgSize('<svg width="100%" height="10"></svg>'));

	$gif = $env->original('1/anim.gif', 900, 600, 'gif');
	Assert::same([], $env->thumbnails->widthVariants($gif));
	Assert::same([900, 600], $env->thumbnails->dimensions($gif));

	$private = $env->original('1/p.jpg', 900, 600);
	$private->setIsPrivate(true);
	Assert::same([], $env->thumbnails->widthVariants($private));

	FileSystem::write($env->dir . '/broken.jpg', 'není obrázek');
	$env->originals->put('1/broken.jpg', $env->dir . '/broken.jpg');
	Assert::same([], $env->thumbnails->widthVariants(WidthEnv::file('1/broken.jpg', $env->originals)));
	Assert::null($env->thumbnails->dimensions(WidthEnv::file('1/broken.jpg', $env->originals)));
	Assert::null($env->thumbnails->dimensions(WidthEnv::file('1/missing.jpg', $env->originals)));
	Assert::null($env->thumbnails->dimensions(null));

	Assert::same([], $env->create([])->widthVariants($env->original('1/d.jpg', 900, 600)));
});


test('rozměry po otočení z EXIF; varianty podle otočené šířky', function () {
	$env = new WidthEnv();
	// uložené na šířku, EXIF říká otočit o 90°
	$file = $env->original('1/phone.jpg', 1200, 800, orientation: Imagick::ORIENTATION_RIGHTTOP);
	Assert::same([800, 1200], $env->thumbnails->dimensions($file));
	Assert::same([480, 800], array_keys($env->thumbnails->widthVariants($file)));

	Assert::true($env->thumbnails->create('1/phone_480w_jpg.webp'));
	Assert::same([480, 720], $env->size('1/phone_480w_jpg.webp'));
	Assert::true($env->thumbnails->create('1/phone_full_jpg.webp'));
	Assert::same([800, 1200], $env->size('1/phone_full_jpg.webp'));
});


test('rozměry se měří jednou a drží v cache podle jména souboru, nečitelný soubor se zkusí znovu za hodinu', function () {
	$env = new WidthEnv();
	$file = $env->original('1/e.jpg', 640, 480);
	Assert::same([640, 480], $env->thumbnails->dimensions($file));
	$env->originals->delete('1/e.jpg');
	Assert::same([640, 480], $env->create([480])->dimensions($file), 'druhá instance (další požadavek) bere z cache');

	$missing = WidthEnv::file('1/later.jpg', $env->originals);
	Assert::null($env->thumbnails->dimensions($missing));
	$cache = new Nette\Caching\Cache($env->cache, 'ADT.FancyAdmin.ImageDimensions');
	Assert::false($cache->load('1/later.jpg'));
});


test('výroba podle jména: jen šířky z konfigurace, výška podle poměru, plná šířka nejvýš nejširší varianta', function () {
	$env = new WidthEnv([480, 800]);
	$env->original('1/f.jpg', 1600, 1000);

	Assert::true($env->thumbnails->create('1/f_800w_jpg.webp'));
	Assert::same([800, 500], $env->size('1/f_800w_jpg.webp'));
	Assert::true($env->thumbnails->create('1/f_full_jpg.webp'));
	Assert::same([800, 500], $env->size('1/f_full_jpg.webp'), 'víc než nejširší varianta nevznikne');

	Assert::false($env->thumbnails->create('1/f_999w_jpg.webp'));
	Assert::false($env->thumbnails->create('1/missing_800w_jpg.webp'));
	$env->original('1/g.gif', 1600, 1000, 'gif');
	Assert::false($env->thumbnails->create('1/g_800w_gif.webp'), 'GIF varianty šířek nemá');
	Assert::false($env->create([])->create('1/f_full_jpg.webp'), 'bez images.widths ani plná šířka');
	Assert::null($env->thumbs->getSize('1/f_999w_jpg.webp'));
});


test('warm s místem widths vyrobí plán, deleteFor smaže varianty i plnou šířku, úklid zná šířky z konfigurace', function () {
	$env = new WidthEnv([480, 800]);
	$file = $env->original('1/h.jpg', 700, 400);
	$env->thumbnails->warm($file, ['team', ImagePlaces::WIDTHS]);
	$names = array_keys(iterator_to_array($env->thumbs->list()));
	sort($names);
	Assert::same(['1/h_100x80_cover_jpg.webp', '1/h_200x160_cover_jpg.webp', '1/h_480w_jpg.webp', '1/h_full_jpg.webp'], $names);

	Assert::false($env->thumbnails->isOrphan('1/h_480w_jpg.webp'));
	Assert::true($env->thumbnails->isOrphan('1/h_1200w_jpg.webp'), 'šířka, kterou konfigurace nemá');
	Assert::true($env->create([])->isOrphan('1/h_full_jpg.webp'), 'bez images.widths');

	$env->thumbnails->deleteFor('1/h.jpg');
	Assert::same([], iterator_to_array($env->thumbs->list()));
});


test('presenter Portal:Thumbnail vyrobí variantu šířky při prvním požadavku', function () {
	$env = new WidthEnv([480]);
	$env->original('1/i.jpg', 1000, 600);
	$presenter = new ThumbnailPresenter();
	$presenter->thumbnails = $env->thumbnails;
	Assert::type(CallbackResponse::class, $presenter->run(new Request('Portal:Thumbnail', 'GET', ['name' => '1/i_480w_jpg.webp'])));
	Assert::same([480, 288], $env->size('1/i_480w_jpg.webp'));
});
