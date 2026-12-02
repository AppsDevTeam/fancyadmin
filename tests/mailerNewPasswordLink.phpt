<?php

declare(strict_types=1);

use ADT\DoctrineAuthenticator\OTP\OnetimeToken;
use ADT\DoctrineAuthenticator\OTP\OnetimeTokenService;
use ADT\DoctrineAuthenticator\OTP\OnetimeTokenTypeEnum;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\FancyAdmin\Model\Mailer\MailerTrait;
use ADT\FancyAdmin\Tests\Fixtures\TestConnection;
use ADT\FancyAdmin\Tests\Fixtures\TestEntityManager;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use Nette\Application\UI\Component;
use Nette\Mail\Message;
use Tester\Assert;

/**
 * Odkaz na nastavení hesla v e-mailu o založení účtu i v obnově hesla.
 *
 * Projekt s vlastní stránkou nastavení hesla (mimo portál, s e-mailem v odkazu) přepíše jen
 * saveNewPasswordToken() a getNewPasswordLink() - oba e-maily je musí použít.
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


final class ProjectNewPasswordMailerHost extends NewPasswordMailerHost
{
	protected function saveNewPasswordToken(Identity $identity, DateTimeImmutable $validUntil, bool $checkLimit): string
	{
		return $this->onetimeTokenService->saveToken(OnetimeTokenTypeEnum::LOGIN, $validUntil, $identity, identifier: $identity->getEmail(), checkLimit: $checkLimit);
	}

	protected function getNewPasswordLink(Identity $identity, string $token): string
	{
		return $this->link('//:Admin:Sign:newPassword', ['email' => $identity->getEmail(), 'token' => $token]);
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


test('projekt přepíše token i odkaz pro oba e-maily', function () {
	$em = new TestEntityManager();
	$mailer = new ProjectNewPasswordMailerHost($em);

	$mailer->sendAccountCreationEmail(createIdentity(), checkLimit: false);
	$mailer->sendPasswordRecoveryMail(createIdentity(), 1, checkLimit: false);

	foreach ($mailer->messages as $message) {
		Assert::match('//:Admin:Sign:newPassword?email=novak%40example.com&token=%a%', $message['data']['link']);
	}
	Assert::same(['novak@example.com', 'novak@example.com'], array_map(fn(OnetimeToken $token) => $token->getIdentifier(), savedTokens($em)));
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
