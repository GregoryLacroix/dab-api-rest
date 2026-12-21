<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Galet message : message écrit et/ou vocal laissé par l'acheteur pour le destinataire (carte avec QR code dans le colis).
 */
final class Version20261221200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Galet message (table gift_message)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE gift_message (id INT AUTO_INCREMENT NOT NULL, token VARCHAR(32) NOT NULL, order_id INT NOT NULL, '
            .'from_name VARCHAR(60) NOT NULL, to_name VARCHAR(60) DEFAULT NULL, text LONGTEXT DEFAULT NULL, '
            .'audio_file VARCHAR(64) DEFAULT NULL, audio_mime VARCHAR(40) DEFAULT NULL, audio_seconds SMALLINT DEFAULT NULL, '
            .'created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, opened_at DATETIME DEFAULT NULL, '
            .'open_count INT DEFAULT 0 NOT NULL, thanks_count SMALLINT DEFAULT 0 NOT NULL, '
            .'UNIQUE INDEX UNIQ_DAE703D05F37A13B (token), UNIQUE INDEX UNIQ_DAE703D08D9F6D38 (order_id), '
            .'PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE gift_message ADD CONSTRAINT FK_DAE703D08D9F6D38 FOREIGN KEY (order_id) REFERENCES shop_order (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE gift_message');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
