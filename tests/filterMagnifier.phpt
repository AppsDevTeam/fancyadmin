<?php

declare(strict_types=1);

use Tester\Assert;

/**
 * Lupa ve filtru datagridu (assets/scss/_theme.scss, pravidlo .form-group-filter:has(...)).
 *
 * Patri jen textovemu poli hledani. Vyberovy filtr (Tom Select) ma uvnitr obalu .ts-wrapper
 * taky textovy input, takze bez vyjimky dostal lupu pres popisek a odsazeni mu posunulo text.
 */

require __DIR__ . '/bootstrap.php';


/** @return list<string> selektory pravidel, ktera kresli lupu (::before s ikonou) u .form-group-filter */
function magnifierSelectors(): array
{
	$scss = (string) file_get_contents(__DIR__ . '/../assets/scss/_theme.scss');
	$scss = preg_replace('~/\*.*?\*/~s', '', $scss);
	$scss = preg_replace('~(^|[^:\'"])//[^\n]*~', '$1', $scss);

	preg_match_all('~^(\.form-group-filter[^{]*)\{~m', $scss, $matches);

	return array_map('trim', $matches[1]);
}


test('lupa se kresli jen u filtru s textovym polem', function () {
	$selectors = array_values(array_filter(magnifierSelectors(), fn(string $s) => str_contains($s, ':has(input[type="text"]')));

	Assert::count(1, $selectors);
	Assert::contains('input[type="search"]', $selectors[0]);
});


test('vyberovy filtr (Tom Select, .ts-wrapper) lupu nedostane', function () {
	foreach (magnifierSelectors() as $selector) {
		if (str_contains($selector, ':has(input')) {
			Assert::match('%a%:not(:has(.ts-wrapper))%A?%', $selector);
		}
	}
});
