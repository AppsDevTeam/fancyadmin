<?php

declare(strict_types=1);

use ADT\Datagrid\Component\DataGrid;
use ADT\DoctrineComponents\QueryObject\QueryObjectByMode;
use ADT\DoctrineComponents\QueryObject\QueryObjectInterface;
use ADT\FancyAdmin\Tests\Fixtures\TestAuthLogGrid;
use ADT\FancyAdmin\Tests\Fixtures\TestChangeLogGrid;
use ADT\FancyAdmin\Tests\Fixtures\TestTranslator;
use Contributte\Datagrid\Filter\FilterDateRange;
use Nette\Utils\ArrayHash;
use Tester\Assert;

/**
 * Filtr Datum gridu Logy zmen a Prihlaseni (DateRangeFilter): QueryObjectDataSource filtr obdobi bez podminky
 * preskoci, podminka z traitu omezi sloupec createdAt na cele dny.
 */

require __DIR__ . '/bootstrap.php';


/** Ulozene pokrocile filtry (addAdvancedFilteredSearch) ctou databazi, sloupce a filtry ji nepotrebuji. */
final class DateRangeLogGrid extends DataGrid
{
	public function addAdvancedFilteredSearch(): void
	{
	}
}


/** Zaznamena volani by(), dotaz se nestavi */
final class DateRangeQuery implements QueryObjectInterface
{
	/** @var list<array{array|string, mixed, QueryObjectByMode}> */
	public array $byCalls = [];

	public function by(array|string $column, mixed $value, QueryObjectByMode $mode = QueryObjectByMode::AUTO): static
	{
		$this->byCalls[] = [$column, $value, $mode];
		return $this;
	}

	public function byId($id): static { throw new LogicException; }
	public function orderBy(array|string $field, ?string $order = null): static { throw new LogicException; }
	public function fetch(?int $limit = null): array { throw new LogicException; }
	public function fetchIterable(): Generator { throw new LogicException; }
	public function fetchOne(bool $strict = true): object { throw new LogicException; }
	public function fetchOneOrNull(bool $strict = true): object|null { throw new LogicException; }
	public function fetchPairs(?string $value, ?string $key): array { throw new LogicException; }
	public function fetchField(string $field): array { throw new LogicException; }
}


/** @return list<array{array|string, list<string|null>, QueryObjectByMode}> volani by() po podmince filtru Datum */
function applyDateRange(object $gridComponent, array $value): array
{
	$grid = new DateRangeLogGrid();
	$gridComponent->initGrid($grid);
	$filter = $grid->getFilter('createdAt');
	Assert::type(FilterDateRange::class, $filter);
	Assert::notNull($filter->getConditionCallback());

	$query = new DateRangeQuery();
	($filter->getConditionCallback())($query, ArrayHash::from($value));

	return array_map(fn(array $call) => [$call[0], array_map(fn(?DateTimeInterface $date) => $date?->format('Y-m-d H:i:s'), $call[1]), $call[2]], $query->byCalls);
}


foreach (['Logy zmen' => fn() => new TestChangeLogGrid(new TestTranslator()), 'Prihlaseni' => fn() => new TestAuthLogGrid(new TestTranslator())] as $_name => $_factory) {
	test("$_name: obdobi od - do omezi createdAt od zacatku prvniho do konce posledniho dne", function () use ($_factory) {
		Assert::equal(
			[['createdAt', ['2001-02-03 00:00:00', '2001-02-04 23:59:59'], QueryObjectByMode::BETWEEN]],
			applyDateRange($_factory(), ['from' => '2001-02-03', 'to' => '2001-02-04']),
		);
	});

	// mez null prevadi QueryObject::by() u BETWEEN na >= / <=
	test("$_name: prazdna mez zustane null", function () use ($_factory) {
		Assert::equal(
			[['createdAt', ['2001-02-03 00:00:00', null], QueryObjectByMode::BETWEEN]],
			applyDateRange($_factory(), ['from' => '2001-02-03', 'to' => '']),
		);
		Assert::equal(
			[['createdAt', [null, '2001-02-04 23:59:59'], QueryObjectByMode::BETWEEN]],
			applyDateRange($_factory(), ['from' => '', 'to' => '2001-02-04']),
		);
	});

	test("$_name: datum ve formatu datagridu (j. n. Y) se precte taky", function () use ($_factory) {
		Assert::equal(
			[['createdAt', ['2001-02-03 00:00:00', '2001-02-04 23:59:59'], QueryObjectByMode::BETWEEN]],
			applyDateRange($_factory(), ['from' => '3. 2. 2001', 'to' => '4. 2. 2001']),
		);
	});

	test("$_name: necitelna hodnota z adresy neomezi a nespadne", function () use ($_factory) {
		Assert::same([], applyDateRange($_factory(), ['from' => 'abc', 'to' => '']));
	});
}
