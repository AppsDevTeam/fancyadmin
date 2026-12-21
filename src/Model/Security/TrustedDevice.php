<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Security;

use DateTimeImmutable;
use Nette\Http\IRequest;
use Nette\Http\IResponse;

/**
 * Zapamatované zařízení pro brzdu přihlašování (fancyadmin: loginProtection: trustedDevice, README 33).
 *
 * Bez něj by útočník, který zná e-mail, vyčerpal limit pokusů účtu přes všechny adresy a zamkl
 * majitele i na jeho vlastním počítači. Prohlížeč, ze kterého se účet už heslem přihlásil, nese
 * náhodné tajemství v cookie a doctrine-authenticator mu limit účtu nepočítá.
 *
 * Do metadat přihlášení jde jen hash tajemství: knihovna metadata ukládá k session a do auth logu,
 * a hodnota z cookie by z nich šla použít k obejití brzdy.
 */
final class TrustedDevice
{
	public const string METADATA_KEY = 'trustedDevice';

	private const string COOKIE_NAME = 'fancyadmin_device';

	private const string COOKIE_PATH = '/';

	/** Host-only cookie - prázdná doména, jinak by Nette sáhlo po sdíleném http.cookieDomain (viz ReturnPath) */
	private const string COOKIE_DOMAIN = '';

	private ?string $secret = null;

	public function __construct(
		private readonly IRequest $httpRequest,
		private readonly IResponse $httpResponse,
		private readonly bool $enabled = false,
		/** Stejná doba, po kterou si doctrine-authenticator zařízení pamatuje (trustedPeriod) */
		private readonly string $period = '-30 days',
	) {
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	/**
	 * Metadata pro authenticate() a getLoginThrottleStatus(). Bez cookie se tajemství vyrobí hned,
	 * aby úspěšné přihlášení zapsalo do knihovny totéž zařízení, které pak remember() uloží do cookie.
	 */
	public function getMetadata(): array
	{
		if (!$this->enabled) {
			return [];
		}

		return [self::METADATA_KEY => hash('sha256', $this->getSecret())];
	}

	/**
	 * Po ověření hesla. Cookie se posílá znovu i se starou hodnotou - knihovna při každém
	 * přihlášení obnoví svou značku a cookie nesmí vypršet dřív než ona.
	 */
	public function remember(): void
	{
		if (!$this->enabled) {
			return;
		}

		$now = new DateTimeImmutable();
		// Délka období v sekundách - DateInterval z diff() by se přičítal po měsících a cookie by žila déle
		$lifetime = $now->getTimestamp() - $now->modify($this->period)->getTimestamp();

		$this->httpResponse->setCookie(
			self::COOKIE_NAME,
			$this->getSecret(),
			$now->modify('+' . $lifetime . ' seconds'),
			self::COOKIE_PATH,
			self::COOKIE_DOMAIN,
			secure: true,
			httpOnly: true,
			sameSite: IResponse::SameSiteLax,
		);
	}

	/** Resolver pro DoctrineAuthenticator::setTrustedDeviceResolver() */
	public static function resolve(array $metadata): ?string
	{
		$device = $metadata[self::METADATA_KEY] ?? null;

		return is_string($device) && $device !== '' ? $device : null;
	}

	private function getSecret(): string
	{
		if ($this->secret === null) {
			$cookie = $this->httpRequest->getCookie(self::COOKIE_NAME);

			// Hodnotu z cookie ovládá klient - co nevypadá jako naše tajemství, se nahradí novým
			$this->secret = is_string($cookie) && preg_match('~^[0-9a-f]{64}$~D', $cookie)
				? $cookie
				: bin2hex(random_bytes(32));
		}

		return $this->secret;
	}
}
