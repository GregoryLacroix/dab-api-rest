<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Galet du mois : une pièce mise en avant chaque mois, programmable à l'avance.
 */
final class Version20261220220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Galet du mois : table monthly_pebble';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE monthly_pebble (id INT AUTO_INCREMENT NOT NULL, month VARCHAR(7) NOT NULL, product_id INT NOT NULL, title VARCHAR(120) DEFAULT NULL, '
            .'title_en VARCHAR(120) DEFAULT NULL, story VARCHAR(2000) DEFAULT NULL, story_en VARCHAR(2000) DEFAULT NULL, '
            .'UNIQUE INDEX UNIQ_267E562E8EB61006 (month), INDEX IDX_267E562E4584665A (product_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE monthly_pebble ADD CONSTRAINT FK_267E562E4584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE monthly_pebble');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
