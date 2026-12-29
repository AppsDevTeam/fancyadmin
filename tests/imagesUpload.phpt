<?php

declare(strict_types=1);

use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Model\Images\ImagePlaces;
use ADT\FancyAdmin\Model\Images\ImageUpload;
use Nette\Forms\Form;
use Nette\Http\FileUpload;
use Nette\Utils\FileSystem;
use Tester\Assert;
use Tester\Environment;

/**
 * Nahraná fotka (ImageUpload::prepare()): originál beze změny, dokud nemusí - HEIC na JPEG, nad maxEdge zmenšit,
 * otočení z EXIF do pixelů; ostatní soubory beze změny. Místa fotek (ImagePlaces) z konfigurace.
 */

require __DIR__ . '/bootstrap.php';

Tracy\Debugger::$logDirectory = sys_get_temp_dir() . '/fa-upload-log-' . getmypid();
FileSystem::createDir(Tracy\Debugger::$logDirectory);

/** JPEG s tagem EXIF Orientation (viz imagesThumbnails.phpt) */
function uploadExifOrientation(string $jpeg, int $orientation): string
{
	$tiff = 'II' . pack('v', 42) . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);
	$payload = "Exif\0\0" . $tiff;
	return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
}

function uploadDir(): string
{
	static $dir;
	$dir ??= sys_get_temp_dir() . '/fa-upload-' . getmypid();
	FileSystem::createDir($dir);
	return $dir;
}

function upload(int $maxEdge = 1000): ImageUpload
{
	return new ImageUpload((new ReflectionClass(EntityManager::class))->newInstanceWithoutConstructor(), uploadDir() . '/temp', $maxEdge, 1_000_000, 1024 * 1024);
}

function uploadImage(int $width, int $height, string $format = 'jpeg', ?int $orientation = null, bool $alpha = false): string
{
	$image = new Imagick();
	$image->newImage($width, $height, new ImagickPixel($alpha ? 'transparent' : '#cc3366'));
	$image->setImageFormat($format);
	$path = uploadDir() . '/' . bin2hex(random_bytes(4)) . '.' . $format;
	$image->writeImage($path);
	if ($orientation !== null) {
		FileSystem::write($path, uploadExifOrientation(FileSystem::read($path), $orientation));
	}
	return $path;
}

/** Barevný profil z ghostscriptu (testy profilu se bez něj přeskočí) */
function uploadIcc(string $name): ?string
{
	$path = '/usr/share/color/icc/ghostscript/' . $name;
	return is_file($path) ? FileSystem::read($path) : null;
}

/** @return array{int, int, int} šířka, výška, orientace */
function uploadInfo(string $path): array
{
	$image = new Imagick($path);
	return [$image->getImageWidth(), $image->getImageHeight(), $image->getImageOrientation()];
}


test('jméno souboru: webalize, přípona podle obsahu, bez ext-gd', function () {
	Assert::same('Moje-Foto.jpg', ImageUpload::fileName('Moje Foto.JPEG', 'image/jpeg'));
	Assert::same('obrazek.png', ImageUpload::fileName('obrazek.jpg', 'image/png'));
	Assert::same('IMG-0001.heic', ImageUpload::fileName('IMG_0001.HEIC', 'image/heic'));
	Assert::same('smlouva.pdf', ImageUpload::fileName('smlouva.pdf', 'application/pdf'));
	Assert::same('file.jpg', ImageUpload::fileName('...jpg', 'image/jpeg'));
});


test('místa: výchozí místa administrace, přepsání, kontrola rozměrů', function () {
	$places = new ImagePlaces(['team' => [345, 345], 'logo' => [145, 65, 'fit', 'app.logo'], 'preview' => [200, 150]]);
	Assert::same([345, 345, 'cover', null], [$places->get('team')->width, $places->get('team')->height, $places->get('team')->mode->value, $places->get('team')->label]);
	Assert::same('app.logo', $places->get('logo')->label);
	Assert::same(200, $places->get(ImagePlaces::PREVIEW)->width, 'projekt přepsal místo administrace');
	Assert::same(480, $places->get(ImagePlaces::FOCUS)->width);
	Assert::true($places->matches(690, 690, ADT\FancyAdmin\Model\Images\ImageMode::Cover));
	Assert::false($places->matches(690, 690, ADT\FancyAdmin\Model\Images\ImageMode::Fit));
	Assert::false($places->matches(1035, 1035, ADT\FancyAdmin\Model\Images\ImageMode::Cover), 'jen 1× a 2×');

	Assert::exception(fn() => new ImagePlaces(['team' => [0, 10]]), InvalidArgumentException::class, "%a%'team'%a%kladných%a%");
	Assert::exception(fn() => new ImagePlaces(['team' => ['345', 345]]), InvalidArgumentException::class);
	Assert::exception(fn() => new ImagePlaces(['team' => [10, 10, 'crop']]), InvalidArgumentException::class, '%a%cover nebo fit%a%');
	Assert::exception(fn() => new ImagePlaces(['../x' => [10, 10]]), InvalidArgumentException::class);
	Assert::exception(fn() => $places->get('hero'), InvalidArgumentException::class);
});


if (!extension_loaded('imagick')) {
	Environment::skip('Zpracování fotek dělá ImageMagick (rozšíření imagick).');
}


test('malá rovná fotka, PDF a SVG zůstanou beze změny', function () {
	$jpeg = uploadImage(800, 600);
	Assert::same([$jpeg, 'a.jpg'], upload()->prepare($jpeg, 'a.jpg', 'image/jpeg'));

	FileSystem::write(uploadDir() . '/doc.pdf', '%PDF-1.4 test');
	Assert::same([uploadDir() . '/doc.pdf', 'doc.pdf'], upload()->prepare(uploadDir() . '/doc.pdf', 'doc.pdf', 'application/pdf'));

	FileSystem::write(uploadDir() . '/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
	Assert::same([uploadDir() . '/logo.svg', 'logo.svg'], upload()->prepare(uploadDir() . '/logo.svg', 'logo.svg', ImageUpload::SVG_MIME_TYPE));
});


test('nad maxEdge se zmenší, poměr stran zůstane, výsledek JPEG', function () {
	[$path, $name] = upload(1000)->prepare(uploadImage(3000, 1500), 'velka.jpg', 'image/jpeg');
	Assert::same('velka.jpg', $name);
	[$width, $height] = uploadInfo($path);
	Assert::same([1000, 500], [$width, $height]);
});


test('otočení z EXIF do pixelů i u malé fotky, tag pryč', function () {
	[$path] = upload()->prepare(uploadImage(300, 200, orientation: Imagick::ORIENTATION_RIGHTTOP), 'telefon.jpg', 'image/jpeg');
	[$width, $height, $orientation] = uploadInfo($path);
	Assert::same([200, 300], [$width, $height]);
	Assert::true($orientation <= Imagick::ORIENTATION_TOPLEFT, "orientace $orientation");
});


test('průhledný velký PNG zůstane PNG, velká fotka v PNG jde do JPEG', function () {
	[$alpha, $alphaName] = upload(500)->prepare(uploadImage(1000, 1000, 'png', alpha: true), 'logo.png', 'image/png');
	Assert::same('logo.png', $alphaName);
	Assert::same('PNG', (new Imagick($alpha))->getImageFormat());

	[$photo, $photoName] = upload(500)->prepare(uploadImage(1000, 1000, 'png'), 'foto.png', 'image/png');
	Assert::same('foto.jpg', $photoName);
	Assert::same('JPEG', (new Imagick($photo))->getImageFormat());
});


test('pravidla pole: typ podle obsahu, velikost, pixely', function () {
	$form = new Form();
	$control = upload()->addRules($form->addUpload('photo'));
	Assert::contains('image/heic', $control->getControlPrototype()->accept);
	Assert::notContains(ImageUpload::SVG_MIME_TYPE, $control->getControlPrototype()->accept);
	Assert::contains(ImageUpload::SVG_MIME_TYPE, upload()->addRules((new Form())->addUpload('logo'), svg: true)->getControlPrototype()->accept);

	$big = uploadImage(2000, 1000);
	// setValue() nahrávací pole ignoruje, hodnota jen z odeslaného formuláře
	$submit = fn(string $path) => (fn() => $this->value = new FileUpload(['name' => basename($path), 'size' => filesize($path), 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK]))->call($control);
	$submit($big);
	Assert::false(upload()->fitsPixels($control), '2 Mpx nad limit 1 Mpx');
	$small = uploadImage(500, 500);
	$submit($small);
	Assert::true(upload()->fitsPixels($control));
});


test('kodér podle typu obsahu: SVG vydávané za PNG se nevykreslí, uloží se, jak přišlo', function () {
	$path = uploadDir() . '/fake.png';
	FileSystem::write($path, '<svg xmlns="http://www.w3.org/2000/svg" width="5000" height="5000"><rect width="5000" height="5000"/></svg>');
	Assert::same([$path, 'fake.png'], upload()->prepare($path, 'fake.png', 'image/png'));
});


test('barevný profil RGB zůstane, CMYK se převede do sRGB bez profilu', function () {
	$rgb = uploadIcc('a98.icc');
	$cmyk = uploadIcc('ps_cmyk.icc');
	if ($rgb === null || $cmyk === null) {
		return;
	}
	$image = new Imagick();
	$image->newImage(300, 200, new ImagickPixel('#cc3366'));
	$image->setImageFormat('jpeg');
	$image->profileImage('icc', $rgb);
	$path = uploadDir() . '/p3.jpg';
	FileSystem::write($path, uploadExifOrientation($image->getImageBlob(), Imagick::ORIENTATION_RIGHTTOP));
	[$processed] = upload()->prepare($path, 'p3.jpg', 'image/jpeg');
	Assert::notSame($path, $processed, 'otočená fotka se zpracuje');
	Assert::same(substr($rgb, 0, 128), substr((new Imagick($processed))->getImageProfile('icc'), 0, 128));

	$image = new Imagick();
	$image->newImage(300, 200, new ImagickPixel('#cc3366'));
	$image->transformImageColorspace(Imagick::COLORSPACE_CMYK);
	$image->setImageFormat('jpeg');
	$image->profileImage('icc', $cmyk);
	$path = uploadDir() . '/cmyk.jpg';
	FileSystem::write($path, uploadExifOrientation($image->getImageBlob(), Imagick::ORIENTATION_RIGHTTOP));
	[$processed] = upload()->prepare($path, 'cmyk.jpg', 'image/jpeg');
	$result = new Imagick($processed);
	Assert::same(Imagick::COLORSPACE_SRGB, $result->getImageColorspace());
	Assert::same([], $result->getImageProfiles('icc', false));
});


test('pixely souboru (editor): nad limit ne, co getimagesize nepřečte, projde', function () {
	Assert::false(upload()->fitsPixelsFile(uploadImage(2000, 1000)));
	Assert::true(upload()->fitsPixelsFile(uploadImage(500, 500)));
	FileSystem::write(uploadDir() . '/doc.pdf', '%PDF-1.4 test');
	Assert::true(upload()->fitsPixelsFile(uploadDir() . '/doc.pdf'));
});


test('HEIC z iPhonu na JPEG', function () {
	// na konci souboru: skip ukončí celý soubor. Formát HEIC může být v seznamu i bez dekodéru HEVC (libheif bez pluginu)
	try {
		(new Imagick())->pingImage('HEIC:' . __DIR__ . '/Fixtures/images/solid.heic');
		(new Imagick())->readImage('HEIC:' . __DIR__ . '/Fixtures/images/solid.heic');
	} catch (ImagickException) {
		Environment::skip('ImageMagick bez čtení HEIC.');
	}
	$heic = uploadDir() . '/IMG_0001.heic';
	FileSystem::copy(__DIR__ . '/Fixtures/images/solid.heic', $heic);
	[$path, $name] = upload()->prepare($heic, 'IMG_0001.heic', 'image/heic');
	Assert::same('IMG_0001.jpg', $name);
	Assert::same('JPEG', (new Imagick($path))->getImageFormat());
	Assert::same([64, 48], array_slice(uploadInfo($path), 0, 2));
});
