<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * « Ma collection » : badges de collectionneur obtenus par les clients (date, vu ou non, bon d'achat offert).
 */
final class Version20261221220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ma collection : badges des clients (table user_badge)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE user_badge (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, badge VARCHAR(30) NOT NULL, '
            .'earned_at DATETIME NOT NULL, seen_at DATETIME DEFAULT NULL, reward_code VARCHAR(24) DEFAULT NULL, '
            .'UNIQUE INDEX uniq_user_badge (user_id, badge), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE user_badge ADD CONSTRAINT FK_1C32B345A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE user_badge');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
