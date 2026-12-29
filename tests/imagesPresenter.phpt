<?php

declare(strict_types=1);

use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Console\CleanupThumbnailsCommand;
use ADT\FancyAdmin\Model\Images\ImagePlaces;
use ADT\FancyAdmin\Model\Images\Thumbnails;
use ADT\FancyAdmin\UI\Presenters\Defaults\Portal\ThumbnailPresenter;
use ADT\Files\Storage\LocalStorage;
use Nette\Application\BadRequestException;
use Nette\Application\Request;
use Nette\Application\Responses\CallbackResponse;
use Nette\Application\Responses\RedirectResponse;
use Nette\DI\Container;
use Nette\Http\UrlScript;
use Nette\Utils\FileSystem;
use Symfony\Component\Console\Tester\CommandTester;
use Tester\Assert;
use Tester\Environment;

/**
 * Náhled při prvním požadavku (ThumbnailPresenter): vyrobí a pošle WebP, cizí jméno nebo chybějící originál = 404,
 * nečitelná fotka = přesměrování na originál. Úklid náhledů (fancyadmin:images:cleanup) jen s --exec.
 */

require __DIR__ . '/bootstrap.php';

if (!extension_loaded('imagick')) {
	Environment::skip('Náhledy dělá ImageMagick (rozšíření imagick).');
}

Tracy\Debugger::$logDirectory = sys_get_temp_dir() . '/fa-images-log-' . getmypid();
FileSystem::createDir(Tracy\Debugger::$logDirectory);

final class PresenterEnv
{
	public string $dir;
	public LocalStorage $originals;
	public LocalStorage $thumbs;
	public Thumbnails $thumbnails;

	public function __construct()
	{
		$this->dir = sys_get_temp_dir() . '/fa-presenter-' . bin2hex(random_bytes(6));
		$this->originals = new LocalStorage($this->dir . '/files', '/data/files');
		$this->thumbs = new LocalStorage($this->dir . '/thumbs', '/data/thumbnails');
		$this->thumbnails = new Thumbnails(new ImagePlaces(['team' => [100, 80]]), $this->thumbs, $this->originals, $this->dir . '/temp', 82,
			(new ReflectionClass(EntityManager::class))->newInstanceWithoutConstructor(), new Container());
		$image = new Imagick();
		$image->newImage(400, 300, new ImagickPixel('#aa3366'));
		$image->setImageFormat('jpeg');
		FileSystem::write($this->dir . '/a.jpg', $image->getImageBlob());
		$this->originals->put('1/a.jpg', $this->dir . '/a.jpg');
		FileSystem::write($this->dir . '/broken.jpg', 'není obrázek');
		$this->originals->put('1/broken.jpg', $this->dir . '/broken.jpg');
	}

	public function __destruct()
	{
		FileSystem::delete($this->dir);
	}

	public function run(string $name): Nette\Application\Response
	{
		$presenter = new ThumbnailPresenter();
		$presenter->thumbnails = $this->thumbnails;
		return $presenter->run(new Request('Portal:Thumbnail', 'GET', ['name' => $name]));
	}
}

/** @return array{string, array<string, string>} tělo a hlavičky odpovědi */
function sendResponse(CallbackResponse $response): array
{
	$httpResponse = new ADT\FancyAdmin\Tests\Fixtures\TestHttpResponse();
	ob_start();
	$response->send(new Nette\Http\Request(new UrlScript('https://example.com/data/thumbnails/x')), $httpResponse);
	return [(string) ob_get_clean(), $httpResponse->headers];
}


test('chybějící náhled vyrobí a pošle jako WebP s dlouhou cache', function () {
	$env = new PresenterEnv();
	$response = $env->run('1/a_100x80_cover_jpg.webp');
	Assert::type(CallbackResponse::class, $response);
	[$body, $headers] = sendResponse($response);

	Assert::same('image/webp', $headers['Content-Type']);
	Assert::same('public, max-age=31536000, immutable', $headers['Cache-Control']);
	Assert::same('nosniff', $headers['X-Content-Type-Options']);
	Assert::same((string) strlen($body), $headers['Content-Length']);
	Assert::same('RIFF', substr($body, 0, 4));
	Assert::notNull($env->thumbs->getSize('1/a_100x80_cover_jpg.webp'), 'uložen pro další požadavky');
});


test('cizí rozměry, chybějící originál a cesta ven = 404', function () {
	$env = new PresenterEnv();
	foreach (['1/a_640x480_cover_jpg.webp', '1/missing_100x80_cover_jpg.webp', '../1/a_100x80_cover_jpg.webp', '1/a.jpg', ''] as $name) {
		$e = Assert::exception(fn() => $env->run($name), BadRequestException::class);
		Assert::same(404, $e->getHttpCode(), $name);
	}
	Assert::same([], iterator_to_array($env->thumbs->list()));
});


test('fotka, kterou ImageMagick nepřečte, přesměruje na originál', function () {
	$env = new PresenterEnv();
	$response = $env->run('1/broken_100x80_cover_jpg.webp');
	Assert::type(RedirectResponse::class, $response);
	Assert::same('/data/files/1/broken.jpg', $response->getUrl());
});


test('úklid: bez --exec jen výpis, s --exec smaže sirotky, mladé a cizí soubory nechá', function () {
	$env = new PresenterEnv();
	$env->thumbnails->create('1/a_100x80_cover_jpg.webp');
	foreach (['1/gone_100x80_cover_jpg.webp', '1/a_300x200_cover_jpg.webp', '1/fresh-gone_100x80_cover_jpg.webp', 'notes.txt'] as $name) {
		FileSystem::write($env->dir . '/thumbs/' . $name, 'x');
	}
	foreach (['1/a_100x80_cover_jpg.webp', '1/gone_100x80_cover_jpg.webp', '1/a_300x200_cover_jpg.webp', 'notes.txt'] as $name) {
		touch($env->dir . '/thumbs/' . $name, time() - 2 * 86400);
	}
	$command = new CleanupThumbnailsCommand($env->thumbnails);
	$command->setLocksDir($env->dir . '/locks');
	FileSystem::createDir($env->dir . '/locks');
	$tester = new CommandTester($command);

	$tester->execute([]);
	Assert::contains('1/gone_100x80_cover_jpg.webp', $tester->getDisplay());
	Assert::contains('1/a_300x200_cover_jpg.webp', $tester->getDisplay());
	Assert::notContains('fresh-gone', $tester->getDisplay());
	Assert::count(5, iterator_to_array($env->thumbs->list()), 'bez --exec nic nesmazal');

	$tester->execute(['--exec' => true]);
	$left = array_keys(iterator_to_array($env->thumbs->list()));
	sort($left);
	Assert::same(['1/a_100x80_cover_jpg.webp', '1/fresh-gone_100x80_cover_jpg.webp', 'notes.txt'], $left);
});
