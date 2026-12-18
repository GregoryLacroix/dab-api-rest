<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Certificats d'authenticité des pièces vendues.
 */
final class Version20261218200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Certificats d’authenticité : table certificate';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE certificate (id INT AUTO_INCREMENT NOT NULL, code VARCHAR(12) NOT NULL, number VARCHAR(20) NOT NULL, order_ref VARCHAR(20) DEFAULT NULL, '
            .'product_id INT DEFAULT NULL, item_index INT NOT NULL, piece_name VARCHAR(160) NOT NULL, image VARCHAR(500) DEFAULT NULL, custom VARCHAR(200) DEFAULT NULL, '
            .'owner_name VARCHAR(60) NOT NULL, technique LONGTEXT DEFAULT NULL, story LONGTEXT DEFAULT NULL, revoked TINYINT(1) NOT NULL, issued_at DATETIME NOT NULL, '
            .'UNIQUE INDEX UNIQ_219CDA4A77153098 (code), UNIQUE INDEX UNIQ_219CDA4A96901F54 (number), INDEX idx_certificate_order (order_ref), PRIMARY KEY (id)) '
            .'DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE certificate');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
