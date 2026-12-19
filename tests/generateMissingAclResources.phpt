<?php

declare(strict_types=1);

use ADT\FancyAdmin\Console\Command;
use ADT\FancyAdmin\Console\CreateIdentityCommand;
use ADT\FancyAdmin\Console\GenerateMissingAclResourcesCommand;
use ADT\FancyAdmin\Model\Entities\Enums\AclResourceNameEnum;
use Symfony\Component\Console\Attribute\AsCommand;
use Tester\Assert;

/**
 * Prikaz, ktery dogeneruje chybejici ACL zdroje.
 *
 * Nazev zdroje se odvozuje z namespace presenteru - to je ta cast, ktera se muze rozejit
 * s tim, co ocekava menu (NavbarMenu::resolveAclResources) nebo presenter.
 */

require __DIR__ . '/bootstrap.php';


function resolveResourceName(string $class): ?string
{
	$command = new ReflectionClass(GenerateMissingAclResourcesCommand::class)->newInstanceWithoutConstructor();

	return new ReflectionMethod($command, 'resolveResourceName')->invoke($command, $class);
}

function findEnumResources(array $classes): array
{
	$command = new ReflectionClass(GenerateMissingAclResourcesCommand::class)->newInstanceWithoutConstructor();

	return new ReflectionMethod($command, 'findEnumResources')->invoke($command, $classes);
}


test('nazev zdroje se sklada z modulu a presenteru', function () {
	Assert::same(
		'portalBackoffice.accounts',
		resolveResourceName('App\UI\Portal\Backoffice\Presenters\Accounts\AccountsPresenter'),
	);
	Assert::same(
		'portalCustomer.orders',
		resolveResourceName('App\UI\Portal\Customer\Presenters\Orders\OrdersPresenter'),
	);
});


test('modul muze byt jednoslovny i vicedilny', function () {
	Assert::same('portal.home', resolveResourceName('App\UI\Portal\Presenters\Home\HomePresenter'));
	Assert::same(
		'portalBackofficeSprava.devices',
		resolveResourceName('App\UI\Portal\Backoffice\Sprava\Presenters\Devices\DevicesPresenter'),
	);
});


test('presenter mimo podslozku se preskoci', function () {
	// Typicky BasePresenter - vlastni obrazovku nema, takze ani zdroj nepotrebuje.
	Assert::null(resolveResourceName('App\UI\Portal\Backoffice\Presenters\BasePresenter'));
});


test('trida bez segmentu Presenters se preskoci', function () {
	Assert::null(resolveResourceName('App\Model\Entities\Identity'));
	Assert::null(resolveResourceName('Identity'));
});


test('modul zacina za segmentem UI, ne za pevnym prefixem App', function () {
	// Driv se modul bral od tretiho segmentu, takze projekt mimo `App\UI\` dostal spatne
	// nazvy zdroju. Kotvou je adresarova konvence Nette `UI`, vendor prefix nehraje roli.
	Assert::same(
		'portalBackoffice.accounts',
		resolveResourceName('Acme\Admin\UI\Portal\Backoffice\Presenters\Accounts\AccountsPresenter'),
	);
});


test('trida bez segmentu UI nebo bez modulu se preskoci', function () {
	// Driv tu vznikal nesmyslny `home.home`.
	Assert::null(resolveResourceName('App\Presenters\Home\HomePresenter'));

	// Mezi UI a Presenters neni zadny modul.
	Assert::null(resolveResourceName('App\UI\Presenters\Home\HomePresenter'));
});


test('bere se posledni segment Presenters', function () {
	// Kdyby se nekdo jmenoval Presenters i v modulu, rozhoduje ten blize k presenteru.
	Assert::same(
		'portalPresentersBackoffice.accounts',
		resolveResourceName('App\UI\Portal\Presenters\Backoffice\Presenters\Accounts\AccountsPresenter'),
	);
});


test('zdroje se sbiraji z retezcovych enumu implementujicich Resource', function () {
	$resources = findEnumResources([AclResourceNameEnum::class]);

	Assert::same(array_map(fn($case) => $case->value, AclResourceNameEnum::cases()), $resources);
});


test('jine tridy a enumy se preskoci', function () {
	Assert::same([], findEnumResources([
		ADT\FancyAdmin\Model\Entities\Enums\AclRoleTypeEnum::class,
		ADT\FancyAdmin\Model\Entities\Enums\ConfigurationTypeEnum::class,
		ADT\FancyAdmin\Model\FancyAdmin::class,
		'NeexistujiciTrida',
	]));
});


test('prikazy maji nazev a popis pro konzoli', function () {
	$attribute = new ReflectionClass(GenerateMissingAclResourcesCommand::class)->getAttributes(AsCommand::class)[0]->newInstance();
	Assert::same('fancyadmin:generate-missing-acl-resources', $attribute->name);

	$attribute = new ReflectionClass(CreateIdentityCommand::class)->getAttributes(AsCommand::class)[0]->newInstance();
	Assert::same('fancyadmin:create-identity', $attribute->name);
});


test('oba prikazy bezi pod zamkem', function () {
	// Spolecny predek nastavi uloziste zamku a prikaz obali lock()/unlock().
	Assert::type(Command::class, new ReflectionClass(GenerateMissingAclResourcesCommand::class)->newInstanceWithoutConstructor());
	Assert::type(Command::class, new ReflectionClass(CreateIdentityCommand::class)->newInstanceWithoutConstructor());
	Assert::true(method_exists(Command::class, 'setLocksDir'));
});


function insertSql(Doctrine\DBAL\Platforms\AbstractPlatform $platform, string $resource): string
{
	$command = new ReflectionClass(GenerateMissingAclResourcesCommand::class)->newInstanceWithoutConstructor();

	return new ReflectionMethod($command, 'getInsertSql')->invoke($command, $platform, $resource);
}


test('vlozeni zdroje, ktery uz existuje, se preskoci syntaxi dane databaze', function () {
	Assert::same(
		"INSERT IGNORE INTO acl_resource (name, title) VALUES ('portal.home', 'portal.home')",
		insertSql(new Doctrine\DBAL\Platforms\MySQL80Platform(), 'portal.home'),
	);
	Assert::same(
		"INSERT INTO acl_resource (name, title) VALUES ('portal.home', 'portal.home') ON CONFLICT (name) DO NOTHING",
		insertSql(new Doctrine\DBAL\Platforms\PostgreSQLPlatform(), 'portal.home'),
	);
	Assert::same(
		"INSERT OR IGNORE INTO acl_resource (name, title) VALUES ('portal.home', 'portal.home')",
		insertSql(new Doctrine\DBAL\Platforms\SQLitePlatform(), 'portal.home'),
	);
	Assert::exception(
		fn() => insertSql(new Doctrine\DBAL\Platforms\OraclePlatform(), 'portal.home'),
		RuntimeException::class,
	);
});


test('vygenerovane SQL projde databazi a existujici zdroj preskoci', function () {
	// FANCYADMIN_TEST_PGSQL=pdo-pgsql://... overi i PostgreSQL
	$dsn = getenv('FANCYADMIN_TEST_PGSQL');
	$connection = Doctrine\DBAL\DriverManager::getConnection($dsn ? new Doctrine\DBAL\Tools\DsnParser()->parse($dsn) : ['driver' => 'pdo_sqlite', 'memory' => true]);
	$connection->executeStatement('DROP TABLE IF EXISTS acl_resource');
	$connection->executeStatement('CREATE TABLE acl_resource (name VARCHAR(255) NOT NULL UNIQUE, title VARCHAR(255) NOT NULL)');
	$connection->insert('acl_resource', ['name' => "o'reilly.home", 'title' => 'puvodni']);

	foreach (["o'reilly.home", 'portal\\home'] as $resource) {
		$sql = insertSql($connection->getDatabasePlatform(), $resource);
		// do migrace jde jako PHP literal
		Assert::same($sql, eval('return ' . var_export($sql, true) . ';'));
		$connection->executeStatement($sql);
	}

	Assert::same(
		[['name' => "o'reilly.home", 'title' => 'puvodni'], ['name' => 'portal\\home', 'title' => 'portal\\home']],
		$connection->fetchAllAssociative('SELECT name, title FROM acl_resource ORDER BY name'),
	);
	$connection->executeStatement('DROP TABLE acl_resource');
});
