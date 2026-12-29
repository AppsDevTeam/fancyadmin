<?php

declare(strict_types=1);

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\BackgroundQueue\Entity\Enums\ModeEnum;
use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Model\Images\ImagePlaces;
use ADT\FancyAdmin\Model\Images\ThumbnailListener;
use ADT\FancyAdmin\Model\Images\Thumbnails;
use ADT\Files\Entities\FileTrait;
use ADT\Files\Listeners\FileListener;
use ADT\Files\Storage\LocalStorage;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\SchemaTool;
use Nette\DI\Container;
use Nette\Utils\FileSystem;
use Tester\Assert;
use Tester\Environment;

/**
 * Náhledy a životní cyklus souboru přes skutečné ORM s adt/files FileListenerem: naplánované náhledy vzniknou až po
 * flush (soubor je v úložišti), s async je vyrobí fronta, smazaný soubor vezme náhledy s sebou - až po commitu, rollback
 * je nechá.
 */

require __DIR__ . '/bootstrap.php';

if (!extension_loaded('imagick')) {
	Environment::skip('Náhledy dělá ImageMagick (rozšíření imagick).');
}

#[ORM\Entity]
#[ORM\Table(name: 'listener_file')]
class ListenerFile implements ADT\FancyAdmin\Model\Entities\File
{
	use FileTrait;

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

final class ListenerQueue extends BackgroundQueue
{
	/** @var list<array{string, ?array}> */
	public array $published = [];

	/** @noinspection PhpMissingParentConstructorInspection */
	public function __construct()
	{
	}

	public function publish(string $callbackName, ?array $parameters = null, ?string $serialGroup = null, ?string $identifier = null, ModeEnum $mode = ModeEnum::NORMAL, ?int $postponeBy = null, ?int $priority = null, ?int $coalesceThreshold = null): void
	{
		$this->published[] = [$callbackName, $parameters];
	}
}

final class ListenerContainer extends Container
{
	public function __construct(public readonly ListenerQueue $queue)
	{
		parent::__construct();
	}

	public function getByType(string $type, bool $throw = true): ?object
	{
		return $type === BackgroundQueue::class ? $this->queue : parent::getByType($type, $throw);
	}
}

final class ListenerEnv
{
	public string $dir;
	public EntityManager $em;
	public LocalStorage $thumbs;
	public Thumbnails $thumbnails;
	public ListenerQueue $queue;

	public function __construct()
	{
		$this->dir = sys_get_temp_dir() . '/fa-listener-' . bin2hex(random_bytes(6));
		$config = new Configuration();
		$config->setMetadataDriverImpl(new class ([]) extends AttributeDriver {
			public function getAllClassNames(): array
			{
				return [ListenerFile::class];
			}
		});
		$config->setProxyDir(sys_get_temp_dir());
		$config->setProxyNamespace('ADT\FancyAdmin\Tests\Proxies');
		$config->enableNativeLazyObjects(true);
		$orm = new Doctrine\ORM\EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
		$this->em = new EntityManager($orm);
		(new SchemaTool($orm))->createSchema([$orm->getClassMetadata(ListenerFile::class)]);

		$files = new LocalStorage($this->dir . '/files', '/data/files');
		$this->thumbs = new LocalStorage($this->dir . '/thumbs', '/data/thumbnails');
		$this->queue = new ListenerQueue();
		$this->thumbnails = new Thumbnails(new ImagePlaces(['team' => [100, 80]]), $this->thumbs, $files, $this->dir . '/temp', 82, $this->em, new ListenerContainer($this->queue));
		$orm->getEventManager()->addEventSubscriber(new FileListener($files, em: $this->em));
		$orm->getEventManager()->addEventSubscriber(new ThumbnailListener($this->thumbnails, $this->em));
	}

	public function __destruct()
	{
		FileSystem::delete($this->dir);
	}

	public function newFile(): ListenerFile
	{
		$image = new Imagick();
		$image->newImage(400, 300, new ImagickPixel('#33aa66'));
		$image->setImageFormat('jpeg');
		return (new ListenerFile())->setTemporaryContent($image->getImageBlob(), 'foto.jpg');
	}

	/** @return list<string> */
	public function thumbnailNames(): array
	{
		return array_keys(iterator_to_array($this->thumbs->list()));
	}
}


test('naplánované náhledy vzniknou po flush, kdy je soubor v úložišti', function () {
	$env = new ListenerEnv();
	$file = $env->newFile();
	$env->em->persist($file);
	$env->thumbnails->schedule($file, ['team']);
	Assert::same([], $env->thumbnailNames(), 'před flush nic');

	$env->em->flush();
	$names = $env->thumbnailNames();
	sort($names);
	$base = substr($file->getFilename(), 0, -4);
	Assert::same([$base . '_100x80_cover_jpg.webp', $base . '_200x160_cover_jpg.webp'], $names);
});


test('async: náhledy vyrobí fronta (callback s id souboru), formulář nečeká', function () {
	$env = new ListenerEnv();
	$file = $env->newFile();
	$env->em->persist($file);
	$env->thumbnails->schedule($file, ['team'], async: true);
	$env->em->flush();

	Assert::same([], $env->thumbnailNames());
	Assert::same([[Thumbnails::QUEUE_CALLBACK, ['fileId' => $file->getId(), 'places' => ['team']]]], $env->queue->published);

	$env->thumbnails->process(...$env->queue->published[0][1]);
	Assert::count(2, $env->thumbnailNames());
});


test('smazaný soubor vezme náhledy s sebou', function () {
	$env = new ListenerEnv();
	$file = $env->newFile();
	$env->em->persist($file);
	$env->thumbnails->schedule($file, ['team']);
	$env->em->flush();
	Assert::count(2, $env->thumbnailNames());

	$env->em->remove($file);
	$env->em->flush();
	Assert::same([], $env->thumbnailNames());
});


test('uvnitř transakce se náhledy mažou až po commitu, rollback je nechá', function () {
	$env = new ListenerEnv();
	$file = $env->newFile();
	$env->em->persist($file);
	$env->thumbnails->schedule($file, ['team']);
	$env->em->flush();

	// Doctrine smazané entitě id vynuluje
	$id = $file->getId();
	$env->em->beginTransaction();
	$env->em->remove($file);
	$env->em->flush();
	Assert::count(2, $env->thumbnailNames(), 'před commitem zůstávají');
	$env->em->rollback();
	Assert::count(2, $env->thumbnailNames(), 'rollback je nechá');

	$env->em->clear();
	$file = $env->em->find(ListenerFile::class, $id);
	$env->em->beginTransaction();
	$env->em->remove($file);
	$env->em->flush();
	$env->em->commit();
	Assert::same([], $env->thumbnailNames());
});
