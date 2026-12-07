<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Nastavení jednorázových kódů a odkazů (OnetimeTokenSettings) - zneplatnění ostatních tokenů příjemce výchozí vypnuté.
 */
final class Version20261207190000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add onetimeTokens configuration entry';
	}

	public function up(Schema $schema): void
	{
		$this->addSql("INSERT INTO configuration (`key`, name, `type`, `value`, updated_at)
			SELECT 'onetimeTokens', 'Jednorázové kódy a odkazy', 'json', '{\"invalidateOtherTokens\":false}', NOW()
			FROM DUAL
			WHERE NOT EXISTS (SELECT 1 FROM configuration WHERE `key` = 'onetimeTokens')");
	}

	public function down(Schema $schema): void
	{
		$this->addSql("DELETE FROM configuration WHERE `key` = 'onetimeTokens'");
	}
}
