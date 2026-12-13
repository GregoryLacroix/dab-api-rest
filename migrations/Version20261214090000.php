<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ateliers de peinture : sessions (workshop), liste d'attente (workshop_waitlist),
 * et rattachement d'une commande à une session + téléphone facultatif (shop_order).
 */
final class Version20261214090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ateliers : tables workshop et workshop_waitlist, colonnes shop_order.workshop_id et shop_order.phone';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE workshop (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(120) NOT NULL, description LONGTEXT NOT NULL, starts_at DATETIME NOT NULL, duration_minutes INT NOT NULL, place_name VARCHAR(120) NOT NULL, address VARCHAR(255) NOT NULL, capacity INT NOT NULL, booked INT DEFAULT 0 NOT NULL, price_cents INT NOT NULL, child_price_cents INT DEFAULT NULL, child_note VARCHAR(160) DEFAULT NULL, published TINYINT(1) NOT NULL, cancelled_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, INDEX IDX_9B6F02C455A0507C (starts_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE workshop_waitlist (id INT AUTO_INCREMENT NOT NULL, workshop_id INT NOT NULL, name VARCHAR(120) NOT NULL, email VARCHAR(180) NOT NULL, seats INT NOT NULL, lang VARCHAR(2) NOT NULL, created_at DATETIME NOT NULL, notified_at DATETIME DEFAULT NULL, UNIQUE INDEX UNIQ_2BC2F5FD1FDCE57CE7927C74 (workshop_id, email), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE workshop_waitlist ADD CONSTRAINT FK_2BC2F5FD1FDCE57C FOREIGN KEY (workshop_id) REFERENCES workshop (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE shop_order ADD phone VARCHAR(30) DEFAULT NULL, ADD workshop_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE shop_order ADD CONSTRAINT FK_323FC9CA1FDCE57C FOREIGN KEY (workshop_id) REFERENCES workshop (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_323FC9CA1FDCE57C ON shop_order (workshop_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shop_order DROP FOREIGN KEY FK_323FC9CA1FDCE57C');
        $this->addSql('DROP INDEX IDX_323FC9CA1FDCE57C ON shop_order');
        $this->addSql('ALTER TABLE shop_order DROP phone, DROP workshop_id');
        $this->addSql('ALTER TABLE workshop_waitlist DROP FOREIGN KEY FK_2BC2F5FD1FDCE57C');
        $this->addSql('DROP TABLE workshop_waitlist');
        $this->addSql('DROP TABLE workshop');
    }

    public function isTransactional(): bool
    {
        return false; // MariaDB : les créations et modifications de tables ne peuvent pas être annulées par une transaction
    }
}
