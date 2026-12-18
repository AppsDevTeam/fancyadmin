<?php

declare(strict_types=1);

use ADT\FancyAdmin\UI\Presenters\BasePresenterTrait;
use ADT\FancyAdmin\UI\Presenters\SidePanelSecurity;
use ADT\FancyAdmin\UI\Presenters\Tablets\TabletsPresenterTrait;
use Nette\Application\ForbiddenRequestException;
use Nette\Application\UI\Presenter;
use Tester\Assert;

/**
 * Panely zprava balíčku: každý má atribut s právem a formulář tabletů hlídá právo i při odeslání.
 */

require __DIR__ . '/bootstrap.php';

abstract class TabletsBasePresenter extends Presenter
{
	use BasePresenterTrait;
}

final class ReadOnlyTabletsPresenter extends TabletsBasePresenter
{
	use TabletsPresenterTrait;

	public function canEditTablets(): bool
	{
		return false;
	}

	protected function getTabletPairingUrl(string $token): string
	{
		return '';
	}

	protected function getTabletQrSvg(string $url): string
	{
		return '';
	}
}

test('kazdy panel zprava v balicku ma atribut s pravem', function () {
	$unsecured = [];
	$src = realpath(__DIR__ . '/../src');
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src . '/UI/Presenters')) as $file) {
		if ($file->getExtension() !== 'php') {
			continue;
		}

		$type = 'ADT\\FancyAdmin\\' . str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen($src) + 1));
		if (!class_exists($type) && !trait_exists($type)) {
			continue;
		}

		foreach ((new ReflectionClass($type))->getMethods() as $method) {
			$name = lcfirst(substr($method->getName(), strlen('createComponent')));
			if (
				str_starts_with($method->getName(), 'createComponent')
				&& $name !== ''
				&& SidePanelSecurity::isSidePanel($name, $method)
				&& !SidePanelSecurity::hasSecurityAttribute($method)
			) {
				$unsecured[] = $method->getDeclaringClass()->getName() . '::' . $method->getName() . '()';
			}
		}
	}

	Assert::same([], array_values(array_unique($unsecured)));
});

test('formular tabletu bez prava upravovat tablety se nevytvori ani pri odeslani', function () {
	$presenter = (new ReflectionClass(ReadOnlyTabletsPresenter::class))->newInstanceWithoutConstructor();

	Assert::exception(
		fn() => (new ReflectionMethod($presenter, 'getForm'))->invoke($presenter),
		ForbiddenRequestException::class,
	);
});
