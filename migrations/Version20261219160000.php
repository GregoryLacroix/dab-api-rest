<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Carnet de suivi : journal de fabrication d'une commande ou d'un devis, étape par étape avec photos.
 */
final class Version20261219160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Carnet de suivi : tables progress_book et progress_entry';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE progress_book (id INT AUTO_INCREMENT NOT NULL, token VARCHAR(32) NOT NULL, order_id INT DEFAULT NULL, quote_id INT DEFAULT NULL, '
            .'title VARCHAR(120) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, '
            .'UNIQUE INDEX UNIQ_CB6C8CF85F37A13B (token), UNIQUE INDEX UNIQ_CB6C8CF88D9F6D38 (order_id), UNIQUE INDEX UNIQ_CB6C8CF8DB805178 (quote_id), '
            .'PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE progress_entry (id INT AUTO_INCREMENT NOT NULL, book_id INT NOT NULL, step VARCHAR(20) NOT NULL, message VARCHAR(1000) DEFAULT NULL, '
            .'image VARCHAR(500) DEFAULT NULL, file VARCHAR(120) DEFAULT NULL, created_at DATETIME NOT NULL, notified_at DATETIME DEFAULT NULL, '
            .'INDEX IDX_C9996E4B16A2B381 (book_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE progress_book ADD CONSTRAINT FK_CB6C8CF88D9F6D38 FOREIGN KEY (order_id) REFERENCES shop_order (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE progress_book ADD CONSTRAINT FK_CB6C8CF8DB805178 FOREIGN KEY (quote_id) REFERENCES quote_request (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE progress_entry ADD CONSTRAINT FK_C9996E4B16A2B381 FOREIGN KEY (book_id) REFERENCES progress_book (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE progress_entry');
        $this->addSql('DROP TABLE progress_book');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
