<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Galet mystère : un produit peut être « mystère » (le client choisit un thème, le motif est une surprise).
 */
final class Version20261219220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Galet mystère : colonne product.mystery';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product ADD mystery TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product DROP mystery');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
