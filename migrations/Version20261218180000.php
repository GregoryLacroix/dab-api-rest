<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Galets voyageurs : galets cachés avec un QR code, et découvertes de ceux qui les trouvent.
 */
final class Version20261218180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Galets voyageurs : tables travel_pebble et pebble_sighting';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE travel_pebble (id INT AUTO_INCREMENT NOT NULL, code VARCHAR(12) NOT NULL, name VARCHAR(80) NOT NULL, name_en VARCHAR(80) DEFAULT NULL, '
            .'story LONGTEXT DEFAULT NULL, story_en LONGTEXT DEFAULT NULL, image VARCHAR(500) DEFAULT NULL, start_place VARCHAR(120) NOT NULL, '
            .'start_lat DOUBLE PRECISION DEFAULT NULL, start_lng DOUBLE PRECISION DEFAULT NULL, released_at DATETIME DEFAULT NULL, published TINYINT(1) NOT NULL, '
            .'created_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_E7747FDB77153098 (code), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE pebble_sighting (id INT AUTO_INCREMENT NOT NULL, pebble_id INT NOT NULL, finder_name VARCHAR(40) NOT NULL, city VARCHAR(120) NOT NULL, '
            .'lat DOUBLE PRECISION DEFAULT NULL, lng DOUBLE PRECISION DEFAULT NULL, message VARCHAR(500) DEFAULT NULL, photo VARCHAR(500) DEFAULT NULL, '
            .'photo_file VARCHAR(120) DEFAULT NULL, photo_status VARCHAR(10) NOT NULL, hidden TINYINT(1) NOT NULL, created_at DATETIME NOT NULL, '
            .'INDEX IDX_B86D097C1E8E0B66 (pebble_id), INDEX idx_pebble_sighting_photo (photo_status), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE pebble_sighting ADD CONSTRAINT FK_B86D097C1E8E0B66 FOREIGN KEY (pebble_id) REFERENCES travel_pebble (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE pebble_sighting');
        $this->addSql('DROP TABLE travel_pebble');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
