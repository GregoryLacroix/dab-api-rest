-- À exécuter UNE FOIS dans phpMyAdmin (base de l'API), onglet SQL. Aucune clé étrangère.
-- 1) Commandes : emballage cadeau et message joint
ALTER TABLE shop_order
  ADD COLUMN gift_wrap TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN gift_wrap_cents INT NOT NULL DEFAULT 0,
  ADD COLUMN gift_message VARCHAR(300) DEFAULT NULL;

-- 2) Produits : personnalisation (texte à peindre, couleurs au choix, supplément)
ALTER TABLE product
  ADD COLUMN custom_name TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN custom_colors JSON DEFAULT NULL,
  ADD COLUMN custom_surcharge_cents INT NOT NULL DEFAULT 0;
