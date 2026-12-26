<?php

declare(strict_types=1);

use ADT\DoctrineComponents\DI\DoctrineComponentsExtension;
use ADT\DoctrineComponents\Listeners\TraitIndexListener;
use ADT\FancyAdmin\DI\FancyAdminExtension;
use Nette\DI\Compiler;
use Nette\DI\ContainerBuilder;
use Tester\Assert;

/**
 * Indexy a unikátní omezení na traitech entit platí i v projektu bez rozšíření doctrineComponents - bez listeneru
 * je Doctrine tiše ignoruje a databáze je nemá.
 */

require __DIR__ . '/bootstrap.php';


/** @return list<string> jména služeb TraitIndexListener po loadConfiguration() */
function traitIndexListeners(bool $doctrineComponents): array
{
	$builder = new ContainerBuilder();
	$builder->parameters['appDir'] = sys_get_temp_dir();
	$compiler = new Compiler($builder);
	if ($doctrineComponents) {
		$compiler->addExtension('doctrineComponents', new DoctrineComponentsExtension());
	}
	$extension = new FancyAdminExtension();
	$extension->setCompiler($compiler, 'fancyadmin');
	$extension->setConfig(['locksDir' => '/var/lock', 'colors' => array_fill_keys([
		'backgroundColor', 'dashboardAccentColor', 'primaryColor', 'primaryColorDark', 'primaryColorDark20',
		'secondaryColor', 'secondaryColorDark', 'secondaryColorDarker', 'ternaryColor', 'ternaryTextColor',
		'loginBackground', 'loginInputTextColor', 'loginBackgroundInput', 'loginBackgroundInputFocus',
		'inputBorder', 'inputFocusBorder', 'inputFocusBackground',
	], '#000000')]);
	$extension->loadConfiguration();

	return array_keys(array_filter(
		$builder->getDefinitions(),
		fn($definition) => $definition->getType() === TraitIndexListener::class,
	));
}


test('projekt bez doctrineComponents dostane listener od fancyadminu', function () {
	Assert::same(['fancyadmin.traitIndexListener'], traitIndexListeners(false));
});


test('s doctrineComponents se listener neregistruje podruhé', function () {
	Assert::same([], traitIndexListeners(true));
});
