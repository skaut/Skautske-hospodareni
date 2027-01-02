<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store Vikunja task links for technical error reports';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE technical_error_report ADD vikunja_task_id INT UNSIGNED DEFAULT NULL, ADD vikunja_task_identifier VARCHAR(255) DEFAULT NULL, ADD vikunja_task_url VARCHAR(2048) DEFAULT NULL, ADD vikunja_task_created_at DATETIME DEFAULT NULL, ADD vikunja_sync_error LONGTEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE technical_error_report_reply ADD vikunja_comment_url VARCHAR(2048) DEFAULT NULL, ADD vikunja_comment_error LONGTEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE technical_error_report DROP vikunja_task_id, DROP vikunja_task_identifier, DROP vikunja_task_url, DROP vikunja_task_created_at, DROP vikunja_sync_error');
        $this->addSql('ALTER TABLE technical_error_report_reply DROP vikunja_comment_url, DROP vikunja_comment_error');
    }
}
