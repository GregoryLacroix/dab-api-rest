-- À exécuter UNE FOIS. Demande d'avis après livraison.
ALTER TABLE shop_order
  ADD review_request_sent_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
  ADD review_opt_out TINYINT(1) NOT NULL DEFAULT 0;
-- IMPORTANT : sans cette ligne, le premier passage écrirait à tous les clients expédiés des 30 derniers jours.
-- Si vous préférez ne contacter que les NOUVELLES commandes, décommentez :
-- UPDATE shop_order SET review_request_sent_at = NOW() WHERE status IN ('expédiée','livrée') AND review_request_sent_at IS NULL;
