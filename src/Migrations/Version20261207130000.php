<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add session_max_duration_minutes to acl_role';
    }

    public function up(Schema $schema): void
    {
        if ($schema->getTable('acl_role')->hasColumn('session_max_duration_minutes')) {
            return;
        }

        $this->addSql('ALTER TABLE acl_role ADD session_max_duration_minutes INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE acl_role DROP session_max_duration_minutes');
    }
}
