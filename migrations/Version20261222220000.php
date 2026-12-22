<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Notes privées du back-office : sur une commande (shop_order.admin_note) et sur un client (table customer_note).
 */
final class Version20261222220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Notes privées : colonne shop_order.admin_note, table customer_note';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shop_order ADD admin_note LONGTEXT DEFAULT NULL');
        $this->addSql('CREATE TABLE customer_note (id INT AUTO_INCREMENT NOT NULL, email VARCHAR(180) NOT NULL, note LONGTEXT NOT NULL, '
            .'updated_at DATETIME NOT NULL, UNIQUE INDEX uniq_customer_note_email (email), PRIMARY KEY (id)) '
            .'DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE customer_note');
        $this->addSql('ALTER TABLE shop_order DROP admin_note');
    }
}
