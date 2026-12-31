<?php

declare(strict_types=1);

use ADT\Datagrid\Model\Queries\GridFilterQueryFactory;
use ADT\FancyAdmin\DI\FancyAdminExtension;
use ADT\FancyAdmin\Model\Entities;
use ADT\FancyAdmin\Model\Queries\Defaults;
use ADT\FancyAdmin\Model\Queries\Factories;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use ADT\FancyAdmin\Tests\Fixtures\TestAccount;
use ADT\FancyAdmin\Tests\Fixtures\TestConfiguration;
use ADT\FancyAdmin\Tests\Fixtures\TestEntityManager;
use ADT\FancyAdmin\Tests\Fixtures\TestGridFilter;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use Doctrine\ORM\EntityManagerInterface;
use Nette\DI\Compiler;
use Nette\DI\Container;
use Nette\DI\ContainerBuilder;
use Nette\DI\PhpGenerator;
use Tester\Assert;

/**
 * Výchozí query, formuláře a gridy balíčku: projekt bez vlastní třídy a továrny dostane
 * třídu z balíčku, vlastní továrna projektu má přednost.
 */

require __DIR__ . '/bootstrap.php';


test('každá výchozí query jde načíst a implementuje rozhraní své továrny', function () {
	foreach (FancyAdminExtension::DEFAULT_QUERIES as $factory => [$query]) {
		$returnType = (string) new ReflectionMethod($factory, 'create')->getReturnType();
		Assert::true(is_a($query, $returnType, true), "$query implementuje $returnType");
	}
});


test('plán: bez továrny projektu a s jednou entitou se výchozí query registruje', function () {
	$plan = FancyAdminExtension::planDefaultQueries(
		static fn(string $factory): bool => $factory === Factories\IdentityQueryFactory::class,
		static fn(string $interface): array => match ($interface) {
			Entities\Account::class => [TestAccount::class],
			Entities\Configuration::class => [TestConfiguration::class],
			default => [],
		},
	);

	Assert::same([Defaults\AccountQuery::class, TestAccount::class], $plan[Factories\AccountQueryFactory::class]);
	Assert::same([Defaults\ConfigurationQuery::class, TestConfiguration::class], $plan[Factories\ConfigurationQueryFactory::class]);
	// entitu určuje trait, na entitách projektu nezávisí
	Assert::same([Defaults\ChangeLogQuery::class, null], $plan[Factories\ChangeLogQueryFactory::class]);
	// vlastní továrna projektu má přednost
	Assert::false(isset($plan[Factories\IdentityQueryFactory::class]));
	// bez entity projekt funkci nepoužívá
	Assert::false(isset($plan[Factories\TabletQueryFactory::class]));
});


test('plán: dvě entity se stejným rozhraním jsou chyba, ne náhodná volba', function () {
	Assert::exception(
		fn() => FancyAdminExtension::planDefaultQueries(
			static fn(): bool => false,
			static fn(string $interface): array => $interface === Entities\Account::class ? ['App\A', 'App\B'] : [],
		),
		RuntimeException::class,
		'%a%Entities\Account implementují App\A, App\B%a%',
	);
});


test('kontejner: továrny vytvoří výchozí query s entitou projektu a uživatelem', function () {
	$builder = new ContainerBuilder();
	$builder->addDefinition('em')->setType(EntityManagerInterface::class)->setFactory(TestEntityManager::class);
	$builder->addDefinition('securityUser')->setType(SecurityUser::class)->setFactory(TestSecurityUser::class);
	FancyAdminExtension::addDefaultQueryDefinitions($builder, 'fancyadmin.defaultQuery', [
		Factories\AccountQueryFactory::class => [Defaults\AccountQuery::class, TestAccount::class],
		GridFilterQueryFactory::class => [Defaults\GridFilterQuery::class, TestGridFilter::class],
		Factories\ChangeLogQueryFactory::class => [Defaults\ChangeLogQuery::class, null],
	]);

	$container = compileContainer($builder);

	$account = $container->getByType(Factories\AccountQueryFactory::class)->create();
	Assert::type(Defaults\AccountQuery::class, $account);
	Assert::same(TestAccount::class, $account->getEntityClass());

	$gridFilter = $container->getByType(GridFilterQueryFactory::class)->create();
	Assert::type(Defaults\GridFilterQuery::class, $gridFilter);
	Assert::same(TestGridFilter::class, $gridFilter->getEntityClass());

	$changeLog = $container->getByType(Factories\ChangeLogQueryFactory::class)->create();
	Assert::same(\ADT\DoctrineLoggable\Entity\ChangeLog::class, $changeLog->getEntityClass());
});


interface ProjectAccountQueryFactory extends Factories\AccountQueryFactory
{
}


test('kontejner: továrna projektu ze services přebije výchozí query, kterou loadConfiguration ještě nevidělo', function () {
	// Nette načítá services projektu až po loadConfiguration rozšíření - výchozí query tak vznikne
	// vedle továrny projektu a beforeCompile ji musí odebrat
	$builder = new ContainerBuilder();
	$builder->addDefinition('em')->setType(EntityManagerInterface::class)->setFactory(TestEntityManager::class);
	$builder->addDefinition('securityUser')->setType(SecurityUser::class)->setFactory(TestSecurityUser::class);
	FancyAdminExtension::addDefaultQueryDefinitions($builder, 'fancyadmin.defaultQuery', [
		Factories\AccountQueryFactory::class => [Defaults\AccountQuery::class, TestAccount::class],
		Factories\ChangeLogQueryFactory::class => [Defaults\ChangeLogQuery::class, null],
	]);
	$builder->addFactoryDefinition('accountQueryFactory')
		->setImplement(ProjectAccountQueryFactory::class)
		->getResultDefinition()
		->setFactory(Defaults\AccountQuery::class, ['entityClass' => TestAccount::class]);

	FancyAdminExtension::removeOverriddenDefaults($builder, ['fancyadmin.defaultQuery.', 'fancyadmin.defaultComponent.']);

	Assert::false($builder->hasDefinition('fancyadmin.defaultQuery.accountQuery'));
	Assert::true($builder->hasDefinition('fancyadmin.defaultQuery.changeLogQuery'));
	$container = compileContainer($builder);
	Assert::same('accountQueryFactory', $container->findByType(Factories\AccountQueryFactory::class)[0]);
});


test('každý výchozí formulář a grid implementuje rozhraní své továrny', function () {
	foreach (FancyAdminExtension::DEFAULT_COMPONENTS as $factory => [$class]) {
		$returnType = (string) new ReflectionMethod($factory, 'create')->getReturnType();
		Assert::true(is_a($class, $returnType, true), "$class implementuje $returnType");
	}
});


test('plán komponent: továrna projektu má přednost, bez entity se nic neregistruje', function () {
	$plan = FancyAdminExtension::planDefaultComponents(
		static fn(string $factory): bool => $factory === \ADT\FancyAdmin\UI\Components\Forms\Account\AccountFormFactory::class,
		static fn(string $interface): array => match ($interface) {
			Entities\Account::class, Entities\Identity::class => ['App\X', 'App\Y'],
			default => [],
		},
	);

	Assert::false(isset($plan[\ADT\FancyAdmin\UI\Components\Forms\Account\AccountFormFactory::class]));
	// více entit u formuláře nevadí, třídu si zjistí EntityManager
	Assert::same(\ADT\FancyAdmin\UI\Components\Forms\Defaults\SignInForm::class, $plan[\ADT\FancyAdmin\UI\Components\Forms\SignIn\SignInFormFactory::class][0]);
	Assert::same(\ADT\FancyAdmin\UI\Components\Grids\Defaults\AccountGrid::class, $plan[\ADT\FancyAdmin\UI\Components\Grids\Account\AccountGridFactory::class][0]);
	// grid nad logem nezávisí na entitách projektu
	Assert::true(isset($plan[\ADT\FancyAdmin\UI\Components\Grids\ChangeLog\ChangeLogGridFactory::class]));
	Assert::false(isset($plan[\ADT\FancyAdmin\UI\Components\Grids\Tablet\TabletGridFactory::class]));
});


test('kontejner: výchozí formulář a grid se vytvoří a dostanou injekci závislostí', function () {
	$plan = [
		\ADT\FancyAdmin\UI\Components\Forms\SignIn\SignInFormFactory::class => [\ADT\FancyAdmin\UI\Components\Forms\Defaults\SignInForm::class, null],
		\ADT\FancyAdmin\UI\Components\Grids\ChangeLog\ChangeLogGridFactory::class => [\ADT\FancyAdmin\UI\Components\Grids\Defaults\ChangeLogGrid::class, null],
	];

	// InjectExtension prochází getDefinitions(): značku hledá na definici továrny, na výsledné ji nevidí
	$builder = new ContainerBuilder();
	FancyAdminExtension::addDefaultComponentDefinitions($builder, 'fancyadmin.defaultComponent', $plan);
	$inject = new \Nette\DI\Extensions\InjectExtension();
	$inject->setCompiler(new Compiler($builder), 'inject');
	$builder->resolve();
	$inject->beforeCompile();
	foreach (['signInForm', 'changeLogGrid'] as $name) {
		$setup = $builder->getDefinition('fancyadmin.defaultComponent.' . $name)->getResultDefinition()->getSetup();
		$methods = array_map(static fn($statement) => is_array($statement->getEntity()) ? $statement->getEntity()[1] : null, $setup);
		Assert::notSame([], array_filter($methods, static fn($method) => is_string($method) && str_starts_with($method, 'inject')), "$name dostane inject metody");
	}

	// vytvoření komponenty bez služeb, které injekce potřebuje
	$builder = new ContainerBuilder();
	FancyAdminExtension::addDefaultComponentDefinitions($builder, 'fancyadmin.defaultComponent', $plan);
	$container = compileContainer($builder);
	Assert::type(\ADT\FancyAdmin\UI\Components\Forms\Defaults\SignInForm::class, $container->getByType(\ADT\FancyAdmin\UI\Components\Forms\SignIn\SignInFormFactory::class)->create());
	Assert::type(\ADT\FancyAdmin\UI\Components\Grids\Defaults\ChangeLogGrid::class, $container->getByType(\ADT\FancyAdmin\UI\Components\Grids\ChangeLog\ChangeLogGridFactory::class)->create());
});



test('plán: uložené filtry stačí entitě s rozhraním datagridu (projekty fancyadminové rozhraní nemají)', function () {
	$findEntities = static fn(string $interface): array => $interface === \ADT\Datagrid\Model\Entities\GridFilter::class ? ['App\GridFilter'] : [];

	$queries = FancyAdminExtension::planDefaultQueries(static fn(): bool => false, $findEntities);
	Assert::same([Defaults\GridFilterQuery::class, 'App\GridFilter'], $queries[GridFilterQueryFactory::class]);

	$components = FancyAdminExtension::planDefaultComponents(static fn(): bool => false, $findEntities);
	Assert::true(isset($components[\ADT\Datagrid\Component\GridFilter\GridFilterFormFactory::class]));
});


test('rozšíření: výchozí třídy a presentery jsou v kontejneru už po loadConfiguration', function () {
	// decorator a inject zpracují definice v beforeCompile, který běží před naším - definice
	// přidaná až v našem beforeCompile by zůstala bez závislostí i bez decoratoru projektu
	$builder = new ContainerBuilder();
	$builder->parameters['appDir'] = sys_get_temp_dir() . '/fancyadmin-no-app';
	$extension = new FancyAdminExtension();
	$extension->setCompiler(new Compiler($builder), 'fancyadmin');
	$extension->setConfig(['locksDir' => '/var/lock', 'colors' => array_fill_keys([
		'backgroundColor', 'dashboardAccentColor', 'primaryColor', 'primaryColorDark', 'primaryColorDark20',
		'secondaryColor', 'secondaryColorDark', 'secondaryColorDarker', 'ternaryColor', 'ternaryTextColor',
		'loginBackground', 'loginInputTextColor', 'loginBackgroundInput', 'loginBackgroundInputFocus',
		'inputBorder', 'inputFocusBorder', 'inputFocusBackground',
	], '#000000')]);
	$extension->loadConfiguration();

	Assert::true($builder->hasDefinition('fancyadmin.defaultComponent.changeLogGrid'));
	Assert::true($builder->hasDefinition('fancyadmin.defaultQuery.changeLogQuery'));
	// beforeCompile na ni odkazuje z authenticatoru, i když projekt nenačítá config/common.neon
	Assert::true($builder->hasDefinition('fancyadmin.sessionMaxDurationCallback'));
	// presentery najde Nette jen se scanComposer, projekty ho mívají vypnutý
	Assert::same(
		\ADT\FancyAdmin\UI\Presenters\Defaults\Portal\SignPresenter::class,
		$builder->getDefinition('fancyadmin.defaultPresenter.portal.Sign')->getType(),
	);
});


test('výchozí formulář: závislosti přes Kdyby Autowired, nová entita i z rozhraní balíčku', function () {
	Assert::contains(\Kdyby\Autowired\AutowireProperties::class, class_uses(\ADT\FancyAdmin\UI\Components\Forms\Defaults\DefaultBaseForm::class));

	// ConfigurationFormTrait vrací z getEntityClass() rozhraní
	$form = new \ADT\FancyAdmin\UI\Components\Forms\Defaults\ConfigurationForm();
	(fn() => $this->_em = new TestEntityManager([TestConfiguration::class]))->call($form);
	Assert::type(TestConfiguration::class, (fn() => $this->createEntity())->call($form));
});


test('výchozí formuláře mají getTranslator(), přes který překládají jejich traity (AiMcpToken, ApiKey, Passkey, Tablet, hesla)', function () {
	$traitsOf = function (string $class) use (&$traitsOf): array {
		$traits = [];
		foreach (class_uses($class) as $trait) {
			$traits = [...$traits, $trait, ...$traitsOf($trait)];
		}
		$parent = get_parent_class($class);
		return $parent ? [...$traits, ...$traitsOf($parent)] : $traits;
	};

	$missing = [];
	foreach (glob(__DIR__ . '/../src/UI/Components/Forms/Defaults/*.php') as $file) {
		$class = 'ADT\\FancyAdmin\\UI\\Components\\Forms\\Defaults\\' . basename($file, '.php');
		if ((new ReflectionClass($class))->isAbstract()) {
			continue;
		}
		foreach (array_unique($traitsOf($class)) as $trait) {
			if (str_contains((string) file_get_contents((string) (new ReflectionClass($trait))->getFileName()), '$this->getTranslator()')
				&& !method_exists($class, 'getTranslator')
			) {
				$missing[] = basename($file, '.php');
			}
		}
	}
	Assert::same([], array_values(array_unique($missing)));
});


test('traity formulářů sahají na EntityManager přes _em z BaseFormTrait, ne na $em projektu', function () {
	$offenders = [];
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../src/UI/Components/Forms')) as $file) {
		if ($file->isFile() && preg_match('/\$this->em->/', (string) file_get_contents($file->getPathname()))) {
			$offenders[] = $file->getFilename();
		}
	}
	Assert::same([], $offenders);
});


test('výchozí AuthPresenter má $entity, kterou plní traity bočního panelu', function () {
	Assert::true(property_exists(\ADT\FancyAdmin\UI\Presenters\Defaults\AuthPresenter::class, 'entity'));
});


function compileContainer(ContainerBuilder $builder): Container
{
	$builder->complete();
	$class = 'DefaultQueriesContainer' . md5(uniqid('', true));
	$generator = new PhpGenerator($builder);
	$classType = $generator->generate($class);
	eval($generator->toString($classType));
	return new $class;
}
