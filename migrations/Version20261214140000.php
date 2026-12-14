<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Droit de rétractation : demandes de retour (return_request) et date de livraison des commandes (shop_order.delivered_at).
 */
final class Version20261214140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rétractation : table return_request, colonne shop_order.delivered_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE return_request (id INT AUTO_INCREMENT NOT NULL, order_id INT NOT NULL, items JSON NOT NULL, reason LONGTEXT DEFAULT NULL, status VARCHAR(20) NOT NULL, note LONGTEXT DEFAULT NULL, refund_id INT DEFAULT NULL, created_at DATETIME NOT NULL, decided_at DATETIME DEFAULT NULL, INDEX IDX_2DBF9D408D9F6D38 (order_id), INDEX IDX_2DBF9D407B00651C (status), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE return_request ADD CONSTRAINT FK_2DBF9D408D9F6D38 FOREIGN KEY (order_id) REFERENCES shop_order (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE shop_order ADD delivered_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE return_request DROP FOREIGN KEY FK_2DBF9D408D9F6D38');
        $this->addSql('DROP TABLE return_request');
        $this->addSql('ALTER TABLE shop_order DROP delivered_at');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
