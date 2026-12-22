<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Audit;

use ADT\FancyAdmin\Model\Entities\Identity;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Zásahy správce do cizí identity, které change_log nezachytí (PCI DSS 10.2.1.2), zapíná se configem
 * auditAdminActions. Přihlášení za jinou identitu i odeslání odkazu na heslo dávají správci
 * nebo komukoli s přístupem k e-mailu možnost jednat za cizí účet, přitom na identitě se nic nezmění.
 * Odblokování účtu správcem obnoví hádání hesla, které brzda přihlašování zastavila.
 * Změnu e-mailu superadminem change_log zachytí jen názvem vlastnosti - tady je i původní adresa.
 */
final readonly class AdminActionAudit
{
	public const string ACTION_IMPERSONATION = 'impersonation';
	public const string ACTION_PASSWORD_RESET = 'password_reset';
	public const string ACTION_ACCOUNT_UNLOCK = 'account_unlock';
	public const string ACTION_EMAIL_CHANGE = 'email_change';

	public const string METHOD_EMAIL_LINK = 'email_link';
	public const string METHOD_SSO = 'sso';

	public const string SOURCE_RESET_ACTION = 'reset_action';
	public const string SOURCE_IDENTITY_FORM = 'identity_form';

	public function __construct(
		private bool $enabled,
		private AuditLogger $auditLogger,
		private AuditActor $auditActor,
	) {
	}

	public function impersonation(Identity $target, DateTimeImmutable $linkExpiresAt): void
	{
		$this->log(self::ACTION_IMPERSONATION, AuditLogger::OUTCOME_SUCCESS, $target, [
			'linkExpiresAt' => $linkExpiresAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
		]);
	}

	public function passwordReset(Identity $target, string $method, string $source, ?string $failureReason = null): void
	{
		$this->log(
			self::ACTION_PASSWORD_RESET,
			$failureReason === null ? AuditLogger::OUTCOME_SUCCESS : AuditLogger::OUTCOME_FAILURE,
			$target,
			['method' => $method, 'source' => $source] + ($failureReason !== null ? ['reason' => $failureReason] : []),
		);
	}

	public function accountUnlock(Identity $target): void
	{
		$this->log(self::ACTION_ACCOUNT_UNLOCK, AuditLogger::OUTCOME_SUCCESS, $target, []);
	}

	public function emailChange(Identity $target, string $previousEmail): void
	{
		$this->log(self::ACTION_EMAIL_CHANGE, AuditLogger::OUTCOME_SUCCESS, $target, ['previousEmail' => $previousEmail]);
	}

	/**
	 * @param array<string, string|null> $payload
	 */
	private function log(string $action, string $outcome, Identity $target, array $payload): void
	{
		if (!$this->enabled) {
			return;
		}

		$this->auditLogger->log(
			action: $action,
			outcome: $outcome,
			createdAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
			correlationId: null,
			actor: $this->auditActor->create(),
			payload: [
				'targetId' => (string) $target->getId(),
				'targetLabel' => $target->getFullName() ?: $target->getEmail(),
				'targetEmail' => $target->getEmail(),
			] + $payload,
			// odkaz už odešel (e-mailem nebo do prohlížeče správce), záznam proto musí přežít
			// rollback transakce, ve které akce proběhla
			detached: true,
		);
	}
}
