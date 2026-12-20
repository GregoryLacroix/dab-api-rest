<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Rappel des dates importantes : dates notées par les clients (anniversaires, fêtes…), rappel par e-mail chaque année.
 */
final class Version20261219230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rappel des dates importantes : table date_reminder';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE date_reminder (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, label VARCHAR(60) NOT NULL, day SMALLINT NOT NULL, month SMALLINT NOT NULL, '
            .'days_before SMALLINT NOT NULL, lang VARCHAR(2) NOT NULL, last_sent_year INT DEFAULT NULL, created_at DATETIME NOT NULL, '
            .'INDEX IDX_830226E6A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE date_reminder ADD CONSTRAINT FK_830226E6A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE date_reminder');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
