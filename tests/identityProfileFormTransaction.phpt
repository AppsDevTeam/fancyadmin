<?php

declare(strict_types=1);

use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\Entities\Profile;
use ADT\FancyAdmin\Model\Mailer\Mailer;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestAdminActionAudit;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\UI\Components\Forms\IdentityProfileFormTrait;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\SchemaTool;
use Nette\Application\UI\Presenter;
use Nette\Application\UI\Template;
use Nette\Forms\Container;
use Tester\Assert;

/**
 * Uložení identity ve formuláři je s tokenem a jobem e-mailu na nastavení hesla jedna transakce.
 *
 * Když zařazení e-mailu do fronty spadne, nesmí zůstat uložený uživatel bez odkazu na heslo -
 * e-mail už po uložení opravit nejde (SEC-003). Fronta zapisuje job tím samým spojením.
 *
 * FANCYADMIN_TEST_PGSQL=pdo-pgsql://... pusti test proti PostgreSQL.
 */

require __DIR__ . '/bootstrap.php';


#[ORM\Entity]
#[ORM\Table(name: 'tx_user')]
class TxUser
{
	#[ORM\Id, ORM\Column, ORM\GeneratedValue]
	public ?int $id = null;

	public function __construct(
		#[ORM\Column(unique: true)]
		public string $email,
	) {
	}
}

#[ORM\Entity]
#[ORM\Table(name: 'tx_token')]
class TxToken
{
	#[ORM\Id, ORM\Column, ORM\GeneratedValue]
	public ?int $id = null;

	public function __construct(
		#[ORM\Column]
		public string $email,
	) {
	}
}

#[ORM\Entity]
#[ORM\Table(name: 'tx_job')]
class TxJob
{
	#[ORM\Id, ORM\Column, ORM\GeneratedValue]
	public ?int $id = null;

	#[ORM\Column]
	public string $callbackName = '';
}


/** Jako MailerTrait: token přes ORM a job e-mailu do fronty na stejném spojení, ve vlastní transakci. */
final class QueueMailer implements Mailer
{
	public int $passwordRecoveryMails = 0;

	public function __construct(private readonly EntityManager $em, private readonly bool $queueFails = false)
	{
	}

	public function sendAccountCreationEmail(Identity $identity, bool $checkLimit = true): void
	{
	}

	public function sendPasswordRecoveryMail(Identity $identity, int $tokenLifetime, bool $checkLimit = true): void
	{
		$this->em->beginTransaction();
		try {
			$this->em->persist(new TxToken((string) $identity->getEmail()));
			$this->em->flush();

			// spadlý INSERT jobu, jako výpadek fronty
			$this->em->getConnection()->insert('tx_job', ['callbackName' => $this->queueFails ? null : 'sendEmail']);
			$this->passwordRecoveryMails++;

			$this->em->commit();
		} catch (Throwable $e) {
			$this->em->rollback();
			throw $e;
		}
	}

	public function sendNoAccessMail(Identity $identity): void
	{
	}

	public function setLinkReferenceUrl(?string $url): void
	{
	}

	public function sendTwoFactorCodeMail(Identity $identity, int $tokenLifetimeMinutes, bool $checkLimit = true): void
	{
	}

	public function sendAccountLockedMail(Identity $identity, int $tokenLifetime, bool $checkLimit = true): void
	{
	}
}


final class TxFlashPresenter extends Presenter
{
	/** @var list<string> */
	public array $successMessages = [];

	/** @var list<string> */
	public array $errorMessages = [];

	public function flashMessageSuccess(string $message, ?int $autoCloseDuration = null, array $parameters = []): stdClass
	{
		$this->successMessages[] = $message;

		return new stdClass();
	}

	public function flashMessageError(string $message, ?int $autoCloseDuration = null, array $parameters = []): stdClass
	{
		$this->errorMessages[] = $message;

		return new stdClass();
	}
}


final class TxFormHost
{
	use IdentityProfileFormTrait;

	public readonly TxFlashPresenter $presenter;

	public function __construct(EntityManager $em, Mailer $mailer)
	{
		$this->_em = $em;
		$this->_mailer = $mailer;
		$this->_fancyAdmin = FancyAdminFactory::create();
		$this->_adminActionAudit = TestAdminActionAudit::create(enabled: false);
		$this->presenter = new TxFlashPresenter();
	}

	public function getTemplate(): Template
	{
		throw new LogicException('Nepouziva se.');
	}

	public function getPresenter(): ?Presenter
	{
		return $this->presenter;
	}

	protected function addProfileFields(ADT\Forms\Form|Container $form, ?Profile $profile, array $roles): void
	{
	}

	protected function addIdentityFields(ADT\Forms\Form|Container $form, ?Identity $identity, array $roles): void
	{
	}

	public function isAllowedToEdit(?Identity $identity): bool
	{
		return true;
	}
}


function txEntityManager(): EntityManager
{
	$dsn = getenv('FANCYADMIN_TEST_PGSQL');
	$config = new Configuration();
	$config->setMetadataDriverImpl(new AttributeDriver([]));
	$config->setProxyDir(sys_get_temp_dir());
	$config->setProxyNamespace('ADT\FancyAdmin\Tests\Proxies');
	$config->enableNativeLazyObjects(true);
	$params = $dsn ? new DsnParser()->parse($dsn) : ['driver' => 'pdo_sqlite', 'memory' => true];

	$em = new EntityManager(new Doctrine\ORM\EntityManager(DriverManager::getConnection($params, $config), $config));
	$schemaTool = new SchemaTool($em);
	$metadata = array_map($em->getClassMetadata(...), [TxUser::class, TxToken::class, TxJob::class]);
	$schemaTool->dropSchema($metadata);
	$schemaTool->createSchema($metadata);

	return $em;
}

/** @return array{users: int, tokens: int, jobs: int} */
function txCounts(EntityManager $em): array
{
	$count = fn(string $table): int => (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . $table);

	return ['users' => $count('tx_user'), 'tokens' => $count('tx_token'), 'jobs' => $count('tx_job')];
}


test('spadle zarazeni e-mailu do fronty vrati i ulozeni uzivatele', function () {
	$em = txEntityManager();
	$host = new TxFormHost($em, new QueueMailer($em, queueFails: true));
	$em->persist(new TxUser('jan@example.com'));

	Assert::exception(
		fn() => $host->processUserForm(new TestIdentity()->setId(42)->setEmail('jan@example.com')),
		NotNullConstraintViolationException::class,
	);

	Assert::same(['users' => 0, 'tokens' => 0, 'jobs' => 0], txCounts($em));
	Assert::false($em->getConnection()->isTransactionActive());
	Assert::same([], $host->presenter->successMessages);
});


test('uspesne ulozeni commitne uzivatele, token i job e-mailu', function () {
	$em = txEntityManager();
	$mailer = new QueueMailer($em);
	$host = new TxFormHost($em, $mailer);
	$em->persist(new TxUser('jan@example.com'));

	$host->processUserForm(new TestIdentity()->setId(42)->setEmail('jan@example.com'));

	Assert::same(['users' => 1, 'tokens' => 1, 'jobs' => 1], txCounts($em));
	Assert::false($em->getConnection()->isTransactionActive());
	Assert::same(1, $mailer->passwordRecoveryMails);
	Assert::same(['fcadmin.forms.user.messages.passwordMailSent'], $host->presenter->successMessages);
});


test('duplicitni udaje skonci chybou formulare, ne vyjimkou, a nic neulozi', function () {
	$em = txEntityManager();
	$em->getConnection()->insert('tx_user', ['email' => 'jan@example.com']);
	$mailer = new QueueMailer($em);
	$host = new TxFormHost($em, $mailer);
	$em->persist(new TxUser('jan@example.com'));

	$host->processUserForm(new TestIdentity()->setId(42)->setEmail('jan@example.com'));

	Assert::same(['fcadmin.forms.user.errors.credentialsConstrain'], $host->presenter->errorMessages);
	Assert::same([], $host->presenter->successMessages);
	Assert::same(0, $mailer->passwordRecoveryMails);
	Assert::same(['users' => 1, 'tokens' => 0, 'jobs' => 0], txCounts($em));
	Assert::false($em->getConnection()->isTransactionActive());
});


test('identita s heslem se ulozi bez e-mailu', function () {
	$em = txEntityManager();
	$mailer = new QueueMailer($em, queueFails: true);
	$host = new TxFormHost($em, $mailer);
	$em->persist(new TxUser('jan@example.com'));

	$host->processUserForm(new TestIdentity()->setId(42)->setEmail('jan@example.com')->setRawPassword('hash'));

	Assert::same(['users' => 1, 'tokens' => 0, 'jobs' => 0], txCounts($em));
	Assert::false($em->getConnection()->isTransactionActive());
	Assert::same([], $host->presenter->successMessages);
});
