<?php

declare(strict_types=1);

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\FancyAdmin\Core\FancyAdminPresenterFactory;
use ADT\FancyAdmin\DI\FancyAdminExtension;
use ADT\FancyAdmin\Model\Images\ImagePlaces;
use ADT\FancyAdmin\Model\Images\ImageUpload;
use ADT\FancyAdmin\Model\Images\ThumbnailListener;
use ADT\FancyAdmin\Model\Images\Thumbnails;
use ADT\FancyAdmin\UI\Presenters\Defaults\Portal\ThumbnailPresenter;
use Nette\Bridges\ApplicationLatte\LatteFactory;
use Nette\DI\ContainerBuilder;
use Nette\DI\Definitions\Reference;
use Nette\DI\Definitions\Statement;
use Nette\Schema\Processor;
use Tester\Assert;

/**
 * Zapojení fotek v DI (images.enabled): bez zapnutí se nic nezaregistruje (projekty bez fotek se nezmění), se zapnutím
 * služby, filtry Latte, callback fronty a presenter Portal:Thumbnail; chybná konfigurace kontejner nesestaví.
 */

require __DIR__ . '/bootstrap.php';

const IMAGES_COLORS = [
	'backgroundColor' => '#ffffff', 'dashboardAccentColor' => '#3366cc', 'primaryColor' => '#3366cc', 'primaryColorDark' => '#2952a3',
	'primaryColorDark20' => '#1f3d7a', 'secondaryColor' => '#66cc33', 'secondaryColorDark' => '#52a329', 'secondaryColorDarker' => '#3d7a1f',
	'ternaryColor' => '#cccccc', 'ternaryTextColor' => '#333333', 'loginBackground' => '#000000', 'loginInputTextColor' => '#ffffff',
	'loginBackgroundInput' => '#222222', 'loginBackgroundInputFocus' => '#333333', 'inputBorder' => '#cccccc', 'inputFocusBorder' => '#3366cc',
	'inputFocusBackground' => '#f5f5f5',
];

/**
 * Rozšíření s konfigurací images a builder jeho compileru s parametry projektu.
 *
 * @param array<string, mixed> $images
 * @return array{FancyAdminExtension, ContainerBuilder}
 */
function imagesExtension(array $images, array $parameters = ['wwwDir' => '/app/www', 'tempDir' => '/app/temp']): array
{
	$compiler = new Nette\DI\Compiler();
	$compiler->getContainerBuilder()->parameters = $parameters;
	$extension = new FancyAdminExtension();
	$extension->setCompiler($compiler, 'fancyadmin');
	$extension->setConfig(new Processor()->process($extension->getConfigSchema(), ['locksDir' => '/var/lock', 'colors' => IMAGES_COLORS, 'images' => $images]));
	return [$extension, $compiler->getContainerBuilder()];
}

function callPrivate(FancyAdminExtension $extension, string $method, mixed ...$arguments): mixed
{
	return new ReflectionMethod($extension, $method)->invoke($extension, ...$arguments);
}

/** Latte, fronta a presenter factory projektu */
function withProjectServices(ContainerBuilder $builder): ContainerBuilder
{
	$builder->addFactoryDefinition('latte.latteFactory')->setImplement(LatteFactory::class);
	$builder->addDefinition('queue')->setType(BackgroundQueue::class)->setFactory(BackgroundQueue::class, ['config' => []]);
	$builder->addDefinition('presenterFactory')->setFactory(FancyAdminPresenterFactory::class);
	return $builder;
}


test('výchozí konfigurace: fotky vypnuté, rozumné limity', function () {
	$config = imagesExtension([])[0]->getConfig();
	Assert::false($config->images->enabled);
	Assert::same([], $config->images->places);
	Assert::same([], $config->images->widths);
	Assert::null($config->images->thumbnailStorage);
	Assert::same(82, $config->images->quality);
	Assert::same(4000, $config->images->maxEdge);
	Assert::same(45 * 1024 * 1024, $config->images->maxFileSize);
});


test('bez images.enabled žádná služba, filtr, callback ani presenter - projekty bez fotek se nezmění', function () {
	[$extension, $builder] = imagesExtension([]);
	withProjectServices($builder);

	callPrivate($extension, 'registerQueueCallbacks', $builder);
	callPrivate($extension, 'registerDefaultPresenters');

	Assert::same([], $builder->findByType(Thumbnails::class));
	Assert::same([], $builder->getDefinition('latte.latteFactory')->getResultDefinition()->getSetup());
	Assert::false(isset($builder->getDefinition('queue')->getFactory()->arguments['config']['callbacks'][Thumbnails::QUEUE_CALLBACK]));
	$map = $builder->getDefinition('presenterFactory')->getSetup()[0]->arguments[0];
	Assert::false(isset($map['Portal:Thumbnail']));
});


test('se zapnutím služby, listener, příkazy a presenter; výchozí úložiště náhledů pod /data/', function () {
	if (!extension_loaded('imagick')) {
		Tester\Environment::skip('images.enabled vyžaduje imagick');
	}
	[$extension, $builder] = imagesExtension(['enabled' => true, 'places' => ['team' => [345, 345]]]);
	callPrivate($extension, 'loadImagesConfiguration');

	Assert::same(ImagePlaces::class, $builder->getDefinition('fancyadmin.images.places')->getFactory()->getEntity());
	Assert::same(ImageUpload::class, $builder->getDefinition('fancyadmin.images.upload')->getFactory()->getEntity());
	$thumbnails = $builder->getDefinition('fancyadmin.images.thumbnails')->getFactory();
	Assert::equal(new Statement(ADT\Files\Storage\LocalStorage::class, ['/app/www/data/thumbnails', '/data/thumbnails']), $thumbnails->arguments['thumbnailStorage']);
	Assert::same('/app/temp/fancyadmin-images', $thumbnails->arguments['tempDir']);
	Assert::same(ThumbnailListener::class, $builder->getDefinition('fancyadmin.images.listener')->getFactory()->getEntity());
	Assert::false($builder->getDefinition('fancyadmin.images.listener')->getAutowired());
	Assert::true($builder->hasDefinition('fancyadmin.warmThumbnails'));
	Assert::true($builder->hasDefinition('fancyadmin.cleanupThumbnails'));
	Assert::same(ThumbnailPresenter::class, $builder->getDefinition('fancyadmin.defaultPresenter.portal.Thumbnail')->getType());
});


test('vlastní úložiště náhledů i originálů (S3) projde beze změny', function () {
	if (!extension_loaded('imagick')) {
		Tester\Environment::skip('images.enabled vyžaduje imagick');
	}
	[$extension, $builder] = imagesExtension(['enabled' => true, 'thumbnailStorage' => '@files.thumbnails', 'originalStorage' => '@files.storage', 'tempDir' => '/tmp/x']);
	callPrivate($extension, 'loadImagesConfiguration');
	$arguments = $builder->getDefinition('fancyadmin.images.thumbnails')->getFactory()->arguments;
	Assert::same('@files.thumbnails', $arguments['thumbnailStorage']);
	Assert::same('@files.storage', $arguments['originalStorage']);
	Assert::same('/tmp/x', $arguments['tempDir']);
});


test('filtry Latte, callback fronty a presenter Portal:Thumbnail', function () {
	[$extension, $builder] = imagesExtension(['enabled' => true]);
	withProjectServices($builder);

	callPrivate($extension, 'registerImageFilters', $builder);
	callPrivate($extension, 'registerQueueCallbacks', $builder);
	callPrivate($extension, 'registerDefaultPresenters');

	$filters = array_map(fn($setup) => $setup->arguments[0], $builder->getDefinition('latte.latteFactory')->getResultDefinition()->getSetup());
	Assert::same(['thumbnail', 'thumbnailSrcset', 'thumbnailFocus', 'thumbnailWidths'], $filters);
	$callback = $builder->getDefinition('queue')->getFactory()->arguments['config']['callbacks'][Thumbnails::QUEUE_CALLBACK];
	Assert::equal([new Reference('fancyadmin.images.thumbnails'), 'process'], $callback['callback']);
	$map = $builder->getDefinition('presenterFactory')->getSetup()[0]->arguments[0];
	Assert::same(ThumbnailPresenter::class, $map['Portal:Thumbnail']);
});


test('chybná místa nebo chybějící wwwDir kontejner nesestaví', function () {
	if (!extension_loaded('imagick')) {
		Tester\Environment::skip('images.enabled vyžaduje imagick');
	}
	Assert::exception(fn() => callPrivate(imagesExtension(['enabled' => true, 'places' => ['team' => [0, 10]]])[0], 'loadImagesConfiguration'), RuntimeException::class, "fancyadmin: Místo fotky 'team'%a%docs/images.md.");
	Assert::exception(fn() => callPrivate(imagesExtension(['enabled' => true], ['tempDir' => '/t'])[0], 'loadImagesConfiguration'), RuntimeException::class, '%a%chybí parametr wwwDir%a%');
	Assert::exception(fn() => callPrivate(imagesExtension(['enabled' => true, 'widths' => [800, 0]])[0], 'loadImagesConfiguration'), RuntimeException::class, "fancyadmin: Šířky variant%a%docs/images.md.");
});


test('šířky variant z konfigurace dostane registr míst', function () {
	if (!extension_loaded('imagick')) {
		Tester\Environment::skip('images.enabled vyžaduje imagick');
	}
	[$extension, $builder] = imagesExtension(['enabled' => true, 'widths' => [800, 480]]);
	callPrivate($extension, 'loadImagesConfiguration');
	Assert::same([[], [800, 480]], $builder->getDefinition('fancyadmin.images.places')->getFactory()->arguments);
});
