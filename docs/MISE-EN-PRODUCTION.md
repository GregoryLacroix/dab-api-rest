# Checklist de mise en production — Les galets d'Ambre

## 1. Sécurité des clés (à faire maintenant)
- [ ] Stripe → Développeurs → Clés API : « Renouveler la clé » pour `sk_test_…` (elle a été partagée) ; webhook : « Dévoiler/renouveler le secret » `whsec_…`.
- [ ] Mot de passe de la boîte `no-reply@` : changé après l'exposition (fait) ; mettre à jour `MAILER_DSN` (caractères spéciaux encodés).
- [ ] Les secrets ne vivent que dans `.env.local` sur le serveur (jamais dans `.env`, ni dans `.env.local.prod.example`, ni dans un chat).
- [ ] `APP_DEBUG=0`, `APP_ENV=prod`, `API_PUBLIC_URL` en `https://`.

## 2. Stripe en mode réel
- [ ] Compte Stripe activé (identité, IBAN) en mode « Live ».
- [ ] Dans `.env.local` : `STRIPE_SECRET_KEY=sk_live_…`, `STRIPE_WEBHOOK_SECRET=whsec_…` (celui du webhook LIVE), `STRIPE_SHIPPING_RATE_ID` si utilisé (à recréer en live).
- [ ] Webhook LIVE : `https://dab.api.gregory-lacroix-pf.com/api/payments/webhook` avec les événements `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `checkout.session.expired` et `charge.refunded`.
- [ ] `php bin/console cache:clear --env=prod`.
- [ ] Un vrai paiement de 1 € avec votre carte, puis remboursement dans Stripe ; vérifier : commande « payée », e-mail, facture PDF.

## 3. Informations légales (back-office → Contenu / Légal)
- [ ] Raison sociale / nom, adresse, SIRET, e-mail, téléphone, hébergeur.
- [ ] CGV : délais, retours (14 jours de rétractation, sauf produits personnalisés), garanties, médiation de la consommation.
- [ ] Politique de confidentialité à jour (cookies/stockage : thème, panier, PWA).
- [ ] TVA : mention « TVA non applicable, art. 293 B du CGI » si micro-entreprise.

## 4. Fiabilité
- [ ] `bash bin/move-uploads.sh` exécuté, photo vérifiée dans le navigateur.
- [ ] Cron de sauvegarde quotidien actif, un fichier présent le lendemain.
- [ ] Restauration testée une fois sur une base vide.
- [ ] Copie des sauvegardes sur votre ordinateur chaque semaine.
- [ ] UptimeRobot : `/api/health` + page d'accueil, alertes e-mail.
- [ ] Tâche cron du worker des e-mails (chaque minute, voir README « File d'attente des e-mails ») ; `/api/health` affiche `"mailQueue": true`.
- [ ] Migrations : base de production déclarée à jour (`doctrine:migrations:status` → « New Migrations: 0 »).
- [ ] `composer test` passe avant chaque envoi du code.

## 5. E-mails
- [ ] `mailer:test` vers une adresse perso : reçu, hors spam.
- [ ] Gmail « Afficher l'original » : SPF = PASS, DKIM = PASS, DMARC = PASS (sinon ajouter la ligne DMARC `v=DMARC1; p=none; rua=mailto:contact@gregory-lacroix-pf.com`).
- [ ] `CONTACT_EMAIL` = une boîte qui existe réellement.

## 6. Dernier contrôle
- [ ] Parcours complet : inscription, connexion (e-mail + Google), panier, paiement, e-mail reçu, facture.
- [ ] Désactiver « Bientôt disponible » dans le back-office quand tout est prêt.
- [ ] Retirer la page de diagnostic `/diag-images` si plus utile.
