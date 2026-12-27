<?php

declare(strict_types=1);

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\BackgroundQueue\Entity\Enums\ModeEnum;
use ADT\FancyAdmin\DI\FancyAdminExtension;
use ADT\FancyAdmin\Model\Mailer\Mailer;
use ADT\FancyAdmin\Model\Mailer\MailerTrait;
use ADT\FancyAdmin\Model\Security\PasswordRecovery;
use Nette\DI\ContainerBuilder;
use Nette\DI\Definitions\Reference;
use Nette\Mail\Message;
use Nette\Mail\MimePart;
use Tester\Assert;

/**
 * E-maily přes frontu (README 32): MailerTrait::send() zprávu zařadí, processSend() ji odešle;
 * rozšíření registruje callbacky fronty, vlastní callback sendEmail projektu nechá být.
 */

require __DIR__ . '/bootstrap.php';

final class QueueMailerHost implements Mailer
{
	use MailerTrait;

	/** @noinspection PhpMissingParentConstructorInspection */
	public function __construct(\Nette\Mail\Mailer $transport)
	{
		$this->mailer = $transport;
		$this->from = 'noreply@example.com';
		$this->fromName = 'Projekt';
		$this->singleRecipient = null;
		$this->supportEmail = 'podpora@example.com';
	}
}

final class RecordingTransport implements \Nette\Mail\Mailer
{
	/** @var list<Message> */
	public array $sent = [];

	public function send(Message $mail): void
	{
		$this->sent[] = $mail;
	}
}

final class RecordingQueue extends BackgroundQueue
{
	/** @var list<array{string, ?array}> */
	public array $published = [];

	/** @noinspection PhpMissingParentConstructorInspection */
	public function __construct()
	{
	}

	public function publish(string $callbackName, ?array $parameters = null, ?string $serialGroup = null, ?string $identifier = null, ModeEnum $mode = ModeEnum::NORMAL, ?int $postponeBy = null, ?int $priority = null, ?int $coalesceThreshold = null): void
	{
		$this->published[] = [$callbackName, $parameters];
	}
}

function message(): Message
{
	return new Message()->addTo('jan@example.com')->setSubject('Obnova hesla');
}


test('mailer bez fronty (projekt s vlastním callbackem) odešle zprávu hned s From a Reply-To', function () {
	$transport = new RecordingTransport();
	new QueueMailerHost($transport)->send(message());

	Assert::count(1, $transport->sent);
	Assert::same(['noreply@example.com' => 'Projekt'], $transport->sent[0]->getFrom());
});


test('s frontou se zpráva zařadí a odešle až processSend', function () {
	$transport = new RecordingTransport();
	$queue = new RecordingQueue();
	$mailer = new QueueMailerHost($transport);
	$mailer->setBackgroundQueue($queue);

	$mail = message();
	$mailer->send($mail);
	Assert::same([[Mailer::QUEUE_CALLBACK, ['mail' => $mail]]], $queue->published);
	Assert::same([], $transport->sent);

	$mailer->processSend($mail);
	Assert::same([$mail], $transport->sent);
	Assert::same(['noreply@example.com' => 'Projekt'], $mail->getFrom());
});


/** @param array<string, mixed> $queueConfig */
function builderWith(array $queueConfig, bool $withQueue = true): ContainerBuilder
{
	$builder = new ContainerBuilder();
	$builder->addDefinition('mailer')->setType(QueueMailerHost::class)->setFactory(QueueMailerHost::class);
	if ($withQueue) {
		$builder->addDefinition('queue')->setType(BackgroundQueue::class)->setFactory(BackgroundQueue::class, ['config' => $queueConfig]);
	}
	return $builder;
}

function registerQueueCallbacks(ContainerBuilder $builder): void
{
	$extension = new FancyAdminExtension();
	$extension->setCompiler(new Nette\DI\Compiler(), 'fancyadmin');
	new ReflectionMethod($extension, 'registerQueueCallbacks')->invoke($extension, $builder);
}


test('rozšíření zaregistruje callback, povolené třídy a frontu maileru', function () {
	$builder = builderWith(['callbacks' => ['processExport' => ['callback' => 'x']], 'allowedParameterClasses' => ['App\Foo']]);
	registerQueueCallbacks($builder);

	$config = $builder->getDefinition('queue')->getFactory()->arguments['config'];
	Assert::equal([new Reference('mailer'), 'processSend'], $config['callbacks'][Mailer::QUEUE_CALLBACK]['callback']);
	Assert::true($config['callbacks'][Mailer::QUEUE_CALLBACK]['clearParametersOnFinish']);
	Assert::same(['App\Foo', Message::class, MimePart::class], $config['allowedParameterClasses']);
	Assert::same('setBackgroundQueue', $builder->getDefinition('mailer')->getSetup()[0]->getEntity()[1]);
});


test('vlastní callback sendEmail projektu zůstane a mailer frontu nedostane', function () {
	$builder = builderWith(['callbacks' => [Mailer::QUEUE_CALLBACK => ['callback' => 'project']]]);
	registerQueueCallbacks($builder);

	Assert::same(['callback' => 'project'], $builder->getDefinition('queue')->getFactory()->arguments['config']['callbacks'][Mailer::QUEUE_CALLBACK]);
	Assert::same([], $builder->getDefinition('mailer')->getSetup());
});


test('callback zapomenutého hesla dostane i projekt s vlastním sendEmail', function () {
	foreach ([[], ['callbacks' => [Mailer::QUEUE_CALLBACK => ['callback' => 'project']]]] as $queueConfig) {
		$builder = builderWith($queueConfig);
		registerQueueCallbacks($builder);

		$callback = $builder->getDefinition('queue')->getFactory()->arguments['config']['callbacks'][PasswordRecovery::QUEUE_CALLBACK];
		Assert::equal([new Reference('fancyadmin.passwordRecovery'), 'process'], $callback['callback']);
		Assert::true($callback['clearParametersOnFinish']);
	}
});


test('projekt bez fronty se nesestaví', function () {
	Assert::exception(fn() => registerQueueCallbacks(builderWith([], withQueue: false)), RuntimeException::class, '%a%adt/background-queue%a%');
});
