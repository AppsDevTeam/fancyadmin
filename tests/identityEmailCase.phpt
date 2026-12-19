<?php

declare(strict_types=1);

use ADT\DoctrineComponents\QueryObject\QueryObject;
use ADT\FancyAdmin\Model\Queries\IdentityQueryTrait;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\SchemaTool;
use Tester\Assert;

/**
 * Prihlaseni a hledani identity podle e-mailu nebo loginu ignoruje velikost pismen.
 *
 * MySQL s kolaci *_ci to dela sam, PostgreSQL (a SQLite, nad kterym test bezi) `=` velikost
 * pismen rozlisuje - "Jan.Novak@Example.com" by se pak neprihlasil jako "jan.novak@example.com"
 * a kontrola "uzivatel uz existuje" by pustila druhy ucet se stejnym e-mailem.
 *
 * FANCYADMIN_TEST_PGSQL=pdo-pgsql://... pusti test proti PostgreSQL.
 */

require __DIR__ . '/bootstrap.php';


#[ORM\Entity]
#[ORM\Table(name: 'case_identity')]
class CaseIdentity
{
	#[ORM\Id, ORM\Column, ORM\GeneratedValue]
	public ?int $id = null;

	#[ORM\Column(nullable: true)]
	public ?string $email = null;

	#[ORM\Column(nullable: true)]
	public ?string $username = null;

	#[ORM\Column(nullable: true)]
	public ?string $phoneNumber = null;
}

/** @extends QueryObject<CaseIdentity> */
final class CaseIdentityQuery extends QueryObject
{
	use IdentityQueryTrait;

	public function getEntityClass(): string
	{
		return CaseIdentity::class;
	}

	protected function setDefaultOrder(): void
	{
		$this->orderBy('id');
	}
}


function entityManager(array $params): EntityManager
{
	$config = new Configuration();
	$config->setMetadataDriverImpl(new AttributeDriver([]));
	$config->setProxyDir(sys_get_temp_dir());
	$config->setProxyNamespace('ADT\FancyAdmin\Tests\Proxies');
	$config->enableNativeLazyObjects(true);

	return new EntityManager(DriverManager::getConnection($params, $config), $config);
}

function database(): EntityManager
{
	$dsn = getenv('FANCYADMIN_TEST_PGSQL');
	$em = entityManager($dsn ? new DsnParser()->parse($dsn) : ['driver' => 'pdo_sqlite', 'memory' => true]);
	$schemaTool = new SchemaTool($em);
	$metadata = [$em->getClassMetadata(CaseIdentity::class)];
	$schemaTool->dropSchema($metadata);
	$schemaTool->createSchema($metadata);

	// e-maily ulozene pred normalizaci v setEmail()
	foreach ([['Jan.Novak@Example.com', 'Jan', '+420777000001'], ['eva@example.com', 'eva', '+420777000002']] as [$email, $username, $phone]) {
		$em->getConnection()->insert('case_identity', ['email' => $email, 'username' => $username, 'phoneNumber' => $phone]);
	}

	return $em;
}

/** @return list<string> */
function emails(CaseIdentityQuery $query): array
{
	return array_map(fn(CaseIdentity $identity) => $identity->email, $query->fetch());
}


test('setEmail() ulozi e-mail oriznuty a malymi pismeny', function () {
	$identity = new TestIdentity();

	Assert::same('jan.novak@example.com', $identity->setEmail(" Jan.Novak@Example.COM\n")->getEmail());
	Assert::same('žofie@example.com', $identity->setEmail('ŽOFIE@example.com')->getEmail());
	Assert::null($identity->setEmail(null)->getEmail());
});


test('byEmail() a byUsername() najdou identitu bez ohledu na velikost pismen', function () {
	$em = database();

	Assert::same(['Jan.Novak@Example.com'], emails(new CaseIdentityQuery($em)->byEmail('jan.novak@example.com')));
	Assert::same(['Jan.Novak@Example.com'], emails(new CaseIdentityQuery($em)->byEmail(' JAN.NOVAK@EXAMPLE.COM ')));
	Assert::same(['eva@example.com'], emails(new CaseIdentityQuery($em)->byEmail('Eva@Example.com')));
	Assert::same(['Jan.Novak@Example.com'], emails(new CaseIdentityQuery($em)->byUsername('jan')));
	Assert::same([], emails(new CaseIdentityQuery($em)->byEmail('jan.novak@example.co')));
});


test('byEmailNot() a byEmailOrPhoneNumber() ignoruji velikost pismen', function () {
	$em = database();

	Assert::same(['eva@example.com'], emails(new CaseIdentityQuery($em)->byEmailNot('JAN.novak@example.com')));
	Assert::same(['Jan.Novak@Example.com'], emails(new CaseIdentityQuery($em)->byEmailOrPhoneNumber('jan.NOVAK@example.com')));
	Assert::same(['Jan.Novak@Example.com', 'eva@example.com'], emails(new CaseIdentityQuery($em)->byEmailOrPhoneNumber('EVA@example.com', '+420777000001')));
});


test('na MySQL zustane holé porovnani, kolace *_ci velikost pismen ignoruje a index zustane', function () {
	$em = entityManager(['driver' => 'pdo_mysql', 'serverVersion' => '8.4']);
	$dql = new CaseIdentityQuery($em)->byEmail('Jan@Example.com')->byUsername('Jan')->createQueryBuilder()->getDQL();

	Assert::contains('e.email = :by_email', $dql);
	Assert::contains('e.username = :by_username', $dql);
	Assert::notContains('LOWER(', $dql);
});
