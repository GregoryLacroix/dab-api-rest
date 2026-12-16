<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Agenda des marchés, foires et salons.
 */
final class Version20261216210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Agenda : table market_event';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE market_event (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(120) NOT NULL, name_en VARCHAR(120) DEFAULT NULL, '
            .'starts_on DATE NOT NULL, ends_on DATE DEFAULT NULL, hours VARCHAR(120) DEFAULT NULL, place_name VARCHAR(120) NOT NULL, '
            .'address VARCHAR(255) NOT NULL, description LONGTEXT DEFAULT NULL, description_en LONGTEXT DEFAULT NULL, image VARCHAR(500) DEFAULT NULL, '
            .'url VARCHAR(500) DEFAULT NULL, published TINYINT(1) NOT NULL, created_at DATETIME NOT NULL, '
            .'INDEX idx_market_event_starts (starts_on), PRIMARY KEY (id)) '
            .'DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE market_event');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
