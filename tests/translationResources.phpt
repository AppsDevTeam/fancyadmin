<?php

declare(strict_types=1);

use ADT\FancyAdmin\DI\FancyAdminExtension;
use ADT\Forms\DI\NetteFormsComponentsExtension;
use Nette\DI\Compiler;
use Tester\Assert;

/**
 * Překlady pro contributte/translation: vlastní texty balíčku a výchozí validační hlášky
 * Nette Forms z adt/nette-forms-components, i když si projekt jejich rozšíření nezaregistruje.
 */

require __DIR__ . '/bootstrap.php';


function translationResources(bool $withFormsExtension): array
{
	$compiler = new Compiler();
	$extension = new FancyAdminExtension();
	$compiler->addExtension('fancyadmin', $extension);
	if ($withFormsExtension) {
		$compiler->addExtension('netteFormsComponents', new NetteFormsComponentsExtension());
	}
	return array_map('realpath', $extension->getTranslationResources());
}


test('bez rozšíření adt/nette-forms-components přidá jeho hlášky fancyadmin', function () {
	$resources = translationResources(false);

	Assert::count(2, $resources);
	Assert::true(is_file($resources[1] . '/messages.cs.neon'));
	Assert::contains('This field is required.', (string) file_get_contents($resources[1] . '/messages.cs.neon'));
});


test('s rozšířením je projekt načte sám, fancyadmin je nezdvojí', function () {
	Assert::count(1, translationResources(true));
});
