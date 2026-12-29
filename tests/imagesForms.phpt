<?php

declare(strict_types=1);

use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Console\WarmThumbnailsCommand;
use ADT\FancyAdmin\Model\Entities\FileImageFocusTrait;
use ADT\FancyAdmin\Model\Entities\Traits\HasImageFocus;
use ADT\FancyAdmin\Model\Images\Attributes\Thumbnails as ThumbnailsAttribute;
use ADT\FancyAdmin\Model\Images\ImagePlaces;
use ADT\FancyAdmin\Model\Images\ImageUpload;
use ADT\FancyAdmin\Model\Images\Thumbnails;
use ADT\FancyAdmin\Tests\Fixtures\TestTranslator;
use ADT\FancyAdmin\UI\Components\Forms\Image\ImageFieldsTrait;
use ADT\Files\Entities\FileTrait;
use ADT\Files\Listeners\FileListener;
use ADT\Files\Storage\LocalStorage;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\SchemaTool;
use Nette\DI\Container;
use Nette\Forms\Form;
use Nette\Http\FileUpload;
use Nette\Utils\FileSystem;
use Symfony\Component\Console\Tester\CommandTester;
use Tester\Assert;
use Tester\Environment;

/**
 * Fotka ve formuláři (ImageFieldsTrait) a hromadné náhledy (fancyadmin:images:warm) nad skutečným ORM: pole a náhled,
 * výběr bodu ořezu, zápis nahrané / odebrané fotky a bodu, náhledy podle #[Thumbnails] po uložení.
 */

require __DIR__ . '/bootstrap.php';

if (!extension_loaded('imagick')) {
	Environment::skip('Fotky zpracovává ImageMagick (rozšíření imagick).');
}

#[ORM\Entity]
#[ORM\Table(name: 'form_file')]
class FormFile implements ADT\FancyAdmin\Model\Entities\File, HasImageFocus
{
	use FileTrait;
	use FileImageFocusTrait;

	#[ORM\Id, ORM\Column, ORM\GeneratedValue]
	protected ?int $id = null;

	public function getId(): ?int
	{
		return $this->id;
	}

	public function isNew(): bool
	{
		return $this->id === null;
	}
}

#[ORM\Entity]
#[ORM\Table(name: 'form_person')]
class FormPerson
{
	#[ORM\Id, ORM\Column, ORM\GeneratedValue]
	public ?int $id = null;

	#[ORM\OneToOne(targetEntity: FormFile::class, cascade: ['persist'], orphanRemoval: true)]
	#[ThumbnailsAttribute(['team'])]
	protected ?FormFile $photo = null;

	#[ORM\OneToOne(targetEntity: FormFile::class, cascade: ['persist'], orphanRemoval: true)]
	#[ThumbnailsAttribute(['logo'], async: true)]
	protected ?FormFile $logo = null;

	public function getPhoto(): ?FormFile
	{
		return $this->photo;
	}

	public function setPhoto(?FormFile $photo): static
	{
		$this->photo = $photo;
		return $this;
	}

	public function getLogo(): ?FormFile
	{
		return $this->logo;
	}

	public function setLogo(?FormFile $logo): static
	{
		$this->logo = $logo;
		return $this;
	}
}

final class FormHost
{
	use ImageFieldsTrait {
		addImage as public;
		saveImages as public;
	}

	public function __construct(ImageUpload $imageUpload, Thumbnails $thumbnails)
	{
		$this->_imageUpload = $imageUpload;
		$this->_thumbnails = $thumbnails;
		$this->_translator = new TestTranslator(['fcadmin.images.descriptions.upload' => 'Nejvýš %size% MB']);
	}

	public TestTranslator $_translator;
}

final class FormEnv
{
	public string $dir;
	public EntityManager $em;
	public LocalStorage $thumbs;
	public Thumbnails $thumbnails;
	public FormHost $host;

	public function __construct()
	{
		$this->dir = sys_get_temp_dir() . '/fa-forms-' . bin2hex(random_bytes(6));
		$config = new Configuration();
		$config->setMetadataDriverImpl(new class ([]) extends AttributeDriver {
			public function getAllClassNames(): array
			{
				return [FormFile::class, FormPerson::class];
			}
		});
		$config->setProxyDir(sys_get_temp_dir());
		$config->setProxyNamespace('ADT\FancyAdmin\Tests\Proxies');
		$config->enableNativeLazyObjects(true);
		$orm = new Doctrine\ORM\EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
		$this->em = new EntityManager($orm);
		(new SchemaTool($orm))->createSchema([$orm->getClassMetadata(FormFile::class), $orm->getClassMetadata(FormPerson::class)]);

		$files = new LocalStorage($this->dir . '/files', '/data/files');
		$this->thumbs = new LocalStorage($this->dir . '/thumbs', '/data/thumbnails');
		$this->thumbnails = new Thumbnails(new ImagePlaces(['team' => [100, 80, 'cover', 'Karta týmu'], 'logo' => [60, 30, 'fit']]), $this->thumbs, $files, $this->dir . '/temp', 82, $this->em, new Container());
		$orm->getEventManager()->addEventSubscriber(new FileListener($files, em: $this->em));
		$orm->getEventManager()->addEventSubscriber(new ADT\FancyAdmin\Model\Images\ThumbnailListener($this->thumbnails, $this->em));
		$this->host = new FormHost(new ImageUpload($this->em, $this->dir . '/temp', 4000, 100_000_000, 10 * 1024 * 1024), $this->thumbnails);
	}

	public function __destruct()
	{
		FileSystem::delete($this->dir);
	}

	public function upload(string $name = 'Foto 1.jpg'): FileUpload
	{
		$image = new Imagick();
		$image->newImage(400, 300, new ImagickPixel('#1188aa'));
		$image->setImageFormat('jpeg');
		$path = $this->dir . '/up-' . bin2hex(random_bytes(4));
		FileSystem::write($path, $image->getImageBlob());
		return new FileUpload(['name' => $name, 'size' => filesize($path), 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK]);
	}

	/** @return list<array{FormFile, list<string>, bool}> */
	public function scheduled(): array
	{
		return (fn() => $this->scheduled)->call($this->thumbnails);
	}
}


test('nová fotka: povinné pole bez odebrání, popis s limitem v MB', function () {
	$env = new FormEnv();
	$form = new Form();
	$upload = $env->host->addImage($form, 'photo', null, 'Fotka', required: true);

	Assert::same('photoUpload', $upload->getName());
	Assert::true($upload->isRequired());
	Assert::false(isset($form['photoRemove']));
	// limit nejvýš upload_max_filesize PHP (výchozí php.ini 2 MB)
	$limit = min(10 * 1024 * 1024, Nette\Forms\Helpers::iniGetSize('upload_max_filesize'));
	Assert::contains('Nejvýš ' . round($limit / 1024 / 1024) . ' MB', (string) $upload->getOption('description'));
});


test('uložená volitelná fotka: náhled místa preview 1× a 2× a zaškrtávátko pro odebrání', function () {
	$env = new FormEnv();
	$person = new FormPerson();
	$env->host->saveImages($person, ['photoUpload' => $env->upload()], 'photo');
	$env->em->persist($person);
	$env->em->flush();

	$form = new Form();
	$upload = $env->host->addImage($form, 'photo', $person->getPhoto(), 'Fotka');
	$html = (string) $upload->getOption('description');
	Assert::false($upload->isRequired());
	Assert::true(isset($form['photoRemove']));
	Assert::match('%A?%<img src="/data/thumbnails/%a%_160x120_cover_jpg.webp" srcset="%a%_160x120_cover_jpg.webp 1x, %a%_320x240_cover_jpg.webp 2x"%A%', $html);
});


test('výběr bodu ořezu: skrytá pole, celá fotka z místa focus, náhledy ořezu s poměrem stran a popiskem místa', function () {
	$env = new FormEnv();
	$person = new FormPerson();
	$env->host->saveImages($person, ['photoUpload' => $env->upload(), 'photoFocusX' => '20', 'photoFocusY' => '80'], 'photo');
	$env->em->persist($person);
	$env->em->flush();

	$form = new Form();
	$upload = $env->host->addImage($form, 'photo', $person->getPhoto(), 'Fotka', focus: ['team']);
	$html = (string) $upload->getOption('description');
	Assert::same(20, $form['photoFocusX']->getValue());
	Assert::same(80, $form['photoFocusY']->getValue());
	Assert::contains('data-adt-fancyadmin-image data-fa-image-focus', $html);
	Assert::contains('data-focus-upload="photoUpload"', $html);
	Assert::contains('_480x360_fit_jpg.webp', $html);
	Assert::contains('data-fa-aspect-ratio="100 / 80"', $html);
	Assert::notContains('style=', $html, 'CSP administrace atribut style zahodí');
	Assert::contains('Karta týmu', $html);
});


test('zápis: nahraná fotka v originále, bod ořezu, náhledy míst z #[Thumbnails] + preview po flush', function () {
	$env = new FormEnv();
	$person = new FormPerson();
	$env->host->saveImages($person, ['photoUpload' => $env->upload('Moje Foto.jpg'), 'photoFocusX' => '150', 'photoFocusY' => 'x'], 'photo');

	Assert::same('Moje-Foto.jpg', $person->getPhoto()->getOriginalName());
	Assert::null($person->getPhoto()->getFocusX(), 'neplatná Y = bez bodu');
	[[$file, $places, $async]] = $env->scheduled();
	Assert::same($person->getPhoto(), $file);
	Assert::same(['team', ImagePlaces::PREVIEW, ImagePlaces::FOCUS], $places);
	Assert::false($async);

	$env->em->persist($person);
	$env->em->flush();
	Assert::count(6, iterator_to_array($env->thumbs->list()), 'team, preview a focus po 1× a 2×');
});


test('async u vlastnosti: náhledy přes frontu; bez nahrání nic neplánuje; odebrání vynuluje', function () {
	$env = new FormEnv();
	$person = new FormPerson();
	$env->host->saveImages($person, ['logoUpload' => $env->upload('logo.jpg')], 'logo');
	Assert::true($env->scheduled()[0][2]);
	Assert::same(['logo', ImagePlaces::PREVIEW], $env->scheduled()[0][1]);

	$env->em->persist($person);
	(fn() => $this->scheduled = [])->call($env->thumbnails);
	$env->host->saveImages($person, ['logoUpload' => new FileUpload(null), 'logoRemove' => false], 'logo');
	Assert::same([], $env->scheduled(), 'beze změny fotky nic');

	$env->host->saveImages($person, ['logoRemove' => true], 'logo');
	Assert::null($person->getLogo());
});


test('fancyadmin:images:warm najde vlastnosti s #[Thumbnails] a vyrobí chybějící náhledy', function () {
	$env = new FormEnv();
	$person = (new FormPerson())->setPhoto((new FormFile())->setTemporaryContent($env->upload()->getContents(), 'a.jpg'));
	$env->em->persist($person);
	$env->em->flush();
	Assert::same([[FormPerson::class, 'photo', ['team']], [FormPerson::class, 'logo', ['logo']]], WarmThumbnailsCommand::targets($env->em));

	FileSystem::createDir($env->dir . '/locks');
	$command = new WarmThumbnailsCommand($env->em, $env->thumbnails);
	$command->setLocksDir($env->dir . '/locks');
	$tester = new CommandTester($command);

	$tester->execute(['--dry-run' => true]);
	Assert::contains('FormPerson::$photo - 1 fotek, místa team', $tester->getDisplay());
	Assert::same([], iterator_to_array($env->thumbs->list()));

	$tester->execute(['--place' => ['team']]);
	Assert::count(2, iterator_to_array($env->thumbs->list()));
	Assert::exception(fn() => $tester->execute(['--place' => ['hero']]), InvalidArgumentException::class);
});
