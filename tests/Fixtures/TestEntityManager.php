<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Tests\Fixtures;

use ADT\DoctrineComponents\EntityManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ClassMetadataFactory;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use Exception;
use ReflectionClass;

/**
 * EntityManager, ktery misto databaze vraci pole entit drzene v pameti.
 * Staci na kod, ktery si jen necha najit entitni tridu a vytahnout zaznamy.
 */
final class TestEntityManager extends EntityManager
{
	/** @var array<class-string, TestRepository> */
	private array $repositories = [];

	/** @var list<class-string> */
	private array $entityClasses;

	private ?Connection $testConnection = null;

	/** @var array<class-string, ClassMetadata> */
	private array $metadata = [];

	/** @var list<object> entity předané persist() */
	public array $persisted = [];

	/** @noinspection PhpMissingParentConstructorInspection */
	public function __construct(array $entityClasses = [], ?Connection $connection = null)
	{
		$this->entityClasses = $entityClasses;
		$this->testConnection = $connection;
	}

	public function getConnection(): Connection
	{
		return $this->testConnection ??= new TestConnection();
	}

	public function beginTransaction(): void
	{
		$this->getConnection()->beginTransaction();
	}

	public function commit(): void
	{
		$this->getConnection()->commit();
	}

	public function rollback(): void
	{
		$this->getConnection()->rollBack();
	}

	public function getClassMetadata(string $className): ClassMetadata
	{
		if (!isset($this->metadata[$className])) {
			$metadata = new ClassMetadata($className);
			$metadata->initializeReflection(new RuntimeReflectionService());
			$this->metadata[$className] = $metadata;
		}

		return $this->metadata[$className];
	}

	public function getMetadataFactory(): ClassMetadataFactory
	{
		return new TestClassMetadataFactory(array_map($this->getClassMetadata(...), $this->entityClasses));
	}

	public int $flushCount = 0;

	/** Nové entity se jen zapamatují - do databáze se nic neukládá */
	public function persist(object $object): void
	{
		$this->persisted[] = $object;
	}

	public function flush(): void
	{
		$this->flushCount++;
	}

	/** Naplánované změny pro posluchače onFlush (getScheduledEntityInsertions/Updates). */
	public ?UnitOfWork $unitOfWork = null;

	public function getUnitOfWork(): UnitOfWork
	{
		return $this->unitOfWork ?? throw new Exception('TestEntityManager: UnitOfWork nenastaven (TestUnitOfWork::create)');
	}

	public function getRepository(string $className): EntityRepository
	{
		return $this->repositories[$className] ??= new TestRepository();
	}

	public function findEntityClassByInterface(string $interfaceName): string
	{
		foreach ($this->entityClasses as $className) {
			if (new ReflectionClass($className)->implementsInterface($interfaceName)) {
				return $className;
			}
		}

		throw new Exception('There is no entity with interface "' . $interfaceName . '".');
	}
}

/**
 * Repozitar, ktery si pamatuje, s jakymi kriterii se ho kdo ptal - testy tak muzou
 * overit i to, ze se filtruje na spravny sloupec.
 */
final class TestRepository extends EntityRepository
{
	/** @var list<object> */
	public array $entities = [];

	/** @var list<array> */
	public array $findByCalls = [];

	/** @noinspection PhpMissingParentConstructorInspection */
	public function __construct()
	{
	}

	public function findAll(): array
	{
		return $this->entities;
	}

	public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null): array
	{
		$this->findByCalls[] = $criteria;

		return array_values(array_filter(
			$this->entities,
			fn(object $entity) => self::matches($entity, $criteria),
		));
	}

	public function findOneBy(array $criteria, ?array $orderBy = null): ?object
	{
		return $this->findBy($criteria)[0] ?? null;
	}

	private static function matches(object $entity, array $criteria): bool
	{
		foreach ($criteria as $property => $value) {
			$getter = 'get' . ucfirst($property);
			if ($entity->$getter() !== $value) {
				return false;
			}
		}

		return true;
	}
}

/** Tovarna na metadata nad pevne danym seznamem entit. */
final class TestClassMetadataFactory extends ClassMetadataFactory
{
	/** @var list<ClassMetadata> */
	private array $testMetadata;

	/** @param list<ClassMetadata> $metadata */
	public function __construct(array $metadata = [])
	{
		$this->testMetadata = $metadata;
	}

	public function getAllMetadata(): array
	{
		return $this->testMetadata;
	}

	public function getMetadataFor(string $className): ClassMetadata
	{
		foreach ($this->testMetadata as $metadata) {
			if ($metadata->getName() === $className) {
				return $metadata;
			}
		}

		throw new Exception('Neznama entita ' . $className . '.');
	}

	public function hasMetadataFor(string $className): bool
	{
		foreach ($this->testMetadata as $metadata) {
			if ($metadata->getName() === $className) {
				return true;
			}
		}

		return false;
	}

	public function isTransient(string $className): bool
	{
		return false;
	}
}


/**
 * UnitOfWork s naplánovanými změnami bez databáze - jen pro posluchače onFlush.
 */
final class TestUnitOfWork extends UnitOfWork
{
	/** @var list<object> */
	public array $insertions = [];

	/** @var list<object> */
	public array $updates = [];

	/** @var list<object> */
	public array $deletions = [];

	/**
	 * @param list<object> $insertions
	 * @param list<object> $updates
	 * @param list<object> $deletions
	 */
	public static function create(array $insertions = [], array $updates = [], array $deletions = []): self
	{
		$uow = new ReflectionClass(self::class)->newInstanceWithoutConstructor();
		$uow->insertions = $insertions;
		$uow->updates = $updates;
		$uow->deletions = $deletions;
		return $uow;
	}

	public function getScheduledEntityInsertions(): array
	{
		return $this->insertions;
	}

	public function getScheduledEntityUpdates(): array
	{
		return $this->updates;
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
