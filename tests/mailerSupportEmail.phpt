<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Mailer\Mailer;
use ADT\FancyAdmin\Model\Mailer\MailerTrait;
use Latte\Engine;
use Latte\Essential\TranslatorExtension;
use Nette\Localization\Translator;
use Nette\Mail\Message;
use Tester\Assert;

/**
 * supportEmail v MailerTrait: Reply-To systémových e-mailů (processSend) a adresa podpory v patičce
 * (templates/@layout.latte). Prázdný supportEmail (adt-dent ho bere z nevyplněného e-mailu kliniky) nesmí
 * odeslání shodit - addReplyTo('') vyhodí Nette\Utils\AssertionException.
 */

require __DIR__ . '/bootstrap.php';

final class SupportEmailMailerHost implements Mailer
{
	use MailerTrait;

	/** @noinspection PhpMissingParentConstructorInspection */
	public function __construct(\Nette\Mail\Mailer $transport, string $supportEmail)
	{
		$this->mailer = $transport;
		$this->from = 'noreply@example.com';
		$this->fromName = 'Projekt';
		$this->singleRecipient = null;
		$this->supportEmail = $supportEmail;
	}
}

final class SupportEmailTransport implements \Nette\Mail\Mailer
{
	/** @var list<Message> */
	public array $sent = [];

	public function send(Message $mail): void
	{
		$this->sent[] = $mail;
	}
}

final class SupportEmailTranslator implements Translator
{
	public function translate(string|Stringable $message, mixed ...$parameters): string
	{
		return '[' . $message . ']';
	}
}

function supportEmailMessage(): Message
{
	return new Message()->addTo('jan@example.com')->setSubject('Obnova hesla');
}

function renderMailLayout(string $supportEmail): string
{
	$file = tempnam(sys_get_temp_dir(), 'mailLayout') . '.latte';
	$layout = __DIR__ . '/../src/Model/Mailer/templates/@layout.latte';
	file_put_contents($file, '{layout ' . var_export($layout, true) . '}{block content}Obsah e-mailu{/block}');

	$latte = new Engine();
	$latte->setTempDirectory(null);
	$latte->addExtension(new TranslatorExtension(new SupportEmailTranslator()));

	try {
		return $latte->renderToString($file, [
			'backgroundColor' => '#fff',
			'logoFileName' => '/logo.png',
			'subject' => 'Obnova hesla',
			'title' => 'Projekt',
			'supportEmail' => $supportEmail,
			'web' => 'example.com',
		]);
	} finally {
		unlink($file);
	}
}


test('vyplněný supportEmail jde do Reply-To', function () {
	$transport = new SupportEmailTransport();
	new SupportEmailMailerHost($transport, 'podpora@example.com')->processSend(supportEmailMessage());

	Assert::count(1, $transport->sent);
	Assert::same(['noreply@example.com' => 'Projekt'], $transport->sent[0]->getFrom());
	Assert::same(['podpora@example.com' => 'Projekt'], $transport->sent[0]->getHeader('Reply-To'));
});


test('prázdný supportEmail: zpráva odejde s From a bez Reply-To', function () {
	$transport = new SupportEmailTransport();
	new SupportEmailMailerHost($transport, '')->processSend(supportEmailMessage());

	Assert::count(1, $transport->sent);
	Assert::same(['noreply@example.com' => 'Projekt'], $transport->sent[0]->getFrom());
	Assert::null($transport->sent[0]->getHeader('Reply-To'));
});


test('zprávě s vlastním odesílatelem se From ani Reply-To nemění', function () {
	$transport = new SupportEmailTransport();
	$mail = supportEmailMessage()->setFrom('klinika@example.com', 'Klinika');
	new SupportEmailMailerHost($transport, 'podpora@example.com')->processSend($mail);

	Assert::same(['klinika@example.com' => 'Klinika'], $transport->sent[0]->getFrom());
	Assert::null($transport->sent[0]->getHeader('Reply-To'));
});


test('patička: vyplněný supportEmail jako odkaz mailto, prázdný bez odkazu', function () {
	Assert::contains('href="mailto:podpora@example.com"', renderMailLayout('podpora@example.com'));

	$html = renderMailLayout('');
	Assert::notContains('mailto:', $html);
	Assert::contains('<strong>Projekt</strong>', $html);
	Assert::contains('Obsah e-mailu', $html);
});
