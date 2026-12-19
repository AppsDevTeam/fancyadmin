<?php

declare(strict_types=1);

use Tester\Assert;

/**
 * Lupa ve filtru datagridu (assets/scss/_theme.scss, pravidlo .form-group-filter:is(...)).
 *
 * Patří jen hledání (.grid-filter-search) a textovému filtru (.form-group-filter-text z adt/datagrid-components).
 * Výčet podle typu inputu nefungoval: textové pole má uvnitř i výběrový filtr (Tom Select, .ts-wrapper),
 * filtr data a rozsahu dat (date input), takže lupu dostávaly taky.
 */

require __DIR__ . '/bootstrap.php';


/** @return list<string> selektory pravidel na nejvyšší úrovni, která začínají .form-group-filter */
function filterGroupSelectors(): array
{
	$scss = (string) file_get_contents(__DIR__ . '/../assets/scss/_theme.scss');
	$scss = preg_replace('~/\*.*?\*/~s', '', $scss);
	$scss = preg_replace('~(^|[^:\'"])//[^\n]*~', '$1', $scss);

	preg_match_all('~^(\.form-group-filter[^{]*)\{~m', $scss, $matches);

	return array_map('trim', $matches[1]);
}


test('lupu kreslí jen pravidlo pro hledání a textový filtr', function () {
	$selectors = array_values(array_filter(filterGroupSelectors(), fn(string $s) => $s !== '.form-group-filter'));

	Assert::same(['.form-group-filter:is(.grid-filter-search, .form-group-filter-text)'], $selectors);
});


test('pravidlo lupy nevybírá podle typu inputu', function () {
	foreach (filterGroupSelectors() as $selector) {
		Assert::notContains(':has(input', $selector);
	}
});
