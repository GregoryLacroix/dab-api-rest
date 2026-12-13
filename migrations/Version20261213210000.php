<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Remboursements partiels : historique des remboursements d'une commande (colonne JSON shop_order.refunds).
 */
final class Version20261213210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remboursements partiels : colonne shop_order.refunds (JSON)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shop_order ADD refunds JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shop_order DROP refunds');
    }

    public function isTransactional(): bool
    {
        return false; // MariaDB : une modification de table ne peut pas être annulée par une transaction
    }
}
