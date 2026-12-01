-- À exécuter UNE FOIS (phpMyAdmin ou mysql). Aucune clé étrangère.
-- Favoris des comptes clients.
CREATE TABLE favorite (
  id INT AUTO_INCREMENT NOT NULL,
  user_id INT NOT NULL,
  product_id INT NOT NULL,
  created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
  UNIQUE INDEX uniq_favorite (user_id, product_id),
  PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
