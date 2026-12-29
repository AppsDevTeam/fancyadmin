<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Images;

use ADT\DoctrineComponents\TransactionCallbacksInterface;
use ADT\FancyAdmin\Model\Entities\File;
use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Gedmo\SoftDeleteable\SoftDeleteable;

/**
 * Po flush: vyrobí naplánované náhledy (Thumbnails::schedule()) a po smazání souboru smaže i jeho náhledy - jinak by po
 * každé výměně fotky zůstaly v úložišti. Mazání stejně jako adt/files FileListener: soft-deletable soubor se nemaže,
 * zrušené odebrání (orphanRemoval vrácený SoftDeleteable vlastníka) se nepočítá, náhledy zmizí až po commitu.
 */
final class ThumbnailListener implements EventSubscriber
{
	/** @var list<File> */
	private array $removed = [];


	public function __construct(
		private readonly Thumbnails $thumbnails,
		// dekorátor adt/doctrine-components (afterCommit) - událost nese podkladový EntityManager bez něj
		private readonly EntityManagerInterface $em,
	) {
	}


	public function getSubscribedEvents(): array
	{
		return [Events::preRemove, Events::postFlush];
	}


	public function preRemove(PreRemoveEventArgs $args): void
	{
		$entity = $args->getObject();
		if ($entity instanceof File && !$entity instanceof SoftDeleteable && !$entity->getIsPrivate()) {
			$this->removed[] = $entity;
		}
	}


	public function postFlush(PostFlushEventArgs $args): void
	{
		$em = $args->getObjectManager();
		$filenames = [];
		foreach ($this->removed as $file) {
			if (!$em->contains($file) && $file->getFilename() !== '') {
				$filenames[] = $file->getFilename();
			}
		}
		$this->removed = [];

		if ($filenames) {
			$delete = function () use ($filenames): void {
				foreach ($filenames as $filename) {
					$this->thumbnails->deleteFor($filename);
				}
			};
			if ($this->em instanceof TransactionCallbacksInterface) {
				$this->em->afterCommit($delete);
			} elseif (!$this->em->getConnection()->isTransactionActive()) {
				$delete();
			}
			// bez callbacku commitu náhledy zůstanou - uklidí je fancyadmin:images:cleanup
		}

		$this->thumbnails->processScheduled();
	}
}
