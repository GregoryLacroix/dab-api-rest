<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * « Renoncer au contrat ici » : déclarations de rétractation envoyées en ligne (articles L.221-21 et D.221-5 du Code de la consommation).
 */
final class Version20261220210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rétractation en ligne : table withdrawal_declaration';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE withdrawal_declaration (id INT AUTO_INCREMENT NOT NULL, reference VARCHAR(24) NOT NULL, order_id INT DEFAULT NULL, order_ref VARCHAR(40) NOT NULL, '
            .'first_name VARCHAR(80) NOT NULL, last_name VARCHAR(80) NOT NULL, email VARCHAR(180) NOT NULL, items VARCHAR(1000) DEFAULT NULL, message VARCHAR(1000) DEFAULT NULL, '
            .'lang VARCHAR(2) NOT NULL, submitted_at DATETIME NOT NULL, ack_sent_at DATETIME DEFAULT NULL, status VARCHAR(10) NOT NULL, handled_at DATETIME DEFAULT NULL, '
            .'UNIQUE INDEX UNIQ_901A8A17AEA34913 (reference), INDEX IDX_901A8A178D9F6D38 (order_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE withdrawal_declaration ADD CONSTRAINT FK_901A8A178D9F6D38 FOREIGN KEY (order_id) REFERENCES shop_order (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE withdrawal_declaration');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
