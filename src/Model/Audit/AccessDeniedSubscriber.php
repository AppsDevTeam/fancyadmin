<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Audit;

use DateTimeImmutable;
use DateTimeZone;
use Nette\Application\Application;
use Nette\Application\BadRequestException;
use Nette\Http\IRequest;
use Nette\Http\IResponse;
use Throwable;

/**
 * Zamítnutý přístup do audit_log (PCI DSS 10.2.1.4), zapíná se configem auditAccessDenied.
 *
 * Application::$onError (navěšuje extension) zachytí 403 z ACL presenterů i neplatný CSRF token
 * signálu - oba končí BadRequestException s kódem 403, ForbiddenRequestException to není vždy.
 * CSRF formulářů výjimku nehází, ten hlásí BaseFormTrait. Zamítnutí, které se navenek maskuje
 * jako 404 (cizí objekt, API), musí projekt ohlásit sám přes denied().
 */
final readonly class AccessDeniedSubscriber
{
	public const string ACTION = 'access';

	public function __construct(
		private bool $enabled,
		private AuditLogger $auditLogger,
		private AuditActor $auditActor,
		private IRequest $httpRequest,
	) {
	}

	public function onError(Application $application, Throwable $e): void
	{
		// 404 a interní chyby ne - boti a staré odkazy by audit zaplavili
		if (!$e instanceof BadRequestException || $e->getHttpCode() !== IResponse::S403_Forbidden) {
			return;
		}

		$this->denied($e->getMessage());
	}

	/**
	 * @param array<string, string> $payload
	 */
	public function denied(string $reason, array $payload = []): void
	{
		if (!$this->enabled) {
			return;
		}

		$this->auditLogger->log(
			action: self::ACTION,
			outcome: AuditLogger::OUTCOME_FAILURE,
			createdAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
			correlationId: null,
			actor: $this->auditActor->create(),
			payload: ['url' => (string) $this->httpRequest->getUrl(), 'reason' => $reason] + $payload,
			// zamítnutí může přijít uprostřed cizí transakce, která se vzápětí odroluje
			detached: true,
		);
	}
}
