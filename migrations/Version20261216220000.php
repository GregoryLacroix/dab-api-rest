<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Modes de livraison : mode choisi au panier et point relais Mondial Relay.
 */
final class Version20261216220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Commandes : colonnes shipping_method et relay_point';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shop_order ADD shipping_method VARCHAR(20) DEFAULT NULL, ADD relay_point JSON DEFAULT NULL');
        // Commandes déjà passées avec des frais de port calculés : livrées à domicile
        $this->addSql("UPDATE shop_order SET shipping_method = 'colissimo' WHERE shipping_country IS NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shop_order DROP shipping_method, DROP relay_point');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
