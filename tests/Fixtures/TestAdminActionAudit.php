<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Tests\Fixtures;

use ADT\FancyAdmin\Model\Audit\AdminActionAudit;
use ADT\FancyAdmin\Model\Audit\AuditActor;
use ADT\FancyAdmin\Model\Audit\AuditLogger;
use ADT\FancyAdmin\Model\Entities\Identity;
use Nette\Http\Request;
use Nette\Http\UrlScript;

final class TestAdminActionAudit
{
	/**
	 * @param bool $withAuditEntity FALSE = projekt bez entity AuditLog, zápis by v něm spadl
	 */
	public static function create(bool $enabled = true, ?Identity $admin = null, bool $withAuditEntity = true): AdminActionAudit
	{
		$em = new TestEntityManager($withAuditEntity ? [TestAuditLog::class] : []);
		if ($withAuditEntity) {
			$metadata = $em->getClassMetadata(TestAuditLog::class);
			$metadata->setPrimaryTable(['name' => 'audit_log']);
			foreach (['action', 'outcome', 'createdAt', 'correlationId', 'createdById', 'createdByLabel', 'createdBy', 'sourceIp', 'userAgent', 'payload'] as $field) {
				$metadata->mapField(['fieldName' => $field, 'type' => 'string', 'columnName' => $field]);
			}
		}

		$request = new Request(new UrlScript('https://admin.example.com/identities'), remoteAddress: '10.0.0.1');

		return new AdminActionAudit(
			$enabled,
			new AuditLogger($em),
			new AuditActor(new TestSecurityUser(isLoggedIn: $admin !== null, identity: $admin), $request),
		);
	}

	/**
	 * Zápisy do audit_log - jdou vlastním spojením, aby přežily rollback, hledají se proto v něm.
	 *
	 * @return list<array{table: string, data: array, types: array}>
	 */
	public static function inserts(callable $action): array
	{
		TestConnection::$created = [];
		$action();

		return array_merge(...array_map(fn(TestConnection $c) => $c->inserts, TestConnection::$created));
	}
}
