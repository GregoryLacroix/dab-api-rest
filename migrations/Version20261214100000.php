<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Remise en ordre de la base de production :
 * - 6 tables créées autrefois en MyISAM passent en InnoDB (transactions et clés étrangères réellement appliquées) ;
 * - les clés étrangères manquantes sont ajoutées, après avoir retiré les lignes qui pointent vers un compte supprimé ;
 * - les colonnes de date perdent l'ancien commentaire de type (aucun changement de données).
 */
final class Version20261214100000 extends AbstractMigration
{
    private const MYISAM_TABLES = ['api_token', 'app_setting', 'contact_message', 'oauth_identity', 'quote_request', 'shop_order'];

    public function getDescription(): string
    {
        return 'Tables MyISAM -> InnoDB, clés étrangères manquantes, colonnes de date alignées';
    }

    public function up(Schema $schema): void
    {
        foreach (self::MYISAM_TABLES as $table) {
            $this->addSql("ALTER TABLE $table ENGINE = InnoDB");
        }

        // Lignes orphelines (compte ou session supprimés pendant que la table était en MyISAM) : sinon la clé étrangère est refusée
        $this->addSql('DELETE FROM api_token WHERE user_id NOT IN (SELECT id FROM app_user)');
        $this->addSql('DELETE FROM oauth_identity WHERE user_id NOT IN (SELECT id FROM app_user)');
        $this->addSql('UPDATE shop_order SET user_id = NULL WHERE user_id IS NOT NULL AND user_id NOT IN (SELECT id FROM app_user)');
        $this->addSql('UPDATE shop_order SET workshop_id = NULL WHERE workshop_id IS NOT NULL AND workshop_id NOT IN (SELECT id FROM workshop)');

        $this->addSql('ALTER TABLE api_token ADD CONSTRAINT FK_7BA2F5EBA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_identity ADD CONSTRAINT FK_4AE96AD8A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE shop_order ADD CONSTRAINT FK_323FC9CAA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE shop_order ADD CONSTRAINT FK_323FC9CA1FDCE57C FOREIGN KEY (workshop_id) REFERENCES workshop (id) ON DELETE SET NULL');

        $this->addSql('ALTER TABLE newsletter_campaign CHANGE created_at created_at DATETIME NOT NULL, CHANGE finished_at finished_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE subscriber CHANGE created_at created_at DATETIME NOT NULL, CHANGE confirmed_at confirmed_at DATETIME DEFAULT NULL, CHANGE confirm_sent_at confirm_sent_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE favorite CHANGE created_at created_at DATETIME NOT NULL');
        $this->addSql('ALTER TABLE shop_order CHANGE reminder_sent_at reminder_sent_at DATETIME DEFAULT NULL, CHANGE review_request_sent_at review_request_sent_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shop_order DROP FOREIGN KEY FK_323FC9CA1FDCE57C');
        $this->addSql('ALTER TABLE shop_order DROP FOREIGN KEY FK_323FC9CAA76ED395');
        $this->addSql('ALTER TABLE oauth_identity DROP FOREIGN KEY FK_4AE96AD8A76ED395');
        $this->addSql('ALTER TABLE api_token DROP FOREIGN KEY FK_7BA2F5EBA76ED395');
        // (les tables restent en InnoDB : revenir à MyISAM n'aurait aucun intérêt)
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
