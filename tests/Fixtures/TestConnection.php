<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Tests\Fixtures;

use Doctrine\DBAL\Connection;

/** Spojeni, ktere misto do databaze zapisuje do pole. */
final class TestConnection extends Connection
{
	/** @var list<array{table: string, data: array, types: array}> */
	public array $inserts = [];

	/** @var list<array{table: string, data: array, criteria: array, types: array}> */
	public array $updates = [];

	/** @var list<string> průběh transakcí: begin, commit, rollBack */
	public array $transactions = [];

	/** @var list<self> každé vzniklé spojení, i to, které si otevře AuditLogger pro detached zápis */
	public static array $created = [];

	/** @noinspection PhpMissingParentConstructorInspection */
	public function __construct()
	{
		self::$created[] = $this;
	}

	public function beginTransaction(): void
	{
		$this->transactions[] = 'begin';
	}

	public function commit(): void
	{
		$this->transactions[] = 'commit';
	}

	public function rollBack(): void
	{
		$this->transactions[] = 'rollBack';
	}

	public function insert(string $table, array $data, array $types = []): int|string
	{
		$this->inserts[] = ['table' => $table, 'data' => $data, 'types' => $types];

		return 1;
	}

	public function update(string $table, array $data, array $criteria = [], array $types = []): int|string
	{
		$this->updates[] = ['table' => $table, 'data' => $data, 'criteria' => $criteria, 'types' => $types];

		return 1;
	}

	public function getParams(): array
	{
		return ['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => self::class];
	}

	/** @return array{table: string, data: array, types: array}|null */
	public function getLastInsert(): ?array
	{
		return $this->inserts ? $this->inserts[array_key_last($this->inserts)] : null;
	}

	/** @return array{table: string, data: array, criteria: array, types: array}|null */
	public function getLastUpdate(): ?array
	{
		return $this->updates ? $this->updates[array_key_last($this->updates)] : null;
	}
}
