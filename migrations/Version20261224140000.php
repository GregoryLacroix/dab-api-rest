<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Galet caché : trouvailles de la semaine (un gain par client et par semaine, rang unique par semaine).
 */
final class Version20261224140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Galet caché : table hidden_pebble_find';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE hidden_pebble_find (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, week_key VARCHAR(10) NOT NULL, '
            .'week_rank SMALLINT NOT NULL, page VARCHAR(30) NOT NULL, promo_code VARCHAR(40) NOT NULL, found_at DATETIME NOT NULL, '
            .'UNIQUE INDEX uniq_hidden_pebble_user_week (user_id, week_key), UNIQUE INDEX uniq_hidden_pebble_week_rank (week_key, week_rank), '
            .'PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE hidden_pebble_find ADD CONSTRAINT FK_7D55A1CCA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE hidden_pebble_find');
    }
}
