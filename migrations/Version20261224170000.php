<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Défi ricochets du mois : meilleurs scores mensuels et gagnants.
 */
final class Version20261224170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Défi ricochets : tables ricochet_score et ricochet_winner';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE ricochet_score (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, month VARCHAR(7) NOT NULL, best SMALLINT NOT NULL, '
            .'best_at DATETIME DEFAULT NULL, day VARCHAR(10) NOT NULL, throws_today SMALLINT NOT NULL, throws_total INT NOT NULL, last_throw_at DATETIME DEFAULT NULL, '
            .'UNIQUE INDEX uniq_ricochet_user_month (user_id, month), INDEX idx_ricochet_month_best (month, best), '
            .'PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE ricochet_score ADD CONSTRAINT FK_9B18BED9A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('CREATE TABLE ricochet_winner (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, month VARCHAR(7) NOT NULL, month_rank SMALLINT NOT NULL, '
            .'score SMALLINT NOT NULL, promo_code VARCHAR(40) NOT NULL, awarded_at DATETIME NOT NULL, '
            .'INDEX IDX_EF3CEA95A76ED395 (user_id), UNIQUE INDEX uniq_ricochet_winner_month_rank (month, month_rank), '
            .'PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE ricochet_winner ADD CONSTRAINT FK_EF3CEA95A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE ricochet_winner');
        $this->addSql('DROP TABLE ricochet_score');
    }
}
