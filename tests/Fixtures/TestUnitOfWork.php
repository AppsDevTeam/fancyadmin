<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Tests\Fixtures;

use Doctrine\ORM\UnitOfWork;

/**
 * UnitOfWork s predem danymi naplanovanymi zmenami - pro posluchace onFlush,
 * kteri se jen ptaji, co se uklada a maze.
 */
final class TestUnitOfWork extends UnitOfWork
{
	/**
	 * @param list<object> $updates
	 * @param list<object> $insertions
	 * @param list<object> $deletions
	 * @noinspection PhpMissingParentConstructorInspection
	 */
	public function __construct(
		private readonly array $updates = [],
		private readonly array $insertions = [],
		private readonly array $deletions = [],
	) {
	}

	public function getScheduledEntityUpdates(): array
	{
		return $this->updates;
	}

	public function getScheduledEntityInsertions(): array
	{
		return $this->insertions;
	}

	public function getScheduledEntityDeletions(): array
	{
		return $this->deletions;
	}

	public function isScheduledForDelete(object $entity): bool
	{
		return in_array($entity, $this->deletions, true);
	}
}
