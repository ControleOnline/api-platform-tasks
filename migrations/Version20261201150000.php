<?php

declare(strict_types=1);

namespace DoctrineMigrations\Tasks;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Requests born without context (app-community#1764) use task_type "triage" until the customer
 * picks one in the menu. Without the enum value MySQL stored '' and every reply opened a new request.
 */
final class Version20261201150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add tasks.task_type enum value triage';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE `tasks` MODIFY COLUMN `task_type` ENUM('support','relationship','ia','triage') CHARACTER SET utf8 NOT NULL DEFAULT 'support'");
        // Requests already created by the menu with the lost value.
        $this->addSql("UPDATE `tasks` t JOIN `status` s ON s.id = t.task_status_id SET t.task_type = 'triage' WHERE t.task_type = '' AND s.context = 'triage'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE `tasks` SET `task_type` = 'support' WHERE `task_type` = 'triage'");
        $this->addSql("ALTER TABLE `tasks` MODIFY COLUMN `task_type` ENUM('support','relationship','ia') CHARACTER SET utf8 NOT NULL DEFAULT 'support'");
    }
}
