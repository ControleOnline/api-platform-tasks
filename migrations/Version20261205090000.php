<?php

declare(strict_types=1);

namespace DoctrineMigrations\Tasks;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * When the conversation was first handed to a person (AI handoff, employee takeover or /ai escalation).
 * The weekly AI review reads these tasks to suggest wiki articles and AI improvements (ControleOnline/app-community#1818).
 */
final class Version20261205090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'tasks.human_handoff_at: first time the conversation went to a human analyst (app-community#1818)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `tasks` ADD COLUMN `human_handoff_at` DATETIME NULL DEFAULT NULL');
        $this->addSql('CREATE INDEX `idx_tasks_human_handoff_at` ON `tasks` (`human_handoff_at`)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX `idx_tasks_human_handoff_at` ON `tasks`');
        $this->addSql('ALTER TABLE `tasks` DROP COLUMN `human_handoff_at`');
    }
}
