-- À exécuter UNE FOIS dans phpMyAdmin (base de l'API), onglet SQL. Aucune clé étrangère.
-- Newsletter : abonnés (double confirmation) et envois par lots.
CREATE TABLE subscriber (
  id INT AUTO_INCREMENT NOT NULL,
  email VARCHAR(180) NOT NULL,
  lang VARCHAR(2) NOT NULL,
  created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
  confirmed_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
  confirm_sent_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
  UNIQUE INDEX uniq_subscriber_email (email),
  PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;

CREATE TABLE newsletter_campaign (
  id INT AUTO_INCREMENT NOT NULL,
  subject VARCHAR(200) NOT NULL,
  subject_en VARCHAR(200) DEFAULT NULL,
  body LONGTEXT NOT NULL,
  body_en LONGTEXT DEFAULT NULL,
  button_label VARCHAR(60) DEFAULT NULL,
  button_label_en VARCHAR(60) DEFAULT NULL,
  button_url VARCHAR(500) DEFAULT NULL,
  status VARCHAR(12) NOT NULL,
  created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
  finished_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
  last_subscriber_id INT NOT NULL DEFAULT 0,
  total_count INT NOT NULL DEFAULT 0,
  sent_count INT NOT NULL DEFAULT 0,
  failed_count INT NOT NULL DEFAULT 0,
  PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
