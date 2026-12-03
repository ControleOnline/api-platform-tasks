<?php

declare(strict_types=1);

namespace DoctrineMigrations\Tasks;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Delivery ticks of messages sent to the customer (app-community#1783): the id of the message in the
 * channel (WhatsApp wamid) and its delivery status (sent, delivered, read, failed) from Meta's webhook.
 */
final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add task_interations.external_id and delivery_status';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `task_interations` ADD `external_id` VARCHAR(191) NULL DEFAULT NULL, ADD `delivery_status` VARCHAR(20) NULL DEFAULT NULL');
        $this->addSql('CREATE INDEX `idx_task_interations_external_id` ON `task_interations` (`external_id`)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX `idx_task_interations_external_id` ON `task_interations`');
        $this->addSql('ALTER TABLE `task_interations` DROP `external_id`, DROP `delivery_status`');
    }
}
