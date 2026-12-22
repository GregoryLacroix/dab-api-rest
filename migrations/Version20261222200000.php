<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Notifications du back-office : appareils abonnés (push_subscription).
 */
final class Version20261222200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Notifications du back-office (table push_subscription)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE push_subscription (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, endpoint LONGTEXT NOT NULL, '
            .'endpoint_hash VARCHAR(64) NOT NULL, p256dh VARCHAR(120) NOT NULL, auth VARCHAR(60) NOT NULL, topics JSON NOT NULL, '
            .'label VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL, last_sent_at DATETIME DEFAULT NULL, '
            .'INDEX IDX_562830F3A76ED395 (user_id), UNIQUE INDEX uniq_push_endpoint (endpoint_hash), PRIMARY KEY (id)) '
            .'DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE push_subscription ADD CONSTRAINT FK_562830F3A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE push_subscription DROP FOREIGN KEY FK_562830F3A76ED395');
        $this->addSql('DROP TABLE push_subscription');
    }
}
