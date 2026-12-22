<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Security\TrustedDevice;
use ADT\FancyAdmin\Tests\Fixtures\TestHttpResponse;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Tester\Assert;

/**
 * Zapamatovane zarizeni pro brzdu prihlasovani (README 33).
 *
 * Prohlizec, ze ktereho se ucet uz heslem prihlasil, nese v cookie nahodne tajemstvi a knihovna
 * mu nepocita limit uctu - utocnik, ktery zna jen e-mail, tak majitele na jeho pocitaci nezamkne.
 * Do metadat prihlaseni jde jen hash: ta se ukladaji k session a do auth logu.
 */

require __DIR__ . '/bootstrap.php';


const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

/** @return array{TrustedDevice, TestHttpResponse} */
function createTrustedDevice(array $cookies = [], bool $enabled = true): array
{
	$request = new Request(new UrlScript('https://admin.example.com/sign/in'), cookies: $cookies);
	$response = new TestHttpResponse();

	return [new TrustedDevice($request, $response, $enabled, '-30 days'), $response];
}


test('vypnute zarizeni nic nepridava ani neuklada', function () {
	[$device, $response] = createTrustedDevice(['fancyadmin_device' => SECRET], enabled: false);

	Assert::same([], $device->getMetadata());
	$device->remember();
	Assert::same([], $response->cookies);
});


test('do metadat jde hash tajemstvi z cookie, ne tajemstvi samo', function () {
	[$device] = createTrustedDevice(['fancyadmin_device' => SECRET]);

	Assert::same([TrustedDevice::METADATA_KEY => hash('sha256', SECRET)], $device->getMetadata());
});


test('po prihlaseni se cookie obnovi se stejnou hodnotou a zivotnosti trustedPeriod', function () {
	[$device, $response] = createTrustedDevice(['fancyadmin_device' => SECRET]);
	$device->remember();

	$cookie = $response->getLastCookie();
	Assert::same('fancyadmin_device', $cookie['name']);
	Assert::same(SECRET, $cookie['value']);
	Assert::same('/', $cookie['path']);
	Assert::same('', $cookie['domain']);
	Assert::true($cookie['secure']);
	Assert::true($cookie['httpOnly']);
	Assert::same('Lax', $cookie['sameSite']);
	Assert::type(DateTimeInterface::class, $cookie['expire']);
	Assert::true(abs($cookie['expire']->getTimestamp() - strtotime('+30 days')) < 60);
});


test('bez cookie vznikne nove tajemstvi, ktere jde do metadat i do cookie', function () {
	[$device, $response] = createTrustedDevice();

	$metadata = $device->getMetadata();
	$device->remember();
	$secret = $response->getLastCookie()['value'];

	Assert::match('~^[0-9a-f]{64}$~', $secret);
	Assert::same([TrustedDevice::METADATA_KEY => hash('sha256', $secret)], $metadata);
});


test('podvrzena hodnota cookie se nahradi novym tajemstvim', function () {
	foreach (['', 'abc', str_repeat('g', 64), SECRET . "\n", strtoupper(SECRET)] as $forged) {
		[$device, $response] = createTrustedDevice(['fancyadmin_device' => $forged]);
		$device->remember();

		Assert::notSame($forged, $response->getLastCookie()['value']);
		Assert::match('~^[0-9a-f]{64}$~', $response->getLastCookie()['value']);
	}
});


test('resolver knihovny cte zarizeni z metadat', function () {
	Assert::same('abc', TrustedDevice::resolve([TrustedDevice::METADATA_KEY => 'abc']));
	Assert::null(TrustedDevice::resolve([]));
	Assert::null(TrustedDevice::resolve([TrustedDevice::METADATA_KEY => '']));
	Assert::null(TrustedDevice::resolve([TrustedDevice::METADATA_KEY => ['abc']]));
});
