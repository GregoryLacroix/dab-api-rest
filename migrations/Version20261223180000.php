<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tableau de production : étape de fabrication d'une commande (shop_order.production_stage).
 */
final class Version20261223180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tableau de production : colonne shop_order.production_stage';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shop_order ADD production_stage VARCHAR(20) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shop_order DROP production_stage');
    }
}
