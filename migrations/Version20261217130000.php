<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Blog de l'atelier.
 */
final class Version20261217130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Blog : table blog_post';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE blog_post (id INT AUTO_INCREMENT NOT NULL, slug VARCHAR(120) NOT NULL, title VARCHAR(160) NOT NULL, '
            .'title_en VARCHAR(160) DEFAULT NULL, excerpt VARCHAR(300) DEFAULT NULL, excerpt_en VARCHAR(300) DEFAULT NULL, body LONGTEXT NOT NULL, '
            .'body_en LONGTEXT DEFAULT NULL, cover VARCHAR(500) DEFAULT NULL, published TINYINT(1) NOT NULL, published_at DATETIME DEFAULT NULL, '
            .'created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_BA5AE01D989D9B62 (slug), INDEX idx_blog_post_published (published_at), '
            .'PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE blog_post');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
