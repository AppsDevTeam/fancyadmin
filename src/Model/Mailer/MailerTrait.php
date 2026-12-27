<?php

namespace ADT\FancyAdmin\Model\Mailer;

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\DoctrineAuthenticator\OTP\OnetimeToken;
use ADT\DoctrineAuthenticator\OTP\OnetimeTokenService;
use ADT\DoctrineAuthenticator\OTP\OnetimeTokenTypeEnum;
use ADT\DoctrineComponents\EntityManager;
use ADT\FancyAdmin\Model\FancyAdmin;
use ADT\FancyAdmin\Model\Entities\Identity;
use ADT\SingleRecipient\SingleRecipient;
use Contributte\Translation\Exceptions\InvalidArgument;
use Contributte\Translation\Translator;
use DateMalformedStringException;
use DateTimeImmutable;
use Exception;
use Nette\Application\LinkGenerator;
use Nette\Application\UI\Component;
use Nette\Application\UI\InvalidLinkException;
use Nette\Application\UI\TemplateFactory;
use Nette\Bridges\ApplicationLatte\Template;
use Nette\Mail\Message;
use ReflectionClass;
use Throwable;
use TijsVerkoyen\CssToInlineStyles;

trait MailerTrait
{
	use SingleRecipient;

	public function __construct(
		protected readonly \Nette\Mail\Mailer $mailer,
		protected readonly string $from,
		protected readonly string $fromName,
		protected readonly ?string $singleRecipient,
		protected readonly string $supportEmail,
		protected readonly string $title,
		protected readonly string $web,
		protected readonly string $wwwDir,
		protected readonly TemplateFactory $templateFactory,
		protected readonly Translator $translator,
		protected readonly EntityManager $em,
		protected LinkGenerator $linkGenerator,
		protected readonly FancyAdmin $administration,
		protected readonly OnetimeTokenService $onetimeTokenService,
	) {
	}

	/** Fronta pro odesílání (FancyAdminExtension, když projekt má adt/background-queue), null = odesílá se hned */
	protected ?BackgroundQueue $backgroundQueue = null;

	public function setBackgroundQueue(?BackgroundQueue $backgroundQueue): void
	{
		$this->backgroundQueue = $backgroundQueue;
	}

	private ?LinkGenerator $requestLinkGenerator = null;

	public function setLinkReferenceUrl(?string $url): void
	{
		$this->requestLinkGenerator ??= $this->linkGenerator;
		$this->linkGenerator = $url !== null
			? $this->requestLinkGenerator->withReferenceUrl($url)
			: $this->requestLinkGenerator;
	}

	public function createMessage(): Message
	{
		return new Message();
	}

	/**
	 * @throws InvalidArgument
	 */
	public function createTemplateMessage(string $templateName, string $subject, array $data = [], ?string $locale = null, array $translateVariables = []): Message
	{
		if ($locale) {
			$originalLocale = $this->translator->getLocale();
			$this->translator->setLocale($locale);
		}

		$templateName .= '.latte';
		$dirname = dirname(new ReflectionClass($this)->getFileName()) . '/templates/';
		$templateFile = $dirname . $templateName;
		if (!file_exists($templateFile)) {
			$templateFile = __DIR__ . '/templates/' . $templateName;
		}

		$layoutName = '@layout.latte';
		$layoutFile = dirname(new ReflectionClass($this)->getFileName()) . '/templates/' . $layoutName;
		if (!file_exists($layoutFile)) {
			$layoutFile = __DIR__ . '/templates/' . $layoutName;
		}

		/** @var Template $template */
		$template = $this->templateFactory->createTemplate();
		$template->addFilter('translate', [$this->translator, 'translate'])
			->setFile($templateFile);

		$template->projectName = $this->administration->getProjectName();
		$template->fromName = $this->fromName;
		$template->logoFileName = $this->administration->getLogoBitmapPublicPath();
		$template->backgroundColor = $this->administration->getEmailBackgroundColor();
		$template->subject = $this->translator->translate($subject, $translateVariables);
		$template->layoutFile = $layoutFile;

		foreach ($data as $key => $value) {
			$template->$key = $value;
		}

		foreach (['supportEmail', 'title', 'web'] as $privateParam) {
			$template->$privateParam = $this->$privateParam;
		}

		$message = static::createMessage()
			->setSubject($this->translator->translate($subject, $translateVariables))
			->setHtmlBody(
				new CssToInlineStyles\CssToInlineStyles()->convert((string) $template),
				$this->wwwDir
			);

		if (isset($originalLocale)) {
			$this->translator->setLocale($originalLocale);
		}

		return $message;
	}

	/**
	 * @throws Exception
	 */
	public function send(Message $mail): void
	{
		if ($this->backgroundQueue) {
			$this->backgroundQueue->publish(Mailer::QUEUE_CALLBACK, ['mail' => $mail]);
			return;
		}

		$this->processSend($mail);
	}

	/**
	 * Odešle zprávu hned - callback fronty pro send().
	 *
	 * @throws Exception
	 */
	public function processSend(Message $mail): void
	{
		if (! $mail->getFrom() && $this->from) {
			$mail->setFrom($this->from, $this->fromName);
			// addReplyTo('') vyhodí AssertionException a zpráva neodejde
			if ($this->supportEmail !== '') {
				$mail->addReplyTo($this->supportEmail, $this->fromName);
			}
		}

		if (! empty($this->singleRecipient)) {
			$this->applySingleRecipient($mail, $this->singleRecipient);
		}

		$this->mailer->send($mail);
	}

	/**
	 * @throws InvalidArgument
	 * @throws DateMalformedStringException
	 * @throws Exception
	 */
	public function sendAccountCreationEmail(Identity $identity, bool $checkLimit = true): void
	{
		$this->em->beginTransaction();

		try {
			$token = $this->onetimeTokenService->saveToken(OnetimeTokenTypeEnum::LOGIN, new DateTimeImmutable('+' . OnetimeToken::PASSWORD_CREATION_VALID_FOR . ' hours'), $identity, checkLimit: $checkLimit);

			$message = $this->createTemplateMessage(
				'accountCreation',
				'Vytvoření účtu',
				[
					'link' => $this->link(':Portal:Sign:newPassword', ['email' => $identity->getEmail(), 'token' => $token]),
				]
			);
			$message->addTo($identity->getEmail());
			$this->send($message);

			$this->em->commit();
		} catch (Throwable $e) {
			$this->em->rollback();
			throw $e;
		}
	}

	/**
	 * @throws DateMalformedStringException
	 * @throws InvalidArgument
	 * @throws Exception
	 */
	public function sendPasswordRecoveryMail(Identity $identity, int $tokenLifetime, bool $checkLimit = true): void
	{
		$this->em->beginTransaction();

		try {
			$token = $this->onetimeTokenService->saveToken(OnetimeTokenTypeEnum::LOGIN, new DateTimeImmutable('+ ' . $tokenLifetime . ' hour'), $identity, checkLimit: $checkLimit);

			$message = $this->createTemplateMessage(
				'passwordRecovery',
				'Nové heslo',
				[
					'link' => $this->link(':Portal:Sign:newPassword', ['email' => $identity->getEmail(), 'token' => $token]),
					'validHours' => $tokenLifetime,
				]
			);
			$message->addTo($identity->getEmail());
			$this->send($message);

			$this->em->commit();
		} catch (Throwable $e) {
			$this->em->rollback();
			throw $e;
		}
	}

	/**
	 * @throws InvalidArgument
	 * @throws Exception
	 */
	public function sendNoAccessMail(Identity $identity): void
	{
		$message = $this->createTemplateMessage('noAccess', 'fcadmin.mailer.noAccess.subject');
		$message->addTo($identity->getEmail());
		$this->send($message);
	}

	/**
	 * Jednorázový kód pro druhý krok přihlášení při vynuceném 2FA (README 19.9).
	 *
	 * Token se ukládá s identifikátorem (e-mailem), takže ho findToken() s `identifier: null`
	 * nenajde a kód se nedá použít jako přihlašovací odkaz `?token=`.
	 *
	 * @throws DateMalformedStringException
	 * @throws InvalidArgument
	 * @throws Exception
	 */
	public function sendTwoFactorCodeMail(Identity $identity, int $tokenLifetimeMinutes, bool $checkLimit = true): void
	{
		$this->em->beginTransaction();

		try {
			$code = $this->onetimeTokenService->saveToken(
				OnetimeTokenTypeEnum::LOGIN,
				new DateTimeImmutable('+' . $tokenLifetimeMinutes . ' minutes'),
				$identity,
				identifier: $identity->getEmail(),
				length: 6,
				checkLimit: $checkLimit,
			);

			$message = $this->createTemplateMessage(
				'twoFactorCode',
				'Jednorázový přihlašovací kód',
				[
					'code' => $code,
					'validMinutes' => $tokenLifetimeMinutes,
				]
			);
			$message->addTo($identity->getEmail());
			$this->send($message);

			$this->em->commit();
		} catch (Throwable $e) {
			$this->em->rollback();
			throw $e;
		}
	}

	/**
	 * @throws DateMalformedStringException
	 * @throws InvalidArgument
	 * @throws Exception
	 */
	public function sendAccountLockedMail(Identity $identity, int $tokenLifetime, bool $checkLimit = true): void
	{
		$this->em->beginTransaction();

		try {
			$token = $this->onetimeTokenService->saveToken(OnetimeTokenTypeEnum::LOGIN, new DateTimeImmutable('+ ' . $tokenLifetime . ' hour'), $identity, checkLimit: $checkLimit);

			$message = $this->createTemplateMessage(
				'accountLocked',
				'fcadmin.mailer.accountLocked.subject',
				[
					'link' => $this->link(':Portal:Sign:newPassword', ['email' => $identity->getEmail(), 'token' => $token]),
					'validHours' => $tokenLifetime,
				]
			);
			$message->addTo($identity->getEmail());
			$this->send($message);

			$this->em->commit();
		} catch (Throwable $e) {
			$this->em->rollback();
			throw $e;
		}
	}

	/**
	 * @throws InvalidLinkException
	 */
	public function link(
		string $destination,
		array $args = [],
		?Component $component = null,
		?string $mode = null,
	): ?string
	{
		return $this->linkGenerator->link($destination, $args, $component, $mode);
	}
}
