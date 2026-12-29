<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Console;

use ADT\FancyAdmin\Model\Images\Thumbnails;
use ADT\Files\Storage\LocalStorage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Smaže náhledy, které už nikdo nepotřebuje: originál zmizel (smazaný bez ThumbnailListeneru, obnova zálohy), nebo
 * jejich rozměry už žádné místo nemá (změna fancyadmin.images.places). Soubory s jiným jménem než náhled nechá být.
 * Bez --exec jen vypíše, co by smazal. Náhledy mladší než --min-age nechá - mohou patřit fotce, jejíž uložení ještě
 * neskončilo.
 */
#[AsCommand(name: 'fancyadmin:images:cleanup', description: 'Smaže náhledy bez originálu nebo s rozměry, které už žádné místo nemá')]
class CleanupThumbnailsCommand extends Command
{
	public function __construct(
		private readonly Thumbnails $thumbnails,
	) {
		parent::__construct();
	}


	protected function configure(): void
	{
		$this->addOption('exec', null, InputOption::VALUE_NONE, 'Opravdu smazat (bez něj jen výpis)');
		$this->addOption('min-age', null, InputOption::VALUE_REQUIRED, 'Náhledy mladší než tolik sekund nechá', '86400');
	}


	protected function executeCommand(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$exec = (bool) $input->getOption('exec');
		$threshold = time() - max(0, (int) $input->getOption('min-age'));
		$storage = $this->thumbnails->getThumbnailStorage();

		$count = 0;
		foreach ($storage->list() as $name => [, $mtime]) {
			if ($mtime > $threshold || $this->thumbnails->isOrphan($name) !== true) {
				continue;
			}
			$count++;
			$output->writeln($name);
			if ($exec) {
				$storage->delete($name);
			}
		}

		if ($exec && $storage instanceof LocalStorage) {
			$storage->removeEmptyDirectories();
		}
		$io->success(($exec ? 'Smazáno' : 'K smazání (spusťte s --exec)') . ': ' . $count);
		return self::SUCCESS;
	}
}
