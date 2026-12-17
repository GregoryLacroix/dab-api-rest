<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Parrainage : codes promo liés à un client (parrain) et bon d'achat offert pour la commande du filleul.
 */
final class Version20261217200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Parrainage : promo_code.referrer_id, shop_order.referral_reward';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE promo_code ADD referrer_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE promo_code ADD CONSTRAINT FK_3D8C939E798C22DB FOREIGN KEY (referrer_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX IDX_3D8C939E798C22DB ON promo_code (referrer_id)');
        $this->addSql('ALTER TABLE shop_order ADD referral_reward VARCHAR(20) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE promo_code DROP FOREIGN KEY FK_3D8C939E798C22DB');
        $this->addSql('DROP INDEX IDX_3D8C939E798C22DB ON promo_code');
        $this->addSql('ALTER TABLE promo_code DROP referrer_id');
        $this->addSql('ALTER TABLE shop_order DROP referral_reward');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
