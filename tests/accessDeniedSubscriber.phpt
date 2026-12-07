<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Audit\AccessDeniedSubscriber;
use ADT\FancyAdmin\Model\Audit\AuditActor;
use ADT\FancyAdmin\Model\Audit\AuditLogger;
use ADT\FancyAdmin\Tests\Fixtures\TestAuditLog;
use ADT\FancyAdmin\Tests\Fixtures\TestConnection;
use ADT\FancyAdmin\Tests\Fixtures\TestEntityManager;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use Nette\Application\Application;
use Nette\Application\BadRequestException;
use Nette\Application\ForbiddenRequestException;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


function createSubscriber(bool $enabled = true): AccessDeniedSubscriber
{
	$em = new TestEntityManager([TestAuditLog::class]);
	$metadata = $em->getClassMetadata(TestAuditLog::class);
	$metadata->setPrimaryTable(['name' => 'audit_log']);
	foreach (['action', 'outcome', 'createdAt', 'correlationId', 'createdById', 'createdByLabel', 'createdBy', 'sourceIp', 'userAgent', 'payload'] as $field) {
		$metadata->mapField(['fieldName' => $field, 'type' => 'string', 'columnName' => $field]);
	}

	$request = new Request(new UrlScript('https://admin.example.com/devices?id=5'));

	return new AccessDeniedSubscriber(
		$enabled,
		new AuditLogger($em),
		new AuditActor(new TestSecurityUser(isLoggedIn: false), $request),
		$request,
	);
}

/** Zamítnutí se zapisuje vlastním spojením, aby přežilo rollback - hledá se v něm. */
function detachedInserts(callable $action): array
{
	TestConnection::$created = [];
	$action();

	return array_merge(...array_map(fn(TestConnection $c) => $c->inserts, TestConnection::$created));
}

$application = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();


test('403 z ACL i z neplatneho CSRF tokenu signalu se zapise jako zamitnuty pristup', function () use ($application) {
	foreach ([new ForbiddenRequestException('ACL'), new BadRequestException('Neplatny CSRF token.', 403)] as $e) {
		$inserts = detachedInserts(fn() => createSubscriber()->onError($application, $e));

		Assert::count(1, $inserts);
		Assert::same('access', $inserts[0]['data']['action']);
		Assert::same('failure', $inserts[0]['data']['outcome']);
		Assert::same(['url' => 'https://admin.example.com/devices?id=5', 'reason' => $e->getMessage()], $inserts[0]['data']['payload']);
	}
});


test('404 a interni chyby audit nezaplavi', function () use ($application) {
	foreach ([new BadRequestException('nenalezeno'), new RuntimeException('boom')] as $e) {
		Assert::same([], detachedInserts(fn() => createSubscriber()->onError($application, $e)));
	}
});


test('vypnuty audit nezapisuje nic', function () use ($application) {
	Assert::same([], detachedInserts(fn() => createSubscriber(enabled: false)->onError($application, new ForbiddenRequestException())));
	Assert::same([], detachedInserts(fn() => createSubscriber(enabled: false)->denied('cizi objekt')));
});


test('projekt hlasi zamitnuti maskovane jako 404 sam, s vlastnimi udaji', function () {
	$inserts = detachedInserts(fn() => createSubscriber()->denied('cizi objekt', ['objectId' => '42']));

	Assert::same(['url' => 'https://admin.example.com/devices?id=5', 'reason' => 'cizi objekt', 'objectId' => '42'], $inserts[0]['data']['payload']);
});
