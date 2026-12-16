<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Journal d'activité du back-office.
 */
final class Version20261216200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Journal d’activité du back-office : table activity_log';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE activity_log (id INT AUTO_INCREMENT NOT NULL, created_at DATETIME NOT NULL, user_id INT DEFAULT NULL, '
            .'user_email VARCHAR(180) NOT NULL, action VARCHAR(60) NOT NULL, target VARCHAR(160) DEFAULT NULL, details JSON DEFAULT NULL, '
            .'ip VARCHAR(45) DEFAULT NULL, INDEX idx_activity_created (created_at), INDEX idx_activity_action (action), PRIMARY KEY (id)) '
            .'DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE activity_log');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
