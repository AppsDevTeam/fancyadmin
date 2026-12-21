<?php

declare(strict_types=1);

use ADT\DoctrineAuthenticator\OTP\OnetimeToken;
use ADT\DoctrineAuthenticator\OTP\OnetimeTokenService;
use ADT\FancyAdmin\Model\Mailer\MailerTrait;
use ADT\FancyAdmin\Tests\Fixtures\TestConnection;
use ADT\FancyAdmin\Tests\Fixtures\TestEntityManager;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use Nette\Application\UI\Component;
use Nette\Mail\Message;
use Tester\Assert;

/**
 * E-mail o založení účtu a obnova hesla: odkaz na nastavení hesla v portálu a vrácení transakce,
 * když odeslání selže - jinak by zůstala otevřená a s ní neuložený token.
 */

require __DIR__ . '/bootstrap.php';

class NewPasswordMailerHost
{
	use MailerTrait;

	/** @var list<array{template: string, data: array}> */
	public array $messages = [];

	public bool $failOnSend = false;

	/** @noinspection PhpMissingParentConstructorInspection */
	public function __construct(TestEntityManager $em)
	{
		$this->em = $em;
		$this->onetimeTokenService = new OnetimeTokenService($em);
	}

	public function createTemplateMessage(string $templateName, string $subject, array $data = [], ?string $locale = null, array $translateVariables = []): Message
	{
		$this->messages[] = ['template' => $templateName, 'data' => $data];

		return new Message();
	}

	public function send(Message $mail): void
	{
		if ($this->failOnSend) {
			throw new RuntimeException('SMTP nedostupné');
		}
	}

	public function link(string $destination, array $args = [], ?Component $component = null, ?string $mode = null): ?string
	{
		return $destination . '?' . http_build_query($args);
	}
}

function createIdentity(): TestIdentity
{
	$identity = new TestIdentity();
	$identity->setEmail('novak@example.com');

	return $identity;
}

/** @return list<OnetimeToken> */
function savedTokens(TestEntityManager $em): array
{
	return array_values(array_filter($em->persisted, fn(object $entity) => $entity instanceof OnetimeToken));
}

test('výchozí odkaz obou e-mailů vede na nastavení hesla v portálu', function () {
	$em = new TestEntityManager();
	$mailer = new NewPasswordMailerHost($em);

	$mailer->sendAccountCreationEmail(createIdentity(), checkLimit: false);
	$mailer->sendPasswordRecoveryMail(createIdentity(), 1, checkLimit: false);

	Assert::same(['accountCreation', 'passwordRecovery'], array_column($mailer->messages, 'template'));
	foreach ($mailer->messages as $message) {
		Assert::match(':Portal:Sign:newPassword?email=novak%40example.com&token=%a%', $message['data']['link']);
	}
	Assert::same([null, null], array_map(fn(OnetimeToken $token) => $token->getIdentifier(), savedTokens($em)));
});

test('e-mail o zamčeném účtu nese odkaz na nové heslo s platností v hodinách', function () {
	$em = new TestEntityManager();
	$mailer = new NewPasswordMailerHost($em);

	$mailer->sendAccountLockedMail(createIdentity(), OnetimeToken::PASSWORD_RECOVERY_VALID_FOR, checkLimit: false);

	Assert::same('accountLocked', $mailer->messages[0]['template']);
	Assert::match(':Portal:Sign:newPassword?email=novak%40example.com&token=%a%', $mailer->messages[0]['data']['link']);
	Assert::same(OnetimeToken::PASSWORD_RECOVERY_VALID_FOR, $mailer->messages[0]['data']['validHours']);

	$validFor = savedTokens($em)[0]->getValidUntil()->getTimestamp() - time();
	Assert::true(abs($validFor - OnetimeToken::PASSWORD_RECOVERY_VALID_FOR * 3600) < 60);
});

test('chyba při odeslání e-mailu o zamčeném účtu transakci vrátí', function () {
	$connection = new TestConnection();
	$mailer = new NewPasswordMailerHost(new TestEntityManager(connection: $connection));
	$mailer->failOnSend = true;

	Assert::exception(fn() => $mailer->sendAccountLockedMail(createIdentity(), 1, checkLimit: false), RuntimeException::class);
	Assert::same(['begin', 'rollBack'], $connection->transactions);
});

test('odkaz na založení účtu platí PASSWORD_CREATION_VALID_FOR hodin', function () {
	$em = new TestEntityManager();

	new NewPasswordMailerHost($em)->sendAccountCreationEmail(createIdentity(), checkLimit: false);

	$validFor = savedTokens($em)[0]->getValidUntil()->getTimestamp() - time();
	Assert::true(abs($validFor - OnetimeToken::PASSWORD_CREATION_VALID_FOR * 3600) < 60);
});

test('chyba při odeslání e-mailu o založení účtu transakci vrátí', function () {
	$connection = new TestConnection();
	$mailer = new NewPasswordMailerHost(new TestEntityManager(connection: $connection));
	$mailer->failOnSend = true;

	Assert::exception(fn() => $mailer->sendAccountCreationEmail(createIdentity(), checkLimit: false), RuntimeException::class);
	Assert::same(['begin', 'rollBack'], $connection->transactions);
});
