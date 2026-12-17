<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * « Vos galets chez vous » : photos envoyées par les clients.
 */
final class Version20261217190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Photos de clients : table customer_photo';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE customer_photo (id INT AUTO_INCREMENT NOT NULL, user_id INT DEFAULT NULL, product_id INT DEFAULT NULL, '
            .'display_name VARCHAR(60) NOT NULL, caption VARCHAR(300) DEFAULT NULL, image VARCHAR(500) NOT NULL, file VARCHAR(120) NOT NULL, '
            ."status VARCHAR(10) NOT NULL, lang VARCHAR(2) DEFAULT 'fr' NOT NULL, created_at DATETIME NOT NULL, moderated_at DATETIME DEFAULT NULL, "
            .'INDEX IDX_DA82F123A76ED395 (user_id), INDEX IDX_DA82F1234584665A (product_id), INDEX idx_customer_photo_status (status, created_at), '
            .'PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE customer_photo ADD CONSTRAINT FK_DA82F123A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE customer_photo ADD CONSTRAINT FK_DA82F1234584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE customer_photo');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
