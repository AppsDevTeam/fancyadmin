<?php

declare(strict_types=1);

use ADT\DoctrineForms\Form;
use ADT\FancyAdmin\DI\FancyAdminExtension;
use ADT\FancyAdmin\Model\Security\ApiKeyScopes;
use ADT\FancyAdmin\Tests\Fixtures\TestApiKey;
use ADT\FancyAdmin\Tests\Fixtures\TestApiKeyScope;
use ADT\FancyAdmin\Tests\Fixtures\TestIntApiKeyScope;
use ADT\FancyAdmin\Tests\Fixtures\TestUnrelatedEnum;
use ADT\FancyAdmin\UI\Components\Forms\ApiKey\ApiKeyFormTrait;
use Nette\DI\Compiler;
use Nette\Forms\Controls\CheckboxList;
use Nette\Schema\Processor;
use Tester\Assert;

/**
 * Opravneni (scopes) API klicu.
 *
 * Seznam opravneni dava projekt enumem v neonu (fancyadmin: apiKeys: scopeEnum:), klic
 * je ma v JSON sloupci scopes. Bez enumu formular ani grid opravneni nezobrazuji.
 */

require __DIR__ . '/bootstrap.php';

const SCOPES_COLORS = [
	'backgroundColor' => '#fff', 'dashboardAccentColor' => '#fff', 'primaryColor' => '#fff',
	'primaryColorDark' => '#fff', 'primaryColorDark20' => '#fff', 'secondaryColor' => '#fff',
	'secondaryColorDark' => '#fff', 'secondaryColorDarker' => '#fff', 'ternaryColor' => '#fff',
	'ternaryTextColor' => '#fff', 'loginBackground' => '#fff', 'loginInputTextColor' => '#fff',
	'loginBackgroundInput' => '#fff', 'loginBackgroundInputFocus' => '#fff', 'inputBorder' => '#fff',
	'inputFocusBorder' => '#fff', 'inputFocusBackground' => '#fff',
];

function createScopesExtension(array $apiKeys = []): FancyAdminExtension
{
	$extension = new FancyAdminExtension();
	$extension->setCompiler(new Compiler(), 'fancyadmin');
	$extension->setConfig(new Processor()->process(
		$extension->getConfigSchema(),
		['locksDir' => '/var/lock', 'colors' => SCOPES_COLORS, 'apiKeys' => $apiKeys],
	));

	return $extension;
}

function loadApiKeyConfiguration(FancyAdminExtension $extension): void
{
	new ReflectionMethod($extension, 'loadApiKeyConfiguration')->invoke($extension);
}

final class ApiKeyFormHost
{
	use ApiKeyFormTrait;

	public function __construct(ApiKeyScopes $scopes)
	{
		$this->_apiKeyScopes = $scopes;
	}

	public function fields(Form $form): void
	{
		$this->addApiKeyFields($form);
	}
}

test('klic bez opravneni', function () {
	$apiKey = new TestApiKey();

	Assert::same([], $apiKey->getScopes());
	Assert::false($apiKey->hasScope(TestApiKeyScope::OrdersRead));
	Assert::false($apiKey->hasScope('orders.read'));
});

test('opravneni jdou zadat enumem i hodnotou, ulozi se serazena a bez duplicit', function () {
	// Poradi nesmi byt zmenou entity - jinak by kazde ulozeni formulare zapsalo historii.
	$apiKey = new TestApiKey();
	$apiKey->setScopes([TestApiKeyScope::OrdersRead, 'catalog.write', TestApiKeyScope::CatalogWrite]);

	Assert::same(['catalog.write', 'orders.read'], $apiKey->getScopes());
	Assert::true($apiKey->hasScope(TestApiKeyScope::CatalogWrite));
	Assert::true($apiKey->hasScope('orders.read'));
	Assert::false($apiKey->hasScope('orders.write'));
});

test('prazdny seznam opravneni se ulozi jako null', function () {
	$apiKey = new TestApiKey();
	$apiKey->setScopes(['orders.read'])->setScopes([]);

	Assert::null(new ReflectionProperty($apiKey, 'scopes')->getValue($apiKey));
	Assert::same([], $apiKey->getScopes());
});

test('bez enumu jsou opravneni vypnuta', function () {
	$scopes = new ApiKeyScopes();

	Assert::false($scopes->isEnabled());
	Assert::same([], $scopes->getCases());
	Assert::same([], $scopes->getItems());
	Assert::same([], $scopes->getLabels(['orders.read']));
});

test('enum dava polozky formulare a popisky v poradi enumu', function () {
	$scopes = new ApiKeyScopes(TestApiKeyScope::class);

	Assert::true($scopes->isEnabled());
	Assert::same([TestApiKeyScope::OrdersRead, TestApiKeyScope::CatalogWrite], $scopes->getCases());
	Assert::same([
		'orders.read' => 'app.apiKeys.scopes.OrdersRead',
		'catalog.write' => 'app.apiKeys.scopes.CatalogWrite',
	], $scopes->getItems());
	// ulozene poradi je abecedni, zobrazuje se poradi enumu; hodnota, kterou enum uz nezna, se vynecha
	Assert::same(
		['app.apiKeys.scopes.OrdersRead', 'app.apiKeys.scopes.CatalogWrite'],
		$scopes->getLabels(['catalog.write', 'orders.read', 'removed.scope']),
	);
});

test('enum musi existovat, implementovat ApiKeyScope a mit retezcove hodnoty', function () {
	Assert::exception(fn () => new ApiKeyScopes('App\NoSuchEnum'), InvalidArgumentException::class, '%a%musí být enum implementující%a%');
	Assert::exception(fn () => new ApiKeyScopes(stdClass::class), InvalidArgumentException::class, '%a%musí být enum implementující%a%');
	Assert::exception(fn () => new ApiKeyScopes(TestUnrelatedEnum::class), InvalidArgumentException::class, '%a%musí být enum implementující%a%');
	Assert::exception(fn () => new ApiKeyScopes(TestIntApiKeyScope::class), InvalidArgumentException::class, '%a%řetězcové hodnoty%a%');
});

test('konfigurace: bez enumu je sluzba vypnuta', function () {
	$extension = createScopesExtension();
	loadApiKeyConfiguration($extension);

	$factory = $extension->getContainerBuilder()->getDefinition('fancyadmin.apiKeyScopes')->getFactory();
	Assert::same(ApiKeyScopes::class, $factory->getEntity());
	Assert::null($factory->arguments['enumClass']);
});

test('konfigurace: enum projektu jde do sluzby', function () {
	$extension = createScopesExtension(['scopeEnum' => TestApiKeyScope::class]);
	loadApiKeyConfiguration($extension);

	$factory = $extension->getContainerBuilder()->getDefinition('fancyadmin.apiKeyScopes')->getFactory();
	Assert::same(TestApiKeyScope::class, $factory->arguments['enumClass']);
});

test('konfigurace: spatny enum shodi uz sestaveni kontejneru', function () {
	$extension = createScopesExtension(['scopeEnum' => TestUnrelatedEnum::class]);

	Assert::exception(fn () => loadApiKeyConfiguration($extension), InvalidArgumentException::class, '%a%apiKeys.scopeEnum%a%');
});

test('formular bez enumu opravneni nema', function () {
	$form = new Form();
	new ApiKeyFormHost(new ApiKeyScopes())->fields($form);

	Assert::null($form->getComponent('scopes', false));
});

test('formular s enumem ma zaskrtavatka opravneni', function () {
	$form = new Form();
	new ApiKeyFormHost(new ApiKeyScopes(TestApiKeyScope::class))->fields($form);

	$control = $form->getComponent('scopes');
	Assert::type(CheckboxList::class, $control);
	Assert::same([
		'orders.read' => 'app.apiKeys.scopes.OrdersRead',
		'catalog.write' => 'app.apiKeys.scopes.CatalogWrite',
	], $control->getItems());
});

test('formular snese ulozene opravneni, ktere enum uz nezna', function () {
	// Odebrani pripadu z enumu nesmi znemoznit otevrit klic v administraci.
	$form = new Form();
	new ApiKeyFormHost(new ApiKeyScopes(TestApiKeyScope::class))->fields($form);

	$control = $form->getComponent('scopes');
	$control->setDefaultValue(['orders.read', 'removed.scope']);

	Assert::same(['orders.read'], $control->getValue());
});
