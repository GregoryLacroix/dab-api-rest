<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Simulation de fresque : image composée par le client (photo du mur + motif), jointe à la demande de devis.
 */
final class Version20261221130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Devis : simulation de fresque (quote_request.simulation)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quote_request ADD simulation VARCHAR(500) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quote_request DROP simulation');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
