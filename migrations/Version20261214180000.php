<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Retours : type de demande (rétractation ou article abîmé) et photos du dommage.
 */
final class Version20261214180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retours : colonnes return_request.kind et return_request.photos';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE return_request ADD kind VARCHAR(20) DEFAULT 'withdrawal' NOT NULL, ADD photos JSON DEFAULT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE return_request DROP kind, DROP photos');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
