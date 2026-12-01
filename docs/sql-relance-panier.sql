-- À exécuter UNE FOIS dans phpMyAdmin (base de l'API), onglet SQL. Aucune clé étrangère.
-- Rappel unique « commande non finalisée » (avec accord du client) + langue de la commande.
ALTER TABLE shop_order
  ADD COLUMN reminder_consent TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN reminder_sent_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
  ADD COLUMN locale VARCHAR(2) NOT NULL DEFAULT 'fr';
