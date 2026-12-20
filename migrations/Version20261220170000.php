<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * « Vos galets chez vous » : réponse de l'artiste sous une photo de client.
 */
final class Version20261220170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Photos de clients : réponse de l’artiste (reply, replied_at)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE customer_photo ADD reply VARCHAR(500) DEFAULT NULL, ADD replied_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE customer_photo DROP reply, DROP replied_at');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
