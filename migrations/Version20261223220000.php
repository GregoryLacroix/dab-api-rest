<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Filtre par couleur : couleurs dominantes de la photo principale (product.colors).
 */
final class Version20261223220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Filtre par couleur : colonne product.colors';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product ADD colors JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product DROP colors');
    }
}
