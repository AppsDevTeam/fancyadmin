<?php

declare(strict_types=1);

use ADT\Datagrid\Component\DataGrid;
use ADT\FancyAdmin\Tests\Fixtures\TestChangeLogGrid;
use ADT\FancyAdmin\Tests\Fixtures\TestTranslator;
use Contributte\Datagrid\Filter\OneColumnFilter;
use Tester\Assert;

/**
 * Sloupce a filtry gridu Logy zmen (ChangeLogGridTrait::initGrid()).
 *
 * Datagrid dava kazdemu sloupci tridu `col-<klic>` a `col-action` patri sloupci s akcemi radku
 * (_datagrid.scss: sticky vpravo, `> div` jako inline-flex). Sloupec akce zmeny s klicem `action`
 * ji dostal taky a panel jeho filtru v hlavicce pak neslo zavrit. Klic je proto `changeAction`,
 * hodnota se dal cte z property `action`.
 */

require __DIR__ . '/bootstrap.php';


/** Ulozene pokrocile filtry (addAdvancedFilteredSearch) ctou databazi, sloupce a filtry ji nepotrebuji. */
final class ChangeLogColumnsGrid extends DataGrid
{
	public function addAdvancedFilteredSearch(): void
	{
	}
}


function changeLogGrid(): DataGrid
{
	$grid = new ChangeLogColumnsGrid();
	(new TestChangeLogGrid(new TestTranslator()))->initGrid($grid);
	return $grid;
}


test('zadny sloupec nema klic action (trida col-action patri sloupci akci radku)', function () {
	Assert::false(array_key_exists('action', changeLogGrid()->getColumns()));
});


test('sloupec akce zmeny ma klic changeAction a cte property action', function () {
	$columns = changeLogGrid()->getColumns();

	Assert::true(array_key_exists('changeAction', $columns));
	Assert::same('action', $columns['changeAction']->getColumn());
});


test('filtr akce zmeny ma klic sloupce a filtruje podle property action', function () {
	$filter = changeLogGrid()->getFilter('changeAction');

	Assert::type(OneColumnFilter::class, $filter);
	Assert::same('action', $filter->getColumn());
});
