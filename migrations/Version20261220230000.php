<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Galets voyageurs : « Où allez-vous le redéposer ? » (prochaine étape annoncée et sa position approximative).
 */
final class Version20261220230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Galets voyageurs : prochaine étape annoncée (next_place, next_lat, next_lng)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pebble_sighting ADD next_place VARCHAR(120) DEFAULT NULL, ADD next_lat DOUBLE PRECISION DEFAULT NULL, ADD next_lng DOUBLE PRECISION DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pebble_sighting DROP next_place, DROP next_lat, DROP next_lng');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
