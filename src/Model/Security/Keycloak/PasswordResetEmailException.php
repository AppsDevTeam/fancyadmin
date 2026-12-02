<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Security\Keycloak;

use Exception;

/**
 * Proč Keycloak e-mail pro nastavení hesla neodeslal - admin, který akci spustil, potřebuje
 * vědět, jestli jde o přístup aplikace do SSO, chybějícího uživatele, nebo nastavení realmu.
 */
class PasswordResetEmailException extends Exception
{
	public const string ADMIN_TOKEN = 'adminToken';
	public const string USER_NOT_FOUND = 'userNotFound';
	public const string REQUEST_FAILED = 'requestFailed';

	public function __construct(
		public readonly string $reason,
		public readonly string $instanceName,
		public readonly ?string $detail = null,
	) {
		parent::__construct("Keycloak ($instanceName): $reason" . ($detail !== null ? " - $detail" : ''));
	}
}
