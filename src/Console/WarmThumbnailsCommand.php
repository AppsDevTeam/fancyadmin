<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Console;

use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Model\Entities\File;
use ADT\FancyAdmin\Model\Images\Attributes\Thumbnails as ThumbnailsAttribute;
use ADT\FancyAdmin\Model\Images\ImagePlaces;
use ADT\FancyAdmin\Model\Images\Thumbnails;
use Doctrine\ORM\Mapping\ClassMetadata;
use ReflectionClass;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Vyrobí chybějící náhledy fotek ze všech vlastností entit s #[Thumbnails] - po nasazení nových rozměrů míst nebo po
 * jednorázovém importu fotek, ať první návštěvníci na náhledy nečekají. Hotové náhledy přeskočí, opakované spuštění je
 * levné. Bez něj náhledy vzniknou při prvním požadavku (ThumbnailPresenter).
 */
#[AsCommand(name: 'fancyadmin:images:warm', description: 'Vyrobí chybějící náhledy fotek podle #[Thumbnails] u vlastností entit')]
class WarmThumbnailsCommand extends Command
{
	private const int BATCH_SIZE = 100;


	public function __construct(
		private readonly EntityManager $em,
		private readonly Thumbnails $thumbnails,
	) {
		parent::__construct();
	}


	protected function configure(): void
	{
		$this->addOption('place', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Jen tato místa (fancyadmin.images.places, varianty šířek: ' . ImagePlaces::WIDTHS . ')');
		$this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Jen vypíše, které vlastnosti a kolik fotek projde');
	}


	protected function executeCommand(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		/** @var list<string> $only */
		$only = $input->getOption('place');
		foreach ($only as $place) {
			if ($place !== ImagePlaces::WIDTHS) {
				$this->thumbnails->getPlaces()->get($place);
			}
		}

		$targets = self::targets($this->em);
		if (!$targets) {
			$io->warning('Žádná vlastnost entity nemá #[Thumbnails], není co vyrábět.');
			return self::SUCCESS;
		}

		/** @var class-string<File> $fileClass */
		$fileClass = $this->em->findEntityClassByInterface(File::class);
		foreach ($targets as [$class, $property, $places]) {
			$places = $only ? array_values(array_intersect($places, $only)) : $places;
			if (!$places) {
				continue;
			}
			$ids = array_values(array_unique(array_filter($this->em->createQuery("SELECT IDENTITY(e.$property) FROM $class e WHERE e.$property IS NOT NULL")->getSingleColumnResult())));
			$io->writeln(sprintf('%s::$%s - %d fotek, místa %s', $class, $property, count($ids), implode(', ', $places)));
			if ($input->getOption('dry-run')) {
				continue;
			}
			foreach (array_chunk($ids, self::BATCH_SIZE) as $chunk) {
				foreach ($this->em->getRepository($fileClass)->findBy(['id' => $chunk]) as $file) {
					if ($file instanceof File && !$file->getIsPrivate() && !$file->getIsArchived()) {
						$this->thumbnails->warm($file, $places);
					}
				}
				$this->em->clear();
			}
		}

		return self::SUCCESS;
	}


	/**
	 * Vlastnosti entit s #[Thumbnails], které jsou vazbou na soubor.
	 *
	 * @return list<array{class-string, string, list<string>}> [entita, vlastnost, místa]
	 */
	public static function targets(EntityManager $em): array
	{
		$targets = [];
		/** @var ClassMetadata<object> $metadata */
		foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
			if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass) {
				continue;
			}
			foreach ($metadata->getAssociationNames() as $property) {
				$target = $metadata->getAssociationTargetClass($property);
				if (!$metadata->isSingleValuedAssociation($property) || !is_a($target, File::class, true)) {
					continue;
				}
				$attribute = (new ReflectionClass($metadata->getName()))->getProperty($property)->getAttributes(ThumbnailsAttribute::class)[0] ?? null;
				if ($attribute !== null) {
					$targets[] = [$metadata->getName(), $property, $attribute->newInstance()->places];
				}
			}
		}
		return $targets;
	}
}
