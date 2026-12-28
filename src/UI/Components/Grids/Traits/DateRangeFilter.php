<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Components\Grids\Traits;

use ADT\DoctrineComponents\QueryObject\QueryObjectInterface;
use ADT\DoctrineComponents\QueryObject\QueryObjectByMode;
use Contributte\Datagrid\Exception\DatagridDateTimeHelperException;
use Contributte\Datagrid\Filter\FilterDateRange;
use Contributte\Datagrid\Utils\DateTimeHelper;
use DateTime;
use Nette\Utils\ArrayHash;

trait DateRangeFilter
{
	/**
	 * QueryObjectDataSource filtr období bez podmínky přeskočí: pole jde vyplnit, ale výpis se nezmění. Podmínka omezí
	 * sloupec filtru od začátku dne „od“ do konce dne „do“; prázdná mez neomezuje, nečitelná hodnota se vynechá.
	 */
	protected function setDateRangeCondition(FilterDateRange $filter): FilterDateRange
	{
		$filter->setCondition(function (QueryObjectInterface $query, ArrayHash|array $value) use ($filter): void {
			$from = self::parseDateRangeBound($value['from'] ?? null, $filter)?->setTime(0, 0);
			$to = self::parseDateRangeBound($value['to'] ?? null, $filter)?->setTime(23, 59, 59);
			if ($from || $to) {
				$query->by($filter->getColumn(), [$from, $to], QueryObjectByMode::BETWEEN);
			}
		});

		return $filter;
	}

	private static function parseDateRangeBound(mixed $value, FilterDateRange $filter): ?DateTime
	{
		if (!is_string($value) || trim($value) === '') {
			return null;
		}

		try {
			return DateTimeHelper::fromString(trim($value), [$filter->getPhpFormat()]);
		} catch (DatagridDateTimeHelperException) {
			return null;
		}
	}
}
