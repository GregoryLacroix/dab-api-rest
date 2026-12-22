<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Vote du prochain motif : votes (poll), esquisses proposées (poll_option) et votes reçus (poll_vote).
 */
final class Version20261221230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Vote du prochain motif (tables poll, poll_option, poll_vote)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE poll (id INT AUTO_INCREMENT NOT NULL, product_id INT DEFAULT NULL, title VARCHAR(120) NOT NULL, title_en VARCHAR(120) DEFAULT NULL, '
            .'intro VARCHAR(400) DEFAULT NULL, intro_en VARCHAR(400) DEFAULT NULL, starts_at DATETIME NOT NULL, ends_at DATETIME NOT NULL, '
            .'notified_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, INDEX IDX_84BCFA454584665A (product_id), '
            .'PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE poll_option (id INT AUTO_INCREMENT NOT NULL, poll_id INT NOT NULL, label VARCHAR(80) NOT NULL, label_en VARCHAR(80) DEFAULT NULL, '
            .'image VARCHAR(500) NOT NULL, position SMALLINT DEFAULT 0 NOT NULL, votes INT DEFAULT 0 NOT NULL, INDEX IDX_B68343EB3C947C0F (poll_id), '
            .'PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE poll_vote (id INT AUTO_INCREMENT NOT NULL, poll_id INT NOT NULL, option_id INT NOT NULL, user_id INT DEFAULT NULL, '
            .'voter_key VARCHAR(64) NOT NULL, ip_hash VARCHAR(64) DEFAULT NULL, email VARCHAR(180) DEFAULT NULL, lang VARCHAR(2) DEFAULT \'fr\' NOT NULL, created_at DATETIME NOT NULL, '
            .'INDEX IDX_ED568EBEA7C41D6F (option_id), INDEX IDX_ED568EBEA76ED395 (user_id), INDEX idx_poll_ip (poll_id, ip_hash), '
            .'UNIQUE INDEX uniq_poll_voter (poll_id, voter_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE poll ADD CONSTRAINT FK_84BCFA454584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE poll_option ADD CONSTRAINT FK_B68343EB3C947C0F FOREIGN KEY (poll_id) REFERENCES poll (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE poll_vote ADD CONSTRAINT FK_ED568EBE3C947C0F FOREIGN KEY (poll_id) REFERENCES poll (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE poll_vote ADD CONSTRAINT FK_ED568EBEA7C41D6F FOREIGN KEY (option_id) REFERENCES poll_option (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE poll_vote ADD CONSTRAINT FK_ED568EBEA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE poll_vote');
        $this->addSql('DROP TABLE poll_option');
        $this->addSql('DROP TABLE poll');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
