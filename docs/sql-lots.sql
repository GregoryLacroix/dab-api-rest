-- À exécuter UNE FOIS. Remise « lot » (automatique selon le nombre de pièces).
ALTER TABLE shop_order
  ADD bundle_cents INT NOT NULL DEFAULT 0,
  ADD bundle_percent SMALLINT NOT NULL DEFAULT 0;
