<?php

declare(strict_types=1);

use ADT\DoctrineAuthenticator\StorageEntity;
use ADT\FancyAdmin\UI\Components\Grids\Session\SessionGridTrait;
use Tester\Assert;

/**
 * Prihlasena zarizeni: radek se neuvadi poradovym id relace, uzivatel by z nej videl pocet prihlaseni celeho systemu.
 */

require __DIR__ . '/bootstrap.php';


final class SessionGridKeys
{
	use SessionGridTrait;

	public static function key(StorageEntity $session): string
	{
		return self::getSessionKey($session);
	}
}

function storedSession(string $createdAt, string $userAgent, string $validUntil = '+1 day'): StorageEntity
{
	$session = new ReflectionClass(StorageEntity::class)->newInstanceWithoutConstructor();
	foreach (['id' => 4242, 'createdAt' => new DateTimeImmutable($createdAt), 'validUntil' => new DateTimeImmutable($validUntil), 'userAgent' => $userAgent] as $name => $value) {
		new ReflectionProperty(StorageEntity::class, $name)->setValue($session, $value);
	}

	return $session;
}


test('klic radku neobsahuje id a neméní se používáním relace', function () {
	$key = SessionGridKeys::key(storedSession('2026-12-26 10:00:00', 'Chrome'));

	Assert::match('~^[0-9a-f]{16}$~', $key);
	Assert::same($key, SessionGridKeys::key(storedSession('2026-12-26 10:00:00', 'Chrome', '+14 days')));
	Assert::notSame($key, SessionGridKeys::key(storedSession('2026-12-26 10:00:01', 'Chrome')));
	Assert::notSame($key, SessionGridKeys::key(storedSession('2026-12-26 10:00:00', 'Firefox')));
});
