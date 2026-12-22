# Les galets d’Ambre – API REST (Symfony)

API de la boutique React **Les galets d’Ambre**. Les JSON renvoyés ont **exactement la forme des données du store React** (`src/store/seed.js`) :
produits `{ id, name, categoryId, price, published, description, images[] }`, catégories `{ id, name }`,
commandes `{ id: "CMD-1001", date, status, total, customer: { name, email }, items[] }`, et `content` (accueil, slider, pied de page).

## Installation
> **Mise à jour de la base** : depuis décembre 2026, le schéma évolue par **migrations Doctrine** (section « Migrations Doctrine »). Les commandes `doctrine:schema:update --force` et les fichiers `docs/sql-*.sql` cités plus bas sont l'historique des versions précédentes : ne les utilisez plus sur une base déjà migrée.


Les photos d'exemple des produits sont dans `public/uploads/seed/` (servies par l'API, `app:seed` les référence avec `API_PUBLIC_URL`).

Prérequis : PHP ≥ 8.2 (extensions `ctype`, `iconv`, `pdo_sqlite` ou `pdo_mysql`/`pdo_pgsql`), Composer.

```bash
composer install
cp .env .env.local            # puis éditez .env.local (APP_SECRET, DATABASE_URL, MAILER_DSN…)
php bin/console doctrine:database:create
php bin/console doctrine:schema:create          # première installation (voir « Production » pour les migrations)
php bin/console app:seed --demo-admin           # données d'exemple + admin@dab.fr / galet2026 (DEV UNIQUEMENT)
php -S localhost:8000 -t public                 # ou : symfony server:start
```

Compte administrateur réel : `php bin/console app:create-admin vous@exemple.fr --name="Votre nom"`.

**E-mails en développement** : lancez [Mailpit](https://mailpit.axllent.org) (SMTP `127.0.0.1:1025`, boîte de réception sur http://localhost:8025). C'est la valeur de `MAILER_DSN` par défaut.

## Inscription avec vérification de l'e-mail

1. `POST /api/auth/register` crée le compte **non confirmé** et envoie un e-mail contenant un lien valable 24 h
   (le jeton est aléatoire ; seul son hash SHA-256 est stocké).
2. Le lien `GET /api/auth/verify-email?token=…` confirme le compte puis **redirige vers le React** :
   `FRONTEND_URL/connexion?verified=1` (ou `?verified=0&reason=expired|invalid`).
3. Tant que l'e-mail n'est pas confirmé, `POST /api/auth/login` répond **403** `{ "error": "email_not_verified" }`
   (uniquement si le mot de passe est correct, pour ne pas révéler quelles adresses sont inscrites).
4. `POST /api/auth/resend-verification { "email" }` renvoie un nouvel e-mail (réponse identique que le compte existe ou non, limitée à 3 demandes / 15 min).

Variante pour une page de confirmation gérée par le React : `POST /api/auth/verify-email { "token" }` → `200`, `400` (invalide) ou `410` (expiré).

## Authentification

`POST /api/auth/login { "email", "password" }` → `{ "token", "expiresAt", "user": { id, name, email, roles, isAdmin, verified } }`.
Envoyez ensuite `Authorization: Bearer <token>`. Le jeton dure 7 jours (`API_TOKEN_TTL_DAYS`), est stocké hashé et révoqué par `POST /api/auth/logout`.
Les routes marquées **Admin** exigent `ROLE_ADMIN` (`user.isAdmin` dans la réponse de connexion → garde du back-office React).
Connexion limitée à 5 essais / 15 min.

## Endpoints

| Méthode | Route | Accès | Rôle (écran React) |
|---|---|---|---|
| POST | `/api/auth/register` | public | Créer un compte : `{ name, email, password, confirm, consent: true }` |
| GET / POST | `/api/auth/verify-email` | public | Lien de confirmation (redirection) / variante JSON |
| POST | `/api/auth/resend-verification` | public | Renvoyer l'e-mail |
| POST | `/api/auth/login` | public | Connexion (site et back-office) |
| GET · POST | `/api/auth/me` · `/api/auth/logout` | connecté | Session |
| GET | `/api/auth/me/export` | connecté | Mon compte : copie de mes données (RGPD, accès et portabilité) |
| DELETE | `/api/auth/me` | connecté | Mon compte : supprimer mon compte `{ "password" }` (RGPD, effacement) |
| GET | `/api/products` | public* | Boutique, accueil, **scroll infini** : `?category=galets&q=…&page=1&perPage=4` |
| GET | `/api/products/{id}` | public* | Fiche produit (carrousel = `images[]`) |
| POST · PUT · PATCH · DELETE | `/api/products[/{id}]` | Admin | Produits (liste, création, modification, publication, suppression) |
| GET | `/api/categories` | public | Filtres de la boutique (`productCount` en plus) |
| POST · PUT/PATCH · DELETE | `/api/categories[/{id}]` | Admin | Catégories (suppression refusée en **409** si elle contient des produits) |
| POST | `/api/orders` | public | Panier « Commander » : `{ customer: { name, email }, items: [{ productId, qty }], acceptTerms: true }` → commande + `checkoutUrl` (page de paiement Stripe) |
| GET | `/api/payments/checkout/{sessionId}` | public (clé = id de session) | Page de retour du React : état du paiement `{ id, status, paid, refunded, total, customer.email }` |
| GET | `/api/auth/oauth/providers` | public | Fournisseurs de connexion configurés `{ providers: [{ id, label }] }` (les boutons du site en dépendent) |
| GET | `/api/auth/oauth/{google\|facebook}/start?lang=fr\|en` | public | Redirige le navigateur vers Google / Facebook |
| GET | `/api/auth/oauth/{google\|facebook}/callback` | fournisseur | Retour du fournisseur, puis redirection vers le React : `/connexion/retour#token=…` ou `/connexion?oauth=<raison>` |
| GET | `/api/auth/me/orders` | Connecté | Mes commandes (liées au compte ou passées avec mon adresse e-mail), sans les paiements abandonnés |
| GET | `/api/orders/{CMD-1001}/invoice` | Connecté (propriétaire ou admin) | Facture PDF d'une commande payée |
| GET | `/api/orders/{CMD-1001}/credit-note` | Connecté (propriétaire ou admin) | Avoir PDF d'une commande remboursée |
| GET | `/api/auth/2fa` | Connecté | État de la double authentification `{ enabled, enabledAt, recoveryCodesLeft }` |
| POST | `/api/auth/2fa/setup` | Connecté | `{ password? }` → `{ secret, otpauthUrl }` (secret « en attente ») |
| POST | `/api/auth/2fa/enable` | Connecté | `{ code }` → active et renvoie `{ recoveryCodes }` (affichés une seule fois) |
| POST | `/api/auth/2fa/disable` | Connecté | `{ password?, code }` : mot de passe ET code exigés |
| POST | `/api/auth/2fa/recovery-codes` | Connecté | `{ password?, code }` → nouveaux codes de secours |
| POST | `/api/auth/2fa/verify` | public (challenge) | `{ challenge, code }` : 2e étape de la connexion → jeton (comme `/api/auth/login`) |
| POST | `/api/auth/forgot-password` | public | `{ email }` : envoie un lien de réinitialisation (réponse identique que le compte existe ou non) |
| POST | `/api/auth/reset-password` | public (jeton du lien) | `{ token, password, confirm }` : nouveau mot de passe, ferme toutes les sessions |
| PATCH | `/api/orders/{CMD-1001}/status` | Admin | `{ status, tracking?: { carrier, number, url? }, notify? }` : « expédiée » enregistre le suivi et prévient le client |
| POST | `/api/quotes` | public (limité : 5 / heure / IP) | Demande de devis, `multipart/form-data` : `name`, `email`, `phone`, `projectType` (interieur\|exterieur), `widthCm`, `heightCm`, `location`, `description`, `budget`, `desiredBy`, `consent`, `lang` + `photos[]` (4 × 8 Mo max) |
| GET | `/api/quotes/{clé}` | public (clé de 48 car.) | Page du devis du client : montant, acompte, état, `payable` |
| POST | `/api/quotes/{clé}/checkout` | public (clé) | Crée la page de paiement Stripe de l'acompte → `{ checkoutUrl }` |
| GET | `/api/quotes` | Admin | Liste des demandes (`?status=`, `?q=`, pagination) |
| PATCH | `/api/quotes/DEV-1001` | Admin | `{ status?, adminNote?, amount?, depositPercent?, quoteMessage? }` |
| POST | `/api/quotes/DEV-1001/send` | Admin | `{ amount, depositPercent, quoteMessage }` : envoie le devis par e-mail avec le lien de l'acompte |
| DELETE | `/api/quotes/DEV-1001` | Admin | Supprime la demande et ses photos |
| POST | `/api/payments/webhook` | Stripe (signature) | Confirmation de paiement, expiration, remboursement |
| POST | `/api/orders/{CMD-1001}/refund` | Admin | Remboursement total d'une commande payée en ligne |
| GET | `/api/orders` | Admin | Commandes : `?status=payée&q=martin&page=1&perPage=10` |
| GET · PATCH | `/api/orders/{CMD-1001}` · `/api/orders/{ref}/status` | Admin | Détail · changer le statut `{ "status": "expédiée" }` |
| GET | `/api/content` | public | Textes de l'accueil, de la page Contact et du pied de page |
| PUT/PATCH · POST | `/api/content` · `/api/content/reset` | Admin | Contenu du site · rétablir les textes d'origine |
| POST | `/api/contact` | public | Page Contact : `{ name, email, subject, message, consent, website }` (e-mail à la boutique + accusé au visiteur) |
| GET | `/api/messages` | Admin | Messages reçus : `?read=0&q=…&page=1&perPage=10` |
| GET · PATCH · DELETE | `/api/messages/{id}` | Admin | Détail · marquer lu/non lu `{ "read": true }` · supprimer |
| GET | `/api/slider` | public | `{ settings, products }` (produits déjà choisis selon le mode auto/manuel) |
| PUT/PATCH | `/api/slider` | Admin | Slider d'accueil `{ enabled, mode, count, delay, productIds }` |
| POST | `/api/uploads` | Admin | Photo (multipart, champ `file`) → `{ src, width, height }` ; la photo est optimisée (voir « Photos optimisées ») |
| GET | `/api/share/products/{id}?lang=fr\|en` | public (robots de partage) | Page d'aperçu (nom, photo, prix) d'une fiche produit, utilisée par WhatsApp, Facebook… |
| GET | `/api/admin/stats` | Admin | Tableau de bord |

\* Les visiteurs ne voient que les produits **publiés** ; un administrateur voit aussi les brouillons (`?published=0|1`).

Listes : `{ "data": [...], "meta": { "page", "perPage", "total", "pageCount" } }` (`perPage` de 1 à 100).
Les statuts de commande : `en attente`, `payée`, `expédiée`, `livrée`, `annulée`.

## Double authentification (TOTP)
Chaque compte peut activer une **double authentification** par application (Google Authenticator, Microsoft Authenticator, Authy, 1Password…) depuis *Mon compte → Double authentification* : mot de passe confirmé, QR code à scanner, premier code saisi, puis **10 codes de secours** affichés une seule fois. **Recommandée pour les administrateurs** : tant qu'elle n'est pas activée, le tableau de bord affiche un bandeau.
- **Connexion** : si elle est activée, le mot de passe (ou Google) ne suffit plus : l'API ne remet **aucun jeton**, mais un « challenge » signé de 5 minutes ; le site demande le code, puis `POST /api/auth/2fa/verify` ouvre la session. Cela vaut pour la connexion du site, celle du back-office **et la connexion Google** (qui ne contourne pas la double authentification).
- **Sécurité** : codes TOTP standard (RFC 6238, 6 chiffres, 30 s, ±1 période) ; un code déjà utilisé est refusé ; 8 essais / 15 min par compte et par adresse IP ; secret **chiffré en base** (clé dérivée d'`APP_SECRET`) ; codes de secours conservés sous forme d'empreintes, à usage unique ; désactiver ou régénérer les codes exige le mot de passe ET un code. Un mot de passe réinitialisé ne désactive pas la double authentification.
- **⚠ `APP_SECRET`** : ne le changez pas sans avoir désactivé la double authentification de vos comptes, sinon les secrets deviennent illisibles.
- **Téléphone ET codes de secours perdus** (accès SSH au serveur) : `php bin/console app:disable-2fa adresse@exemple.fr` désactive la double authentification de ce compte, qui peut la réactiver ensuite.
- **Mise à jour** : `php bin/console doctrine:schema:update --force --env=prod` (colonnes `totp_secret`, `totp_enabled_at`, `totp_last_step`, `recovery_codes` sur `app_user`) puis `cache:clear`. L'extension PHP *sodium* (incluse dans PHP depuis la 7.2) est utilisée pour le chiffrement.
- **Limites** : un seul appareil/secret par compte ; pas de e-mail d'alerte à l'activation ou à la désactivation (à demander si besoin).

## Avoirs (remboursements)
Quand une commande est **remboursée en totalité** (bouton « Rembourser » du back-office, ou remboursement total fait depuis le tableau de bord Stripe), le site établit automatiquement un **avoir** : une facture négative qui annule la facture d'origine, numérotée dans une **série à part, continue et sans trou** (`AV-2026-0001`, un compteur par année). Il est **joint à l'e-mail de remboursement** envoyé au client, téléchargeable depuis *Mon compte* (« Télécharger l'avoir ») et depuis la page *Commandes* du back-office (« Avoir PDF »). La facture d'origine reste consultable : l'avoir la neutralise. La **facture** est aussi jointe à l'e-mail de confirmation de commande.
- Les commandes remboursées **avant** cette version reçoivent leur avoir au premier téléchargement.
- **Limites** : les remboursements **partiels** (faits depuis Stripe) ne sont pas gérés : la commande garde son statut et aucun avoir n'est établi (à faire à la main avec votre comptable) ; l'avoir est en français ; comme pour les factures, faites valider le modèle par votre comptable.
- Après mise à jour : `php bin/console doctrine:schema:update --force --env=prod` (colonnes `credit_note_number`, `credit_noted_at`) et `cache:clear`.

## Devis de fresque (demande, devis chiffré, acompte)
1. **Demande** : la page `/devis` du site (anglais `/en/quote`) collecte projet, dimensions, lieu, budget et jusqu'à 4 photos du mur. Elle est enregistrée (référence `DEV-1001`…), **vous recevez un e-mail** avec les détails et les liens des photos (répondre écrit directement au client), et le client reçoit un accusé de réception.
2. **Devis** : back-office → **Devis** : ouvrez la demande, saisissez le **montant TTC**, le **pourcentage d'acompte** (30 % par défaut, 0 = pas d'acompte en ligne) et un message, puis **Envoyer le devis au client**. Le client reçoit un e-mail avec le montant et un lien vers sa page de devis (`/devis/<clé>`, la clé de 48 caractères tient lieu de mot de passe).
3. **Acompte** : sur cette page, « Régler l'acompte » ouvre une page de paiement **Stripe** (31 minutes). Au paiement (webhook, avec vérification directe auprès de Stripe en secours), le statut passe à **acompte payé** et vous et le client recevez un e-mail. Une demande dont l'acompte est réglé ne peut plus être modifiée.
- **Prérequis** : Stripe configuré (voir « Paiement en ligne ») ; sans clé Stripe, mettez l'acompte à 0 %. Après mise à jour : `doctrine:schema:update --force` (nouvelle table `quote_request`) et `cache:clear`.
- **Photos** : enregistrées dans `public/uploads/quotes/` (optimisées si l'extension GD est présente). Leurs adresses sont aléatoires (non devinables) mais publiques. **PHP** doit accepter les envois : `upload_max_filesize` ≥ 8M et `post_max_size` ≥ 32M (réglage de l'hébergeur ; avec 2M par défaut, certaines photos seront refusées).
- **Données (RGPD)** : les demandes sans acompte sont supprimées avec leurs photos après 36 mois (`php bin/console app:purge-data`, option `--quotes-months`), incluses dans l'export du compte (même adresse e-mail) et supprimées avec le compte ; un acompte réglé est conservé (pièce comptable). La **facture d'acompte** n'est pas automatisée (Stripe envoie un reçu) : à établir selon votre comptabilité.


### Factures d'acompte et de solde

- **Acompte payé** : une facture d'acompte (même série que les factures de la boutique, `FA-2026-0001`…) est créée et jointe à l'e-mail de confirmation du client, avec une copie à l'atelier. L'adresse de facturation est demandée sur la page de paiement Stripe.
- **Fresque terminée** : dans le back-office, page Devis, bouton « Fresque terminée : demander le solde » (petit mot facultatif). Le client reçoit un lien vers la page de son devis pour régler le solde par carte ; le bouton peut être réutilisé pour une relance.
- **Solde payé** : la facture de solde reprend le prix total, déduit l'acompte (avec le numéro de sa facture) et est envoyée au client. Statuts : `solde demandé` puis `soldée`.
- Le prix peut encore être ajusté après l'acompte (travaux en plus ou en moins) tant que le solde n'est pas réglé : l'acompte encaissé reste acquis, le solde est recalculé.
- Un devis sans acompte (0 %) peut aussi être soldé en ligne : le solde est alors le prix total.
- Les factures se téléchargent depuis le back-office et depuis la page du devis du client. Elles apparaissent dans l'export comptable (« Facture d'acompte (fresque) », « Facture de solde (fresque) »).
- Un devis payé ne peut plus être supprimé (factures à conserver 10 ans) : archivez-le.

## Photos optimisées
À l'envoi (back-office → fiche produit), chaque photo JPEG / PNG / WebP est **optimisée** par l'API (extension PHP **GD**, présente chez presque tous les hébergeurs ; sans elle, la photo est conservée telle quelle) : orientation corrigée, métadonnées (dont la position GPS) supprimées, image principale réduite à 1600 px au format **WebP**, versions 480 / 800 / 1200 px (`<nom>-480.webp`…) et une version JPEG `<nom>-share.jpg` pour les aperçus de partage. Le site choisit tout seul la version la plus légère adaptée à l'écran (`srcset`). Les GIF sont conservés tels quels. Dans le navigateur, les grosses photos de téléphone sont d'abord réduites à 2400 px (envoi plus rapide ; limite de 30 Mo à l'origine, 5 Mo après réduction).
**Photos déjà en ligne** (envoyées avant cette version, ou photos d'exemple) :
```bash
php bin/console app:optimize-images --dry-run   # liste ce qui serait fait
php bin/console app:optimize-images             # crée les versions légères et met à jour les produits
```
Les fichiers d'origine ne sont pas supprimés. Prévoyez de la mémoire PHP (256 Mo conseillés pour de grosses images).

## Aperçus de partage (WhatsApp, Facebook, iMessage, X, LinkedIn…)
Ces robots ne lancent pas le JavaScript du site : ils ne voient que les balises génériques. Le `.htaccess` du site les redirige (eux seulement, d'après leur identifiant) pour une fiche produit vers `GET /api/share/products/{id}`, une page minimale avec le nom, la photo (JPEG de partage) et le prix. Un nouveau produit a donc un bel aperçu **tout de suite, sans nouveau build**. Test : `curl -sIA "facebookexternalhit/1.1" https://votre-site/produits/1` doit répondre `302` vers l'API ; `curl -s https://votre-api/api/share/products/1` montre les balises `og:`. Le site doit déclarer l'adresse de l'API dans son `.htaccess` (2 lignes à adapter si elle change). Pour forcer Facebook à relire un aperçu : [developers.facebook.com/tools/debug](https://developers.facebook.com/tools/debug/).

## Stock des pièces uniques
Chaque produit a une **quantité en stock** (champ « Quantité en stock » du back-office ; 1 par défaut, 0 = « Vendu »). Une commande **réserve** les pièces dès sa création (même en attente de paiement) par une requête atomique : deux clients ne peuvent jamais acheter la même pièce, le second reçoit « n'est plus disponible » (409). La réservation est rendue si le paiement échoue ou expire (31 min), si la commande est annulée avant envoi (back-office) ou remboursée avant envoi ; jamais en double. Sur le site, une pièce vendue affiche « Vendu » et ne peut plus être ajoutée au panier. Après mise à jour : `doctrine:schema:update --force` — les produits existants passent à `stock = 1` et les commandes existantes sont considérées comme « sans réservation ».

## Mot de passe oublié
Lien « Mot de passe oublié ? » sur la page de connexion → e-mail avec un lien **valable 1 heure, à usage unique** (seul le hash du jeton est en base, le jeton est dans le fragment `#` de l'adresse) → nouveau mot de passe (8 caractères minimum). Toutes les sessions ouvertes sont fermées ; un compte non confirmé est confirmé (la personne a prouvé qu'elle lit la boîte) ; un compte créé avec Google obtient ainsi un mot de passe. Limité à 8 demandes / 15 min par IP + e-mail. Nécessite un **envoi d'e-mails fonctionnel** (`MAILER_DSN`).

## Suivi d'expédition
Dans le back-office, choisir le statut « expédiée » ouvre une fenêtre : transporteur (Colissimo, Chronopost, Mondial Relay, DHL, UPS, autre), numéro de suivi, lien facultatif (sinon le lien habituel du transporteur est utilisé : `App\Service\TrackingLinks`, à vérifier avec un vrai numéro), et case « Prévenir le client par e-mail ». Le client reçoit l'e-mail « Votre commande est expédiée » et retrouve le suivi dans *Mon compte*. Le bouton « Suivi / renvoyer l'e-mail » permet de corriger un numéro. Un e-mail de **remboursement** part aussi au client à chaque remboursement.

## Mise à jour de la base (stock, mot de passe oublié, suivi)
`php bin/console doctrine:schema:update --force --env=prod` ajoute : `product.stock` ; `shop_order.stock_released`, `carrier`, `tracking_number`, `tracking_url`, `shipped_at` ; `app_user.reset_hash`, `reset_expires_at`. Puis `php bin/console cache:clear --env=prod`.

## Zoom des photos (réglage)
Le contenu du site (`GET/PUT /api/content`) contient un bloc `zoom` : `{ "lens": true, "lensLevel": 2.5, "fullLevel": 2.5 }` (loupe à la souris on/off, grossissement de la loupe et grossissement en plein écran, de 1,5 à 5). Il se règle dans le back-office, page *Contenu du site*. Un contenu enregistré avant cette version reçoit automatiquement ces valeurs par défaut.

## Factures (PDF)

Chaque commande **payée** (statut payée, expédiée ou livrée, non remboursée) a une facture PDF, téléchargeable depuis *Mon compte* (côté client) et depuis la page *Commandes* du back-office (administrateur). Elle est générée à la demande avec la bibliothèque FPDF (`composer install`, extension PHP `mbstring`) : rien n'est stocké.
- **Numérotation** : `FA-2026-0001`, continue sans trou, une série par année. Le numéro est attribué à la confirmation du paiement Stripe (jamais pour une commande abandonnée) ; pour une commande passée « payée » à la main, au premier téléchargement. Après mise à jour : `php bin/console doctrine:schema:update --force` (colonnes `invoice_number`, `invoiced_at`).
- **Contenu** : le vendeur vient de *Contenu du site → Informations légales* du back-office (raison sociale, forme juridique, SIRET, adresse, e-mail, téléphone, mention de TVA). **Remplissez-les** : un champ vide s'imprime « [à compléter] ». Les prix étant TTC, la facture affiche le total TTC et votre mention sur la TVA (par exemple « TVA non applicable, art. 293 B du CGI » si vous êtes en franchise en base). Les frais de port éventuels apparaissent sur une ligne distincte.
- **Sécurité** : une personne ne peut télécharger que ses propres factures (compte lié ou même adresse e-mail vérifiée) ; pour toute autre commande l'API répond « introuvable ».
- **Limites** : facture en français uniquement ; un remboursement ne génère pas encore d'avoir (la facture d'une commande remboursée n'est plus proposée) ; ce modèle est à faire valider par votre comptable (mentions obligatoires, TVA).

## Connexion avec Google / Facebook

Les pages Connexion et Inscription du React affichent « Continuer avec Google » / « … Facebook » **pour chaque fournisseur dont les clés sont renseignées** (sans clé : aucun bouton, rien ne change). Le site ne voit jamais le mot de passe du compte Google/Facebook : il reçoit un identifiant stable, le nom et l'adresse e-mail.

**Déroulé** (OAuth 2.0 « code d'autorisation », avec PKCE pour Google) : le bouton envoie le navigateur sur `GET /api/auth/oauth/google/start` → page Google → `GET /api/auth/oauth/google/callback` → l'API échange le code contre le profil, trouve ou crée le compte, émet le même jeton qu'une connexion par mot de passe et renvoie au React sur `/connexion/retour#token=…` (le jeton est dans le *fragment* de l'adresse, jamais envoyé à un serveur ; le React l'efface aussitôt). Pas de session côté API : un cookie signé `dab_oauth` de 10 minutes mémorise l'aller-retour.

**Règles de rattachement aux comptes** (ce qui protège contre le vol de compte)
- Identité déjà connue → on connecte le compte correspondant.
- E-mail déjà inscrit : rattachement **seulement avec Google** (qui garantit l'adresse, `email_verified`). Si le compte existant n'avait jamais été confirmé, son mot de passe est supprimé (quelqu'un a pu l'ouvrir avant le vrai propriétaire). Avec Facebook (adresse non garantie) : refus `account_exists`, on invite à se connecter avec le mot de passe.
- Nouvel e-mail : compte créé **sans mot de passe** ; confirmé d'emblée avec Google, sinon (Facebook) l'e-mail de confirmation habituel est envoyé avant la première connexion.
- Un compte sans mot de passe supprime son compte en saisissant son adresse e-mail (au lieu du mot de passe). Il n'y a pas encore de « mot de passe oublié » dans cette version.

**Mise en route Google** ([console.cloud.google.com](https://console.cloud.google.com)) :
1. Créez (ou choisissez) un projet, puis ouvrez **Google Auth Platform**. *Branding* (ou « Commencer ») : nom de l'application, e-mail d'assistance, public **Externe**, e-mail de contact. Dans *Branding*, ajoutez le logo, la page d'accueil, les liens vers la politique de confidentialité et les CGV, et votre domaine dans « Domaines autorisés ».
2. *Accès aux données* : les portées `openid`, `email` et `profile` suffisent (ce sont les plus simples, elles ne demandent pas de validation approfondie).
3. *Audience* : tant que l'application est en « Test », seuls les comptes listés comme testeurs peuvent se connecter. Cliquez sur **Publier l'application** pour l'ouvrir à tout le monde.
4. *Clients* → **Créer un client** → type **Application Web**. Dans **URI de redirection autorisés**, ajoutez `API_PUBLIC_URL/api/auth/oauth/google/callback` (et `http://localhost:8000/api/auth/oauth/google/callback` pour tester en local). Ne remplissez pas « Origines JavaScript autorisées ».
5. Copiez l'**ID client** et le **code secret du client** dans `.env.local` : `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`. En cas d'erreur `redirect_uri_mismatch`, l'adresse ne correspond pas au caractère près (ou n'est pas encore active : patientez quelques minutes).

**Mise en route Facebook** ([developers.facebook.com](https://developers.facebook.com)) :
1. *Mes apps* → **Créer une app** → cas d'usage **« S'authentifier et demander des données aux utilisateurs avec Facebook Login »** → nom de l'app et e-mail de contact.
2. *Cas d'usage* → **Personnaliser** → onglet *Paramètres* : dans **URI de redirection OAuth valides**, ajoutez `API_PUBLIC_URL/api/auth/oauth/facebook/callback` ; « Connexion OAuth client » et « Connexion OAuth Web » sur Oui. Dans *Autorisations et fonctionnalités*, vérifiez la présence de `email` et `public_profile`.
3. *Paramètres de l'app* → *Général* : copiez l'**ID de l'app** et le **Secret de l'app** (bouton « Afficher ») dans `FACEBOOK_APP_ID` et `FACEBOOK_APP_SECRET`. Renseignez aussi l'URL de la politique de confidentialité, l'icône, la catégorie, et l'adresse expliquant comment supprimer ses données (vous pouvez indiquer la page de politique de confidentialité).
4. Tant que l'app est en mode **Développement**, seules les personnes ayant un rôle sur l'app peuvent se connecter : passez-la en mode **Live** (interrupteur en haut de la page) quand tout fonctionne.

**Ajouter un autre fournisseur** (Microsoft, Apple…) : une entrée dans `OAuthService::__construct` (adresses d'autorisation, de jeton et de profil, portée, `trustEmail`), le nom ajouté à `OAuthService::PROVIDERS` et à la contrainte de route de `OAuthController`, et un bouton/logo dans `SocialLogin.jsx` côté React. Apple demande en plus un secret signé (JWT) : non géré ici.

## Paiement en ligne (Stripe)

Paiement par **Stripe Checkout** : le client est redirigé vers une page de paiement hébergée par Stripe (cartes, Apple Pay / Google Pay, et les moyens que vous activez dans votre tableau de bord). **Aucune donnée bancaire ne passe par ce site ni par l'API.**

**Déroulé**
1. Le React envoie `POST /api/orders` ; l'API recalcule les prix, enregistre la commande **« en attente »**, crée la session Stripe et renvoie `checkoutUrl`. Le React y redirige le navigateur.
2. Le client paie chez Stripe (adresse de livraison demandée par Stripe, dans les pays de `STRIPE_SHIPPING_COUNTRIES`).
3. Stripe appelle `POST /api/payments/webhook` (signature vérifiée) : la commande passe à **« payée »**, l'adresse de livraison et le total encaissé sont enregistrés, le client reçoit l'e-mail de confirmation et **la boutique reçoit un e-mail « Nouvelle commande payée »**.
4. Le client revient sur `FRONTEND_URL/commande?session_id=…` (anglais : `/en/order`) ; le React interroge `GET /api/payments/checkout/{sessionId}`. Si le webhook n'est pas encore arrivé, l'API interroge directement Stripe : la page de confirmation est donc juste même sans webhook (utile en local).
5. Si le client abandonne ou ferme l'onglet : la page de paiement expire au bout de 31 minutes, Stripe envoie `checkout.session.expired` et la commande passe à **« annulée »**.

**Mise en route**
```bash
composer install                                   # installe stripe/stripe-php
php bin/console doctrine:schema:update --force     # installation existante : ajoute les colonnes de paiement (en production : make:migration puis migrate)
```
Dans `.env.local` : `STRIPE_SECRET_KEY=sk_test_…` (Stripe > Développeurs > Clés API), `STRIPE_WEBHOOK_SECRET=whsec_…`, et `STRIPE_SHIPPING_COUNTRIES` (ex. `FR,BE,LU`).
- **En local** : `stripe listen --forward-to localhost:8000/api/payments/webhook` (Stripe CLI) affiche le secret `whsec_…`. Carte de test : `4242 4242 4242 4242`, date future, CVC quelconque.
- **En production** : Stripe > Développeurs > Webhooks > ajouter `https://votre-api/api/payments/webhook` avec les événements `checkout.session.completed`, `checkout.session.expired`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `charge.refunded`. Clé `sk_live_…`, et activez votre compte Stripe (informations légales et bancaires).
- **Frais de port** (facultatif) : créez un tarif d'expédition dans Stripe (Produits > Tarifs d'expédition) et mettez son identifiant `shr_…` dans `STRIPE_SHIPPING_RATE_ID`. Sans lui, aucun frais n'est ajouté.
- **Sans clé Stripe** (`STRIPE_SECRET_KEY` vide) : le paiement en ligne est désactivé et les commandes s'enregistrent comme avant (statut « en attente », e-mail de confirmation immédiat).
- **Filet de sécurité** (recommandé) : `*/15 * * * *  php /chemin/dab-api/bin/console app:sync-payments` rattrape un webhook manqué.

**Remboursement** : bouton « Rembourser » dans le back-office (ou `POST /api/orders/{ref}/refund`) : remboursement total chez Stripe puis statut « annulée ». Un remboursement fait depuis le tableau de bord Stripe est aussi pris en compte (`charge.refunded`). Les remboursements partiels ne changent pas le statut.

**À savoir**
- Les montants viennent toujours de la base, jamais du navigateur ; la signature du webhook prouve que l'appel vient de Stripe ; les traitements sont idempotents (webhook rejoué = sans effet).
- Montant minimum d'une commande payée en ligne : 0,50 € (règle Stripe).
- Pièces uniques : le stock est réservé dès la création de la commande (voir « Stock des pièces uniques »), deux clients ne peuvent pas payer la même pièce.
- Chiffre d'affaires du tableau de bord : seules les commandes payées comptent (les commandes en ligne « en attente » et les annulées sont exclues).
- Les e-mails restent en français (la page de paiement Stripe suit, elle, la langue du site).

## Caractéristiques des produits (taille, dimensions, poids)
Chaque produit peut avoir, **facultativement** : `sizeLabel` (taille en texte libre : « Ø 8 cm », « Moyen »), `widthCm`, `heightCm`, `depthCm` (cm, de 0,1 à 1000) et `weightG` (grammes, entier de 1 à 500 000). Elles se saisissent dans le back-office (fiche produit, carte « Caractéristiques »), sont renvoyées par `GET /api/products` et affichées sur la fiche produit (et dans les données structurées `schema.org` pour Google). Un champ vide = non renseigné. `PUT` remplace le produit : renvoyez aussi ces champs, sinon ils sont vidés (`PATCH` conserve ceux que vous n'envoyez pas).

## Avis clients
- **Qui peut donner son avis** : uniquement une personne **connectée** ayant une commande **payée, expédiée ou livrée** contenant le produit (commande liée au compte ou passée avec la même adresse e-mail). **Un avis par personne et par produit.**
- **Modération** : un nouvel avis est « en attente » (`pending`) et la boutique reçoit un e-mail (`CONTACT_EMAIL`). Il n'est visible sur le site qu'une fois **publié** (`approved`) dans le back-office, page « Avis clients » (publier, refuser, répondre publiquement, supprimer). Une pastille indique le nombre d'avis à modérer.
- **Vie privée** : seuls le prénom et l'initiale du nom (« Marie D. ») sont affichés. L'avis est supprimé avec le compte, et il figure dans l'export des données (`GET /api/auth/me/export`).
- **Routes** : `GET /api/products/{id}/reviews` (public : avis publiés, `summary` = moyenne, total, répartition par étoile) ; `GET /api/products/{id}/reviews/mine` (puis-je donner mon avis ?) ; `POST /api/products/{id}/reviews` `{ rating 1-5, title?, body 10-2000 caractères }` (10 dépôts par heure et par compte) ; `DELETE /api/reviews/{id}` (supprimer le sien) ; admin : `GET /api/admin/reviews?status=pending|approved|rejected&q=`, `PATCH /api/admin/reviews/{id}` `{ status?, reply? }`, `DELETE /api/admin/reviews/{id}`.
- Les pages produit affichent la note moyenne dans les résultats Google (`aggregateRating`) dès qu'il y a au moins un avis publié.

## Traduction anglaise des produits et catégories
Produits : champs `Name (anglais)` et `Description (anglais)` dans la fiche produit du back-office ; catégories : « Nom anglais » à la création et à la modification. Facultatifs : ce qui est vide s'affiche en français sur le site anglais. L'API les renvoie sous la forme `translations: { en: { name, description } }` (clé absente si rien n'est renseigné), que le React applique tout seul. Les aperçus de partage (`/api/share/products/{id}?lang=en`) utilisent aussi le texte anglais. Colonnes ajoutées : `product.name_en`, `product.description_en`, `category.name_en` (`doctrine:schema:update --force`).

## Statistiques du tableau de bord
`GET /api/admin/analytics?period=7|30|90|365|all` (administrateur, 30 jours par défaut), calculé à la demande par `src/Service/AnalyticsService.php` : chiffre d'affaires, commandes, panier moyen, articles vendus, clients (dont part de clients fidèles) et nouveaux comptes, chacun comparé à la période précédente de même durée ; courbe du chiffre d'affaires (par jour, ou par mois au-delà de 90 jours), meilleur jour, meilleur produit, top 5, ventes par catégorie, commandes par jour de la semaine et par statut, devis (reçus, envoyés, acomptes, conversion), avis (moyenne, mieux notés), stock et pièces disponibles sans vente sur la période. Une « vente » est une commande non annulée, hors paiement en ligne en attente (comme le chiffre d'affaires existant) ; les dates suivent le fuseau Europe/Paris. Aucune nouvelle table. Les mêmes données en PDF (FPDF, `src/Service/StatsPdfService.php`) : `GET /api/admin/analytics/pdf?period=…` (téléchargement ; chiffres clés, courbe du chiffre d'affaires, top produits, catégories, jours d'achat, statuts, devis, avis, stock).

## Page « Bientôt disponible »
Le réglage vit dans le contenu du site : `GET /api/content` renvoie `comingSoon: { enabled, title, text, date (AAAA-MM-JJ ou vide), autoOpen }` ; `PUT /api/content` accepte `{ "comingSoon": {…} }` seul. C'est le front qui affiche la page d'attente ; l'API reste utilisable (les administrateurs et les liens de paiement continuent de fonctionner). Aucune mise à jour de base nécessaire.

## Codes promo, cartes cadeau, réalisations

**Base de données** : exécutez `docs/sql-promos-cartes-realisations.sql` dans phpMyAdmin (pas de `schema:update --force`, voir plus haut). La table des commandes est `shop_order`.

**Codes promo** (`PromoCode`, back-office « Codes promo & cartes cadeau ») : pourcentage ou montant fixe, achat minimum, dates de validité, nombre d'utilisations, une fois par e-mail, activation. La remise porte sur les **articles** (jamais la livraison) et laisse au moins 0,50 € à payer (minimum Stripe). `POST /api/codes/check` calcule la remise pour le panier ; `OrderService` la recalcule à la commande (le serveur est la seule source de vérité). L'usage est pris de façon atomique (`PromoCodeRepository::consume`) et rendu si la commande est annulée, expirée ou remboursée (`DiscountService::release`, une seule fois par commande). Pour Stripe, la remise est un coupon à usage unique du montant exact (`discounts`). La remise apparaît sur la facture, l'avoir, l'e-mail et « Mon compte ».

**Cartes cadeau** (`GiftCard`) : `POST /api/gift-cards` crée une carte « en attente » et ouvre une page de paiement Stripe ; le webhook (ou la page de retour `/carte-cadeau?session_id=…`) l'active, fixe la validité à **1 an** (`GiftCard::VALIDITY`) et envoie le code (format `GDA-XXXX-XXXX-XXXX`) à l'acheteur et au destinataire. Montant de 10 à 500 € (`MIN_CENTS` / `MAX_CENTS`). Au panier, le même champ accepte un code promo **et** une carte (une de chaque au plus) : le solde est débité de façon atomique à la commande et recrédité si la commande est annulée ou remboursée. La carte ne paie que les articles (pas la livraison). Une carte vendue n'est pas une facture de vente (la TVA est due à l'utilisation) : aucune facture n'est émise à l'achat ; les commandes payées avec la carte ont leur facture normale (la part payée par carte y figure comme remise). Annulation / réactivation possible dans le back-office. Prérequis : le webhook Stripe existant suffit (mêmes événements).

**Réalisations** (`Realisation`, back-office « Réalisations ») : `GET /api/realisations` (public), `/api/admin/realisations` (CRUD). Photos envoyées par `POST /api/uploads` (optimisées), photo « avant » facultative, textes FR/EN, catégorie servant de filtre, ordre d'affichage, publication.

Pensez à relire les CGV (article 13 ajouté côté React) et à vérifier la durée de validité des cartes cadeau avec votre conseil juridique.

## Frais de port, suivi de commande, alertes « prévenez-moi », FAQ

**Base de données** : exécutez `docs/sql-livraison-suivi-alertes-faq.sql` dans phpMyAdmin (colonnes `shipping_cents` / `shipping_country` sur `shop_order`, tables `stock_alert` et `faq`, et 8 questions de départ à relire).

**Frais de port réels** (`ShippingService`, back-office « Frais de port ») : zones (listes de pays), tranches de poids, seuil de livraison offerte par zone. Poids du colis = poids des fiches produit (sinon poids par défaut) + emballage. Le client choisit son pays au panier ; `POST /api/shipping/quote` donne le tarif ; `OrderService` le **recalcule** à la commande, l'enregistre sur la commande (`shippingCents`) et l'envoie à Stripe en un tarif unique (`shipping_rate_data`), le pays de livraison étant limité à celui choisi. Le total payé inclut donc la livraison ; la facture déduit la livraison (total − articles + remises) comme avant. Tant que « Calculer les frais de port » est décoché, rien ne change (ancien comportement, `STRIPE_SHIPPING_RATE_ID` éventuel). Une remise promo / carte cadeau ne porte jamais sur la livraison ; elle compte pour le seuil de livraison offerte. Un colis plus lourd que la dernière tranche est refusé avec un message (« contactez-nous »). Les tarifs par défaut sont des exemples : à remplacer par vos vrais tarifs.

**Suivi de commande** : `POST /api/orders/track` { reference, email } (10 essais / 10 min / IP, même réponse 404 pour un numéro inconnu ou un e-mail différent, adresse de livraison jamais renvoyée). Le lien du transporteur vient du back-office ou, à défaut, de `TrackingLinks`. Page `/suivi-commande`.

**Alertes « prévenez-moi »** (`StockAlert`) : `POST /api/products/{id}/stock-alert` { email } sur un produit épuisé (10 / heure / IP). Quand vous remettez du stock via la fiche produit (stock 0 → plus de 0), `StockAlertService::notifyRestocked` envoie un seul e-mail à chaque inscrit puis **supprime** l'adresse. Les pièces remises en stock automatiquement (commande annulée ou expirée) ne déclenchent pas d'alerte. Page admin « Alertes retour en stock » (demande par produit).

**FAQ** (`Faq`) : `GET /api/faq` (public), `/api/admin/faq` (CRUD), FR/EN, balisage schema.org `FAQPage`.

**Galet de l'accueil** : le contenu du site accepte `storyView` { mode: `animation` | `photos`, images: [3 adresses ou vides] } (`SiteContent`). Rien à changer en base : une valeur par défaut est utilisée tant qu'il n'est pas enregistré.

## Mise à jour de la base (caractéristiques, avis)
`php bin/console doctrine:schema:update --force --env=prod` ajoute les colonnes `product.size_label`, `width_cm`, `height_cm`, `depth_cm`, `weight_g` et la table `review`. Puis `php bin/console cache:clear --env=prod`. Les produits existants gardent des caractéristiques vides.

## Erreurs

Toujours du JSON : `{ "error": "code", "message": "…" }`. Les erreurs de formulaire (**422**) donnent `violations` par champ,
avec **les mêmes messages que le React** :

```json
{ "error": "validation_failed", "message": "Certains champs sont invalides.",
  "violations": { "email": "Saisissez une adresse e-mail valide.", "password": "Le mot de passe doit contenir 8 caractères minimum." } }
```
Clés : `name`, `email`, `password`, `confirm` (inscription) · `name`, `email`, `subject`, `message`, `consent` (contact) · `customer.name`, `customer.email`, `items.0.qty` (commande) · `name`, `categoryId`, `price`, `images.0.src` (produit).

## Sécurité : ce qui est en place

- Mots de passe hashés (`auto` : bcrypt/argon2), jetons d'accès et de confirmation stockés **hashés**.
- Prix et total d'une commande **recalculés côté serveur** (le client n'envoie que `productId` et `qty`).
- Limites anti-abus : inscription (5 / h), renvoi d'e-mail (3 / 15 min), commandes (20 / h), contact (5 / h), connexion (5 / 15 min). Le formulaire de contact a en plus un champ piège anti-robots (`website`) et neutralise les retours à la ligne dans le nom (pas d'injection d'en-têtes d'e-mail).
- Connexion Google/Facebook : paramètre `state` vérifié (cookie signé), PKCE, jeton transmis dans le fragment de l'adresse, rattachement à un compte existant uniquement si l'adresse est garantie par le fournisseur.
- Paiement : webhook Stripe protégé par signature, montants recalculés côté serveur, passage « payée » atomique (un seul e-mail même si le webhook et la page de retour arrivent ensemble).
- CORS limité à `CORS_ALLOW_ORIGIN`, droits admin vérifiés route par route (`#[IsGranted]`), uploads contrôlés sur le contenu réel du fichier (5 Mo, JPEG/PNG/WebP/GIF).

## Brancher le React

1. Copiez `docs/api-client.js` dans le React (`src/services/api.js`) et ajoutez `VITE_API_URL=http://localhost:8000` à son `.env`.
2. Remplacez le contenu des `actions` et des hooks de `src/store/store.js` par des appels à `api.*` (mêmes noms : produits, catégories, commandes, contenu, slider).
3. Page **Créer un compte** : afficher `message` après `api.register`. Page **Connexion** : afficher « E-mail confirmé » si l'URL contient `?verified=1`, et proposer « Renvoyer l'e-mail » sur l'erreur `email_not_verified`.
4. Back-office : la garde `isAdmin()` devient `user.isAdmin` ; les photos passent par `api.upload(file)` plutôt que par des images en base64.

## RGPD

- **Acceptation prouvée côté serveur** : `consent` est obligatoire à l'inscription (politique de confidentialité + CGV) et `acceptTerms` à la commande ; sans eux, l'API répond 422.
- **Droit d'accès / portabilité** : `GET /api/auth/me/export` renvoie compte, commandes et messages de la personne.
- **Droit à l'effacement** : `DELETE /api/auth/me` (confirmé par le mot de passe) supprime le compte, ses jetons et ses messages. Les commandes sont conservées 10 ans (obligation comptable) mais détachées du compte. Un compte administrateur ne peut pas être supprimé ainsi.
- **Durées de conservation** (identiques à la politique de confidentialité du site) : `php bin/console app:purge-data` supprime les comptes non confirmés depuis plus de 30 jours, les messages de contact de plus de 12 mois et les jetons expirés (`--dry-run` pour simuler). À planifier chaque nuit : `0 3 * * * php /chemin/dab-api/bin/console app:purge-data`.
- **Informations légales** : `content.legal` (raison sociale, SIRET, hébergeur, médiateur…) se renseigne dans le back-office et alimente les pages légales du site.
- Pensez à lister votre hébergeur et votre service d'envoi d'e-mails dans la politique de confidentialité.

## Production

**Dépannage en production**
- *Console du navigateur : « l'en-tête CORS Access-Control-Allow-Origin est manquant »* (même avec un code 200) : l'API ne connaît pas l'adresse du site, donc `CORS_ALLOW_ORIGIN` n'a pas la valeur de production. Le plus souvent `.env.local` n'existe pas sur le serveur, ou `.env.prod` n'a pas été envoyé (fichier caché). Vérifiez avec `php bin/console debug:dotenv CORS_ALLOW_ORIGIN` : la valeur affichée doit être `^https://dab\.gregory-lacroix-pf\.com$`. Sinon complétez `.env.local` (modèle : `.env.local.prod.example`), puis `php bin/console cache:clear --env=prod`.
- Test sans navigateur : `curl -i -H "Origin: https://dab.gregory-lacroix-pf.com" https://dab.api.gregory-lacroix-pf.com/api/auth/oauth/providers` doit renvoyer une ligne `access-control-allow-origin: https://dab.gregory-lacroix-pf.com`.
- *Erreur 500 sur `/api/products`, `/api/slider`, `/api/content` alors que `/api/auth/oauth/providers` répond 200* : ces routes lisent la base de données, `oauth/providers` non. La base est donc injoignable ou vide : vérifiez `DATABASE_URL`, créez les tables (`php bin/console doctrine:schema:update --force --env=prod`) et regardez `var/log/prod.log` (le dossier `var/` doit être accessible en écriture).

- *Erreur 500 sur TOUTES les routes (page HTML grise en `iso-8859-1`, signée LiteSpeed)* : c'est le serveur, pas Symfony : une ligne du `public/.htaccess` est refusée par l'hébergeur (par exemple `SecRuleEngine Off`, interdit sur PlanetHoster). Retirez la dernière ligne ajoutée, ou renommez temporairement `.htaccess` pour confirmer.
- *403 « Forbidden » au retour de Google* (`…/google/callback?…&iss=https://…`) : pare-feu du serveur (ModSecurity) qui prend les adresses web des paramètres pour une attaque. `SecRuleEngine Off` dans le `.htaccess` est refusé par PlanetHoster : il faut demander au support une exception pour le chemin `/api/auth/oauth/`.

**Adresses de ce déploiement** : site `https://dab.gregory-lacroix-pf.com`, API `https://dab.api.gregory-lacroix-pf.com`.
- `.env.prod` (fourni) contient `FRONTEND_URL`, `API_PUBLIC_URL` et `CORS_ALLOW_ORIGIN` ; `.env.local.prod.example` est le modèle du fichier **`.env.local` à créer sur le serveur** (`APP_ENV=prod`, `APP_SECRET`, base de données, e-mails, clés Stripe et Google/Facebook). Ce `.env.local` ne doit jamais être publié.
- À déclarer chez les services externes :
  - Stripe → Webhooks : `https://dab.api.gregory-lacroix-pf.com/api/payments/webhook`
  - Google → URI de redirection : `https://dab.api.gregory-lacroix-pf.com/api/auth/oauth/google/callback` ; domaine autorisé : `gregory-lacroix-pf.com` ; accueil `https://dab.gregory-lacroix-pf.com`, confidentialité `https://dab.gregory-lacroix-pf.com/politique-de-confidentialite`, CGV `https://dab.gregory-lacroix-pf.com/conditions-generales-de-vente`
  - Facebook → URI de redirection OAuth valide : `https://dab.api.gregory-lacroix-pf.com/api/auth/oauth/facebook/callback`

- Hébergement Apache / LiteSpeed (PlanetHoster…) : le sous-domaine de l'API doit pointer sur le dossier `public/` ; `public/.htaccess` (fourni) envoie les adresses `/api/...` à Symfony **et** remet l'en-tête `Authorization` que certains hébergeurs effacent (sans lui : connexion en 401).

- Connexion Google/Facebook : les clés dans l'environnement du serveur ; l'URI de redirection déclarée chez le fournisseur doit être en HTTPS et identique à `API_PUBLIC_URL/api/auth/oauth/<fournisseur>/callback`. Mettez `API_PUBLIC_URL` en `https://…` (le cookie `dab_oauth` est alors marqué « Secure »).
- Paiement : `STRIPE_SECRET_KEY` (`sk_live_…`) et `STRIPE_WEBHOOK_SECRET` dans l'environnement du serveur, jamais dans le dépôt. Le webhook doit être joignable en HTTPS depuis Internet (sans CORS ni jeton : la signature suffit).

- `APP_ENV=prod`, `APP_DEBUG=0`, un vrai `APP_SECRET`, HTTPS, `API_PUBLIC_URL`/`FRONTEND_URL`/`CORS_ALLOW_ORIGIN` réels, un vrai `MAILER_DSN` (Brevo, Mailjet, SES…).
- Base de données : par **migrations Doctrine** uniquement (voir « Migrations Doctrine »), plus de `schema:update --force` ni de fichiers SQL à coller dans phpMyAdmin.
- **Worker des e-mails** : tâche cron chaque minute (voir « File d'attente des e-mails »), sinon plus aucun e-mail ne part.
- Derrière un proxy/CDN : déclarez-le (`framework.trusted_proxies`) pour que les limites par IP voient la vraie adresse.
- Servez `public/uploads/` en fichiers statiques, **hors du projet** (`bin/move-uploads.sh`) et sauvegardez-le avec la base (`bin/backup.sh`) : voir « Fiabilité ».

## Avis à la une et page « À propos »
- `GET /api/reviews/featured` : jusqu'à 6 avis approuvés (note ≥ 4, produit publié) + `summary {average,count}`.
- Clé de contenu `about` (Setting) : `enabled`, `title/lead/text` (+ `En`), `image`, `signature`. Aucune migration SQL nécessaire ; faire `cache:clear`.
- Clé de contenu `trust` : `enabled`, `items` (exactement 4 : `icon` hand|varnish|ship|pay, `title`, `text`, `titleEn`, `textEn`).

## Recherche et tri des produits
`GET /api/products` accepte `q` (nom FR/EN + description), `sort` = `new` | `price_asc` | `price_desc` (défaut : plus ancien d'abord) et `available=1` (stock > 0), en plus de `category`, `page`, `perPage`.

## Option « Devis »
Clé de contenu `features.quotes` (booléen, défaut `true`). À `false`, `POST /api/quotes` répond 404 « Les demandes de devis ne sont pas ouvertes pour le moment. » ; les devis existants (lien de paiement, back-office) ne sont pas touchés.

## Fiabilité : photos hors du projet, sauvegardes, supervision

**Photos hors du projet (une seule fois, sur le serveur)**
```
cd ~/dab.api            # racine de l'API
bash bin/move-uploads.sh          # déplace public/uploads vers ~/dab-uploads et crée un lien symbolique
```
Les photos vivent désormais dans `~/dab-uploads` ; `public/uploads` n'est plus qu'un lien. Un redéploiement de l'API ne les touche plus (ne supprimez jamais `~/dab-uploads`). Les archives livrées n'embarquent plus `public/uploads`.

**Sauvegardes (base MariaDB + photos)**
```
bash bin/backup.sh                 # écrit dans ~/backups/dab (db-AAAAMMJJ-HHMMSS.sql.gz + uploads-….tar.gz), garde 14 jours
```
Planification : cPanel/N0C → « Tâches Cron », tous les jours à 3 h :
`cd ~/dab.api && bash bin/backup.sh >> ~/backups/dab/backup.log 2>&1`
Une sauvegarde sur le même serveur ne protège pas d'une panne du serveur : téléchargez régulièrement (SFTP) le contenu de `~/backups/dab` sur votre ordinateur.

**Restauration (à tester une fois !)**
```
gunzip -c ~/backups/dab/db-XXXX.sql.gz | mysql -u UTILISATEUR -p NOM_DE_BASE
tar -xzf ~/backups/dab/uploads-XXXX.tar.gz -C ~/dab-uploads
```

**Supervision** : `GET /api/health` répond `200 {"status":"ok"}` si la base répond et si le dossier des photos est accessible en écriture, sinon `503`. Pointez UptimeRobot (gratuit) sur `https://dab.api.gregory-lacroix-pf.com/api/health` (mot-clé attendu : `"ok"`) et sur la page d'accueil du site, avec alerte par e-mail.

## Rappel « commande non finalisée » (avec accord du client)
Un rappel qui cherche à convaincre d'acheter est de la **prospection commerciale** (CNIL) : il faut le **consentement préalable** du client. Au panier, une case **non cochée par défaut** (« Me rappeler par e-mail si je ne finalise pas ma commande ») envoie `reminderConsent: true` à `POST /api/orders`.
- **SQL** (une fois) : `docs/sql-relance-panier.sql` (colonnes `reminder_consent`, `reminder_sent_at`, `locale` sur `shop_order`).
- **Commande** : `php bin/console app:remind-abandoned --env=prod` (options `--after=120` minutes, `--within=48` heures, `--dry-run` pour voir sans envoyer). À planifier toutes les heures : `0 * * * * cd ~/dab.api && php bin/console app:remind-abandoned --env=prod >> ~/backups/dab/remind.log 2>&1`.
- **Qui est relancé** : commandes **annulées faute de paiement** (page Stripe expirée), non payées, avec accord, jamais relancées, créées entre 2 h et 48 h avant ; pas si le client a payé une autre commande depuis ; seulement pour les pièces **encore publiées et en stock**. **Un seul** rappel par commande, ton neutre (ni remise, ni compte à rebours).
- **Désinscription** : lien dans l'e-mail (`GET /api/orders/reminder/optout`, jeton signé avec `APP_SECRET`) ; retire l'accord de toutes les commandes de l'adresse.
- Mentionnez ce traitement dans la politique de confidentialité (finalité : rappel unique de commande non finalisée ; base légale : consentement ; durée : 48 h).

## Newsletter
- **SQL** (une fois) : `docs/sql-newsletter.sql` (tables `subscriber`, `newsletter_campaign`), puis `cache:clear`.
- **Inscription** : `POST /api/newsletter` `{ email, website }` (champ piège `website` vide ; 6 essais/heure/IP) → toujours `202` (on ne révèle pas si l'adresse existe). Un e-mail de **confirmation** (double confirmation) est envoyé ; l'abonné n'est « confirmé » qu'après clic sur `GET /api/newsletter/confirm`. Les inscriptions jamais confirmées sont supprimées après 7 jours.
- **Désinscription** : lien signé (`APP_SECRET`) dans chaque e-mail + en-têtes `List-Unsubscribe` (désinscription en un clic des messageries) ; la ligne de l'abonné est **supprimée**.
- **Back-office** (admin) : `GET /api/newsletter/admin/summary`, `GET /api/newsletter/admin/subscribers` (`status`, `q`, `page`), `DELETE /api/newsletter/admin/subscribers/{id}`, `POST /api/newsletter/admin/campaigns` (`mode: test` envoie un essai à `CONTACT_EMAIL` ; `mode: send` lance l'envoi à tous les confirmés), `POST /api/newsletter/admin/campaigns/{id}/cancel`.
- **Envoi par lots** : les 20 premiers messages partent immédiatement, le reste par `php bin/console app:newsletter-send --env=prod` (option `--limit`, 30 par défaut), à planifier toutes les 10 minutes : `*/10 * * * * cd ~/dab.api && php bin/console app:newsletter-send --env=prod >> ~/backups/dab/newsletter.log 2>&1`. Vérifiez la limite d'e-mails par heure de votre hébergeur avant de dépasser quelques centaines d'abonnés.
- Contenu : texte brut (ligne vide = nouveau paragraphe, adresses http(s) cliquables automatiquement), bouton facultatif, version anglaise facultative (sinon le français est envoyé).

## Produits associés
`GET /api/products/{id}/related?limit=4` (public, 1 à 8) → `{ data: [produit…] }` : autres produits **publiés et en stock**, même catégorie d'abord puis les plus récents des autres catégories. Réponse mise en cache 60 s. 404 si le produit n'existe pas ou est en brouillon (sauf administrateur). Aucune migration SQL.

## Emballage cadeau et personnalisation
- **SQL** (une fois) : `docs/sql-cadeau-personnalisation.sql` (colonnes `gift_wrap`, `gift_wrap_cents`, `gift_message` sur `shop_order` ; `custom_name`, `custom_colors`, `custom_surcharge_cents` sur `product`), puis `cache:clear`.
- **Emballage cadeau** : clé de contenu `giftWrap` (`enabled`, `price` en euros, 0 à 50 ; réglable dans « Contenu du site »). `POST /api/orders` accepte `giftWrap: true` et `giftMessage` (300 caractères) ; le prix est fixé par le serveur et ajouté au total, comme ligne « Emballage cadeau » de la page Stripe, de la facture et des e-mails. Le message apparaît dans l'e-mail « nouvelle commande payée » et dans le back-office.
- **Personnalisation** : par produit, `customName` (texte à peindre, 30 caractères), `customColors` (liste `{fr, en}`, 12 au plus), `customSurcharge` (supplément en euros, ajouté au prix unitaire de la ligne). Le panier envoie `items[].custom = { name, color }` ; le serveur vérifie que le produit propose ces options et que la couleur fait partie de la liste, puis enregistre `custom.summary` avec la ligne de commande (affiché sur la page Stripe, la facture, les e-mails et le suivi). Deux lignes du même produit avec des options différentes restent deux lignes ; le stock est décompté par produit.
- Droit de rétractation : une pièce fabriquée selon les indications du client en est exclue (art. L221-28 3° du Code de la consommation) ; à mentionner dans les CGV (voir le texte affiché sur la fiche produit).

## Favoris

Réservés aux comptes connectés (la liste suit la personne sur tous ses appareils). SQL : `docs/sql-favoris.sql`.
- `GET /api/auth/me/favorites` → `{ ids, items }` (produits publiés uniquement, du plus récent au plus ancien)
- `PUT /api/auth/me/favorites/{productId}` et `DELETE …/{productId}` (idempotents, 204)
- Inclus dans l'export des données du compte et supprimés avec le compte.

## Demande d'avis automatique

Un e-mail UNIQUE, 10 jours après l'expédition, qui liste les pièces à noter (celles déjà notées par le compte sont ignorées). Chaque e-mail contient un lien de désinscription (toutes les commandes de l'adresse). Base légale : client existant, produits similaires (art. L34-5 CPCE) ; mentionné dans la politique de confidentialité.
- SQL : `docs/sql-demande-avis.sql`
- Test à blanc : `php bin/console app:request-reviews --dry-run --env=prod`
- Cron quotidien : `30 9 * * * cd ~/dab.api && php bin/console app:request-reviews --env=prod`
- Options : `--after=10` (jours après expédition), `--within=30` (ne pas écrire aux commandes plus anciennes).

## Remise « lot »

Remise automatique en pourcentage selon le nombre de pièces au panier (ex. 3 pièces : -10 %, 5 pièces : -15 % ; le palier le plus haut atteint s'applique). Réglée dans le back-office → « Contenu du site » → « Remises par lot » (désactivée par défaut). Calculée côté serveur (`SiteContent::bundleDiscount`), appliquée avant les codes promo / cartes cadeau (cumulables), et reprise sur la facture, les e-mails, la page Stripe (coupon unique) et le panier. SQL : `docs/sql-lots.sql`.

## Export comptable

`GET /api/admin/accounting.csv?month=AAAA-MM` (admin) : CSV (séparateur `;`, décimale `,`, UTF-8 avec BOM) des factures du mois (date de paiement) et des avoirs du mois (date de remboursement, montants négatifs), en heure de Paris. Colonnes : date, type, n° de pièce, commande, client, pays, articles, remise lot, code promo, carte cadeau, emballage cadeau, livraison, total TTC, paiement. Les cellules commençant par `= + - @` sont neutralisées. Pas de ventilation de TVA : elle suit la mention de TVA des mentions légales (ex. franchise en base). Aucun SQL à appliquer.

## Migrations Doctrine

Le schéma de la base est décrit par les entités (`src/Entity`) et chaque changement est enregistré dans un fichier de `migrations/` : la même suite de fichiers s'applique en développement et en production, dans le même ordre, et Doctrine sait lesquels ont déjà été joués (table `doctrine_migration_versions`).

**Mise en place (une seule fois)**
1. **Développement**, avec une base **MariaDB vide** (le même moteur que l'hébergeur : une migration générée avec SQLite ne fonctionnerait pas en production). Dans `.env.local`, indiquez la vraie version du serveur, par exemple `DATABASE_URL="mysql://dab:dab@127.0.0.1:3306/dab_dev?serverVersion=10.11.6-MariaDB&charset=utf8mb4"` (la version se lit dans phpMyAdmin ou avec `SELECT VERSION();`). Avec `serverVersion=8.0` sur une base MariaDB, Doctrine verrait de fausses différences sur les colonnes JSON à chaque comparaison.
   ```bash
   php bin/console doctrine:database:create
   php bin/console doctrine:migrations:diff        # crée migrations/VersionAAAAMMJJ….php : le schéma complet (avec messenger_messages)
   php bin/console doctrine:migrations:migrate     # l'applique à la base de développement
   php bin/console doctrine:schema:validate        # doit répondre « in sync » deux fois
   ```
2. **Production** (la base existe déjà : on ne rejoue pas la création, on la déclare « faite »). Après l'envoi du code et `composer install --no-dev --optimize-autoloader` (vérifiez aussi que `DATABASE_URL` du `.env.local` du serveur porte la bonne `serverVersion`, comme ci-dessus) :
   ```bash
   php bin/console doctrine:migrations:sync-metadata-storage --env=prod   # crée la table de suivi des migrations
   php bin/console messenger:setup-transports --env=prod           # crée la table de la file d'attente des e-mails
   php bin/console doctrine:schema:update --dump-sql --env=prod    # DOIT n'afficher aucune requête
   php bin/console doctrine:migrations:version --add --all --env=prod
   php bin/console doctrine:migrations:status --env=prod           # « New Migrations: 0 »
   ```
   Si l'étape `--dump-sql` affiche des requêtes, la base de production n'est pas à jour par rapport au code : faites d'abord une sauvegarde (`bash bin/backup.sh`), lisez les requêtes, puis appliquez-les une dernière fois avec `doctrine:schema:update --force --env=prod`, et recommencez l'étape.

**Ensuite, à chaque changement d'entité**
```bash
php bin/console doctrine:migrations:diff      # en développement : relisez le fichier créé, puis committez-le avec le code
php bin/console doctrine:migrations:migrate   # en développement
```
En production, après l'envoi du code : `bash bin/backup.sh` puis `php bin/console doctrine:migrations:migrate --no-interaction --env=prod` et `php bin/console cache:clear --env=prod`.
Un fichier de migration déjà joué en production ne se modifie plus : pour corriger, créez-en un nouveau.

## File d'attente des e-mails (Messenger)

Les e-mails (confirmation de commande, facture, devis, mot de passe oublié…) ne sont plus envoyés pendant la requête : ils sont mis dans une file d'attente (table `messenger_messages`) et envoyés par un **worker**. Résultat : le paiement et les formulaires répondent tout de suite, même quand le serveur SMTP est lent, et un envoi raté est **réessayé automatiquement** (après 1 min, 5 min, 25 min puis 2 h).

- **Tâche cron indispensable** (cPanel/N0C → « Tâches Cron », toutes les minutes) :
  `* * * * * cd ~/dab.api && php bin/console messenger:consume async --time-limit=55 --memory-limit=128M --env=prod >> var/log/worker.log 2>&1`
  Chaque passage s'arrête seul au bout de 55 secondes ; le suivant prend le relais.
- **Supervision** : `GET /api/health` passe en erreur (`"mailQueue": false`, code 503) si un e-mail attend depuis plus de 15 minutes, c'est-à-dire si le worker ne tourne plus. UptimeRobot vous prévient.
- **Échecs définitifs** (après 4 essais) : `php bin/console messenger:failed:show --env=prod` pour les voir, `messenger:failed:retry --env=prod` pour les renvoyer (par exemple après avoir corrigé `MAILER_DSN`).
- **Exceptions** : la newsletter, la relance de panier et la demande d'avis partent toujours directement par SMTP (ces tâches planifiées comptent déjà les envois et respectent le quota de l'hébergeur).
- **En développement** : mettez `MESSENGER_TRANSPORT_DSN=sync://` dans `.env.local` pour que les e-mails arrivent tout de suite dans Mailpit, sans lancer le worker.

## Tests automatiques

```bash
composer test          # tous les tests
composer test:unit     # seulement les tests rapides, sans base de données
```
- `tests/Unit` : montants (`Money`), codes promo et plafond de 0,50 € (`DiscountService`), frais de port (`ShippingService`), codes de double authentification (vecteurs officiels de la RFC 6238).
- `tests/Integration` : avec Symfony et une base **SQLite jetable** (`var/test.db`, recréée avant chaque test) : réservation du stock des pièces uniques, création de commande (prix lus en base, tout ou rien quand une pièce manque, code promo à usage limité), **webhook Stripe** (signature, paiement traité une seule fois si Stripe renvoie l'événement, paiement expiré, remboursement total avec avoir, remboursement partiel, fausse signature).
- Configuration : `.env.test` (aucune vraie clé, e-mails envoyés nulle part, Stripe désactivé sauf dans le test du webhook, qui signe lui-même de faux événements et ne contacte jamais Stripe).
- À lancer avant chaque mise en production. Un test qui échoue signale un changement de comportement sur l'argent ou le stock : à comprendre avant d'envoyer le code.

## Alertes de sécurité par e-mail

Le titulaire d'un compte reçoit un e-mail (date, heure de Paris, adresse IP, lien « Changer mon mot de passe ») quand :
- son mot de passe est modifié par « Mot de passe oublié » ;
- la double authentification est activée ou désactivée ;
- de nouveaux codes de secours sont créés, ou un code de secours sert à se connecter (avec le nombre de codes restants) ;
- une connexion Google ou Facebook est rattachée à son compte existant.

Une connexion normale ne déclenche pas d'alerte. Code : `AppMailer::sendSecurityAlert()` ; tests : `tests/Integration/SecurityAlertsTest.php`.

## Back-office « Clients »

Page `/admin/clients` (API : `GET /api/admin/customers`, `/summary`, `/{id}`, réservé aux administrateurs, lecture seule) :
- en haut : nombre de comptes, nouveaux comptes du mois, comptes ayant déjà commandé ;
- liste triable (récents, anciens, nom) et recherche par nom ou e-mail ;
- par client : commandes payées / expédiées / livrées et total dépensé (commandes du compte **et** commandes passées sans compte avec la même adresse e-mail), dernière commande, abonnement newsletter, double authentification, connexion Google/Facebook ;
- fiche (clic sur le nom) : toutes ses commandes, avec un lien vers chacune dans la page Commandes.

Tests : `tests/Integration/CustomerControllerTest.php`.

## E-mails et factures en anglais

Les clients de la version anglaise du site (`/en/…`) reçoivent leurs e-mails en anglais ; les e-mails destinés à l'atelier restent en français.
- **Langue retenue** : celle de la commande (`Order::locale`), de la demande de devis ou de la carte cadeau ; pour les e-mails envoyés pendant une action (inscription, contact, alertes de sécurité, mot de passe oublié), celle de la page (en-tête `Accept-Language` envoyé par le React). Les tâches planifiées utilisent la langue enregistrée avec la commande.
- **Traduits** : confirmation de commande, expédition, remboursement, inscription, mot de passe oublié, alertes de sécurité, accusé de réception du contact, devis (accusé, devis chiffré, acompte reçu). Déjà bilingues auparavant : relance de panier, demande d'avis, newsletter, retour en stock, carte cadeau.
- **Noms des produits** : le nom anglais (fiche produit, champ anglais) est enregistré avec chaque ligne de commande (`nameEn`) et utilisé dans les e-mails et la facture ; à défaut, le nom français.
- **Factures et avoirs** : ils restent des documents français (le texte français fait foi), avec chaque intitulé suivi de sa traduction (« Facture / Invoice ») et les mentions traduites en italique ; fichier `invoice-FA-….pdf`.
- Montants : « 25,00 € » en français, « €25.00 » en anglais (e-mails).

Tests : `tests/Integration/EnglishEmailsTest.php`.

## Remboursements partiels

Dans **Commandes**, le bouton « Rembourser… » d'une commande payée ouvre une fenêtre :
- **Une partie** : choisir des articles (quantité par ligne) et/ou un **autre montant** (frais de port, geste commercial), un motif facultatif, et « remettre ces articles en vente ». La commande garde son statut.
- **Tout ce qui reste** : remboursement du total (ou du solde après des remboursements partiels) ; la commande passe à « annulée », comme avant.

Chaque remboursement partiel a **son propre avoir** (série AV, comme les autres), envoyé au client avec un e-mail (français ou anglais) et téléchargeable dans le back-office et dans « Mon compte ». L'avoir du solde déduit ce qui a déjà été remboursé. Un remboursement partiel fait directement dans le tableau de bord Stripe est aussi enregistré (webhook `charge.refunded`), sans articles. L'export comptable contient une ligne « Avoir partiel » par remboursement et une ligne « Avoir (solde) ».

Les montants sont recalculés par l'API à partir de la commande (jamais du navigateur), et on ne peut pas rembourser plus que ce qui reste. Le remboursement est enregistré juste avant l'appel à Stripe, pour que le webhook qui arrive aussitôt ne le compte pas deux fois ; si Stripe refuse, il est effacé.

Base : nouvelle colonne `shop_order.refunds` (JSON) → migration à générer avec `php bin/console doctrine:migrations:diff`. Tests : `tests/Integration/PartialRefundTest.php` (Stripe simulé par `tests/Support/FakeStripeGateway.php`) et `PaymentWebhookTest`.

## Ateliers de peinture

- **Site** : `/ateliers` (anglais `/en/workshops`) liste les sessions à venir ; `/ateliers/{id}` montre une session avec le formulaire de réservation (adultes, enfants si un tarif enfant existe, nom, e-mail, téléphone facultatif) puis la page de paiement Stripe. Session complète : formulaire de **liste d'attente**. Lien « atelier privé ou de groupe » vers le contact (sujet présélectionné).
- **Une réservation est une commande** (`Order` avec `workshop`) : paiement, facture, avoir, remboursement (total ou partiel), export comptable et page Commandes fonctionnent comme pour la boutique. Les lignes portent `workshopId` (pas de produit) et Stripe ne demande pas d'adresse de livraison.
- **Places** : prises dès la réservation par une requête atomique (comme le stock des pièces uniques), rendues si le paiement n'aboutit pas, en cas d'annulation ou de remboursement. Des places libérées préviennent par e-mail la liste d'attente (premier qui réserve, premier servi).
- **Annulation par le client** : depuis « Mon compte », jusqu'à 48 h avant le début (`Workshop::CANCEL_HOURS`), remboursement total automatique. Après, il vous écrit et vous remboursez depuis Commandes.
- **Back-office** `/admin/ateliers` : créer, modifier, dupliquer une session (date et heure de Paris, lieu propre à chaque session, places, prix adulte et enfant), voir les participants et la liste d'attente, **annuler une session** (tous les participants sont remboursés, chacun reçoit un e-mail et son avoir).
- Les dates de session sont enregistrées en **heure de Paris** (colonne `workshop.starts_at`).
- Pensez à ajouter les conditions d'annulation des ateliers dans vos CGV (back-office, Contenu du site).

Base : migration `Version20261214090000` (tables `workshop`, `workshop_waitlist`, colonnes `shop_order.workshop_id` et `shop_order.phone`). Tests : `tests/Integration/WorkshopTest.php`.

## Droit de rétractation (retours)

- **Client** (« Mon compte ») : pendant **14 jours après la livraison** (passage au statut « livrée » dans le back-office ; à défaut, 21 jours après l'envoi), bouton « Retourner des articles » : il choisit les articles et les quantités, et un motif facultatif. Il reçoit un accusé de réception ; l'atelier est prévenu par e-mail.
- **Exclus** (article L221-28 du Code de la consommation) : les articles **personnalisés** (prénom, couleur choisie) et les **ateliers** (loisir à date fixée).
- **Back-office**, page **Retours** : accepter (le client reçoit l'adresse de retour — celle des mentions légales — et les consignes) ou refuser (motif obligatoire) ; à la réception du colis, « rembourser » : remboursement partiel (ou total si c'est tout ce qui reste), avoir et e-mail habituels, remise en vente des pièces au choix, et frais de port aller en plus si toute la commande revient.
- Les frais de retour sont à la charge du client : à indiquer dans les CGV, avec le délai de 14 jours et les exclusions.

Base : migration `Version20261214140000` (table `return_request`, colonne `shop_order.delivered_at`). Tests : `tests/Integration/ReturnTest.php`.

### Article abîmé ou non conforme

- Dans « Mon compte », le client choisit « Retourner des articles » (rétractation, 14 jours) ou « Signaler un article abîmé » (30 jours après la livraison, ou 37 jours après l'envoi, **tous** les articles, personnalisés compris).
- Pour un dommage, la description est obligatoire ; jusqu'à 3 photos (JPEG, PNG ou WebP, 8 Mo chacune), réduites et nettoyées de leurs données GPS si l'optimisation d'image est disponible, puis rangées dans `public/uploads/returns/` sous un nom aléatoire.
- Back-office, page Retours : badge « Article abîmé », vignettes des photos (clic pour agrandir), et trois choix : **Rembourser sans retour** (remboursement immédiat, pas de remise en vente), **Demander le retour** (même circuit qu'une rétractation) ou **Refuser**.
- Au-delà de 30 jours, le client passe par le formulaire de contact : la garantie légale de conformité (2 ans) s'applique toujours.

## Journal d'activité du back-office

- Back-office, page **Journal** : chaque action réussie d'un administrateur (commande remboursée, statut changé, produit créé/modifié/supprimé, devis envoyé, solde demandé, code promo, newsletter, contenu du site, frais de livraison…) avec la date, l'administrateur, l'élément concerné, quelques précisions (nouveau statut, montant, prix) et l'adresse IP.
- Connexions au back-office notées aussi : connexion réussie (mot de passe, double authentification ou Google/Facebook), mot de passe incorrect, code de double authentification incorrect, export comptable téléchargé.
- Filtres par rubrique et recherche (e-mail, référence, nom de produit, IP). Rien n'est noté pour les clients ni pour les actions qui échouent ; aucun mot de passe ni texte complet n'est conservé.
- Conservation : 12 mois (option `--activity-months` de `app:purge-data`).
- Ajouter une action au journal : une ligne dans `ActivityLog::ACTIONS` (nom de la route => rubrique, libellé).

## Agenda des marchés et salons

- Back-office, page **Agenda des marchés** : case « Afficher l'agenda sur le site » (désactivé par défaut, enregistrée dans `features.agenda` du contenu du site), et événements à venir / passés : nom, premier et dernier jour, horaires, lieu et adresse (lien Google Maps automatique), petit texte, photo, site de l'événement, visible ou non. « Dupliquer » reprend un marché récurrent.
- Site : page `/agenda` (`/en/events`) avec les données structurées « Event » pour Google, lien dans le pied de page, et encart « Retrouvez-moi au prochain marché » sur l'accueil quand un événement a lieu dans les 30 jours. Rien n'est visible quand l'agenda est désactivé.
- API : `GET /api/agenda` (public) ; `GET|POST /api/admin/agenda`, `PUT|DELETE /api/admin/agenda/{id}` (admin).

## Modes de livraison (Colissimo, point relais Mondial Relay, lettre suivie)

- Back-office, **Frais de port et livraison** : chaque mode s'active séparément, avec son nom affiché, son délai indicatif et ses propres zones (pays, livraison offerte, tranches de poids). Colissimo à domicile reprend les zones existantes ; point relais et lettre suivie sont désactivés par défaut (tarifs d'exemple à ajuster).
- Panier : le client choisit son pays puis son mode (prix recalculés par le serveur, `POST /api/shipping/quote` renvoie tous les modes possibles). Au-delà de la dernière tranche de poids d'un mode, ce mode n'est pas proposé.
- Point relais : carte officielle Mondial Relay (widget « Parcelshop Picker », chargé seulement à l'ouverture). Le code enseigne se règle dans le back-office : `BDTEST` = code de test public, à remplacer par celui du contrat. Le point choisi est enregistré sur la commande (`relay_point`) ; Stripe ne demande alors pas d'adresse de livraison mais le téléphone (prévenu par Mondial Relay à l'arrivée du colis).
- E-mails, facture et back-office affichent le mode et le point relais ; la fenêtre « Expédier » propose d'office le bon transporteur (lien de suivi automatique).
- Étiquettes : à créer pour l'instant sur le site du transporteur. La création automatique (API Mondial Relay, Colissimo) pourra être branchée une fois les contrats signés.

## Blog de l'atelier

- Back-office, page **Blog** : case « Afficher le blog sur le site » (désactivé par défaut, `features.blog`), articles avec titre, résumé, photo de couverture, texte (français et anglais facultatif), adresse (tirée du titre), brouillon ou publié, date de publication (une date future programme l'article). Aperçu pendant la saisie, insertion de photos dans le texte.
- Mise en forme simple du texte : `## Titre`, `### Sous-titre`, `**gras**`, `*italique*`, listes `- …`, liens `[texte](https://…)`, images `![description](https://…)` sur leur propre ligne.
- Site : `/blog` et `/blog/{adresse}` (`/en/blog/…`), lien dans le pied de page, données structurées « BlogPosting », pages pré-rendues et listées dans le plan du site quand le blog est activé.
- API : `GET /api/blog`, `GET /api/blog/{slug}` (public) ; `GET|POST /api/admin/blog`, `GET|PUT|DELETE /api/admin/blog/{id}` (admin).

## « Vos galets chez vous » (photos des clients)

- Back-office, page **Photos clients** : case « Afficher les photos de clients sur le site » (désactivée par défaut, `features.customerPhotos`), photos à valider / en ligne / refusées, boutons Valider, Refuser, Supprimer. Pastille dans le menu pour les photos à valider, e-mail à chaque nouvelle photo.
- Envoi : clients connectés ayant passé commande (commande payée), une photo à la fois (8 Mo, JPEG/PNG/WebP, réduite et sans position GPS), galet acheté à associer (facultatif), petit mot, accord de publication obligatoire ; 5 photos en attente au maximum par client. Nom affiché : prénom et initiale.
- Site : page `/vos-galets` (`/en/your-pebbles`) avec la galerie et le formulaire, encart sur l'accueil, photos du produit sur sa fiche (« Ils l'ont adopté »). Le client est prévenu par e-mail quand sa photo est en ligne, et peut la retirer depuis son compte ; ses photos sont supprimées avec son compte.
- API : `GET /api/customer-photos` (public), `GET /api/customer-photos/mine`, `POST /api/customer-photos` (multipart), `DELETE /api/customer-photos/{id}` (client) ; `GET /api/admin/customer-photos`, `PATCH|DELETE /api/admin/customer-photos/{id}` (admin).

## Parrainage

- Back-office, page **Parrainage** : case « Proposer le parrainage » (désactivé par défaut, `features.referral`), réglages (remise du filleul en %, minimum de commande, montant du bon offert au parrain ; par défaut 10 %, 30 €, 5 €) et liste des commandes de filleuls avec le parrain et le bon envoyé.
- Chaque client connecté a son code (ex. `MARIE-K7P2`), visible dans « Mon compte » avec un lien à partager (`/?parrain=CODE`, le code est alors proposé dans le panier). Techniquement, c'est un code promo lié à son compte (`promo_code.referrer_id`), masqué de la page Codes promo et supprimé avec le compte.
- Règles : première commande payée avec cette adresse e-mail, pas son propre code, minimum de commande, un seul code promo par commande. Quand la commande du filleul est payée, le parrain reçoit par e-mail une carte cadeau (`GDA-…`) du montant choisi, valable un an.

## Galets voyageurs

- Back-office, page **Galets voyageurs** : case « Afficher les galets voyageurs sur le site » (désactivé par défaut, `features.travelers`), création des galets (nom, histoire, photo, lieu de départ avec position facultative, date de départ), code unique à 6 caractères, **QR code** et **étiquettes à imprimer** (au dos du galet ou sur une petite carte), découvertes à modérer (photo à valider, découverte à masquer ou supprimer). Pastille du menu : photos à valider ; e-mail à chaque découverte.
- Site : page `/galets-voyageurs` (`/en/travelling-pebbles`) avec la règle du jeu, la carte de tous les voyages et la liste des galets ; page d'un galet `/galet-voyageur/{code}` (lien du QR code) avec son histoire, sa carte, les kilomètres parcourus (à vol d'oiseau), le carnet de voyage et le formulaire « J'ai trouvé ce galet » (prénom, lieu, position du téléphone facultative et arrondie à ~1 km, petit mot, photo facultative publiée après validation).
- Carte : Leaflet et fonds OpenStreetMap, chargés seulement sur ces pages.
- API : `GET /api/travelers`, `GET /api/travelers/{code}`, `POST /api/travelers/{code}/sightings` (public, multipart) ; `GET|POST /api/admin/travelers`, `PUT|DELETE /api/admin/travelers/{id}`, `GET /api/admin/travelers/sightings`, `PATCH|DELETE /api/admin/travelers/sightings/{id}` (admin).

## Certificats d'authenticité

- Back-office, page **Certificats** : case « Délivrer des certificats d'authenticité » (désactivé par défaut, `features.certificates`), réglages (technique indiquée par défaut, signature), liste avec recherche, modification (histoire de la pièce, technique, propriétaire, annulation), **carte à imprimer** avec QR code pour le colis, et création des certificats d'une commande déjà payée.
- Un certificat par pièce vendue, créé automatiquement au paiement : numéro `2026-0042`, code de vérification à 8 caractères, nom et photo de la pièce, personnalisation, propriétaire (prénom et initiale), date. Lien dans l'e-mail d'expédition et dans « Mon compte ».
- Page publique `/certificat/{code}` (`/en/certificate/{code}`), imprimable, qui permet à quiconque de vérifier l'authenticité d'une pièce.
- API : `GET /api/certificates/{code}` (public), `GET /api/auth/me/certificates` (client) ; `GET /api/admin/certificates`, `PUT /api/admin/certificates/{id}`, `POST /api/admin/certificates/issue` (admin).

## Trouveur de cadeau

Activable dans le back-office (`features.giftFinder`, désactivé par défaut). Les questions sont dans le contenu du site (`giftFinder` de `SiteContent` : 1 à 5 questions, 2 à 8 réponses chacune ; chaque réponse est reliée à des catégories et/ou à des mots-clés), plus deux questions intégrées facultatives : le budget et la personnalisation au prénom.

- `POST /api/gift-finder` `{ picks: [indice | null…], budget: 'u15'|'15-30'|'30-50'|'50+'|null, personalized: bool }` → `{ enabled, fallback, data: [produits] }`.
- Calcul (`GiftFinderService`) : seules les pièces publiées et en stock, dans le budget (prix personnalisation comprise) ; par réponse choisie, +3 si la catégorie est reliée, +2 pour le premier mot-clé trouvé au début d'un mot du nom, de la description ou de la catégorie (+1 par mot-clé suivant, 2 au plus). Les 6 meilleures. Aucune pièce ne marque de point : `fallback: true` et les dernières créations du budget.
- Aucune table : pas de migration.

## Carnet de suivi

Activable dans le back-office (`features.progress`, désactivé par défaut). Journal de fabrication d'une commande payée (`CMD-…`) ou d'un devis (`DEV-…`) : des étapes (esquisse, peinture, Posca, vernis, prêt à partir, petit mot) avec une photo et/ou un message.

- Tables `progress_book` (un carnet par commande ou devis, lien secret `token`) et `progress_entry` (migration `Version20261219160000`). Photos dans `public/uploads/progress` (réduites, sans position GPS).
- Le carnet est créé à la première étape et disparaît quand sa dernière étape est supprimée.
- Client : `GET /api/progress/{token}` (page `/carnet/{token}`, non référencée), `GET /api/auth/me/progress` (« Mon compte » : commandes du compte, devis si l'e-mail est vérifié). E-mail « Des nouvelles de l'atelier » à chaque étape si l'admin coche « Prévenir le client ».
- Certificat d'authenticité : `GET /api/certificates/{code}` renvoie `makingOf` (photos du carnet de la commande : étape, image, date ; sans les petits mots ; vide si le certificat est annulé ou les carnets désactivés).
- Back-office : `GET /api/admin/progress`, `GET /api/admin/progress/lookup?ref=CMD-1042`, `POST /api/admin/progress/entries` (multipart : ref, step, message, notify, photo), `PUT|DELETE /api/admin/progress/entries/{id}`, `POST /api/admin/progress/entries/{id}/notify`, `PUT /api/admin/progress/{id}` (titre).

## Galet mystère

Activable dans le back-office (`features.mystery`, désactivé par défaut). Un produit coché « Galet mystère » (`product.mystery`, migration `Version20261219220000`) demande au client de choisir un **thème** parmi ceux du back-office (`mystery.themes` de `SiteContent`), et éventuellement une **précision** (150 caractères, si `mystery.askNote`). Le motif est une surprise.

- Commande : `items[].custom.theme` (nom français ou anglais d'un thème ; enregistré en français) et `custom.note` ; résumé « Thème mystère : … · Précision : … ». Pas de supplément.
- Option désactivée : les galets mystère disparaissent du catalogue pour les visiteurs (liste, fiche, produits associés, trouveur de cadeau) et ne peuvent plus être commandés. Ils restent visibles dans le back-office.
- Certificat d'authenticité : le thème y figure, jamais la précision du client.

## Rappel des dates importantes

Activable dans le back-office (`features.reminders`, désactivé par défaut). Dans « Mon compte » (onglet « Mes dates »), le client note jusqu'à 20 dates annuelles (« Anniversaire de Julie », 12 mars) et choisit quand être prévenu (3, 7, 14, 21 ou 30 jours avant).

- Table `date_reminder` (migration `Version20261219230000`), supprimée avec le compte ; incluse dans l'export des données.
- `GET|POST /api/auth/me/reminders`, `PUT|DELETE /api/auth/me/reminders/{id}` ; back-office : `GET /api/admin/reminders` (chiffres), `POST /api/admin/reminders/test` (e-mail de test à l'admin).
- **Tâche cron quotidienne indispensable** : `15 9 * * * cd ~/dab.api && php bin/console app:send-date-reminders --env=prod` (`--dry-run` pour voir sans envoyer). L'e-mail part une fois par an et par date, entre « N jours avant » et la veille (un jour manqué est rattrapé). Lien vers le trouveur de cadeau s'il est activé, sinon vers la boutique, et vers la carte cadeau.
- 29 février : rappel le 28 les années non bissextiles.

## Rétractation en ligne (« Renoncer au contrat ici »)

Obligatoire depuis le 19 juin 2026 (articles L.221-21 et D.221-5 du Code de la consommation). Lien « Renoncer au contrat ici » dans le pied de page de toutes les pages, vers `/retractation` (anglais `/en/withdrawal`), **sans compte**.

- Deux étapes : le client saisit prénom, nom, e-mail (pour l'accusé de réception), numéro de commande, articles concernés (vide = toute la commande) et un message facultatif, puis vérifie et clique sur « Confirmer la rétractation ».
- `POST /api/withdrawals` (limité comme le formulaire de contact, champ piège `website`) : la déclaration est enregistrée dans `withdrawal_declaration` (migration `Version20261220210000`) avec la date et l'heure d'envoi, **même si la commande n'est pas retrouvée** (numéro et e-mail concordants : elle est reliée à la commande). Accusé de réception au client (contenu de la déclaration, date et heure) et alerte à la boutique (`CONTACT_EMAIL`).
- Back-office « Rétractations » : `GET /api/admin/withdrawals?status=new|handled`, `PATCH /api/admin/withdrawals/{id}` `{ handled }` ; pastille du menu `withdrawals`.

## Galet du mois

Activable dans le back-office (`features.monthlyPebble`, désactivé par défaut). Une pièce par mois (`monthly_pebble`, migration `Version20261220220000`), avec un titre et son histoire (fr / en) ; les mois se programment à l'avance.

- `GET /api/pebble-of-the-month` : la pièce du mois en cours (heure de Paris), si elle est publiée ; affichée sur l'accueil (compte à rebours jusqu'à la fin du mois) et sur sa fiche produit. Elle disparaît d'elle-même le mois suivant.
- Back-office : `GET|POST /api/admin/pebble-of-the-month`, `PUT|DELETE /api/admin/pebble-of-the-month/{id}` (un seul galet par mois).

### Galets voyageurs : position d'après le lieu

Si la personne ne partage pas la position de son téléphone (ou si l'admin ne saisit pas les coordonnées du départ), la position approximative de la ville ou du lieu indiqué est retrouvée avec Nominatim (OpenStreetMap), arrondie à ~1 km et mise en cache 30 jours (`App\Service\Geocoder`, désactivé en test). Pour les galets et découvertes déjà enregistrés sans position : `php bin/console app:travelers:locate --env=prod` (une fois).

### Galets voyageurs : prochaine étape annoncée

Le formulaire « J'ai trouvé ce galet » propose « Où allez-vous le redéposer ? » (facultatif, 120 caractères ; migration `Version20261220230000`). Le lieu est situé approximativement (Nominatim) ; la prochaine étape de la **dernière** découverte (`nextStop` dans les données du galet) s'affiche sur la page du galet et en pointillés clairs sur les cartes.

## Simulation de fresque

Activable dans le back-office (`features.muralSimulator`, désactivé par défaut ; il faut au moins un motif). Sur la page Devis, le client place un motif (`muralSimulator.motifs` de `SiteContent` : images envoyées par `/api/uploads`, idéalement PNG transparents) sur la photo de son mur, dans le navigateur (canvas : déplacer, taille, inclinaison, intensité). Sa photo n'est pas envoyée par la simulation : seule l'image finale l'est, s'il la joint.

- Les motifs sont servis par `GET /api/mural-motifs/{index}` (fichier de `public/uploads`) pour recevoir les en-têtes CORS : sans eux, le navigateur refuserait d'exporter l'image composée.
- Demande de devis : champ de fichier `simulation` (en plus des 4 photos), enregistré dans `quote_request.simulation` (migration `Version20261221130000`), affiché dans le back-office et dans l'e-mail à la boutique, supprimé avec la demande.

## Galet message

Activable dans le back-office (`features.giftMessages`, désactivé par défaut ; réglages `giftMessages` de `SiteContent` : `voice`, `maxSeconds` 15 à 180, `intro`/`introEn`). Après le paiement, l'acheteur écrit un message (1000 caractères) et/ou enregistre un vocal pour la personne qui reçoit le galet ; une carte avec un QR code (`/message/{token}`) est glissée dans le colis. Un message par commande (`gift_message`, migration `Version20261221200000`).

- **Rédaction sans compte** : `/message/ecrire/{CMD-…}/{clé}` côté React, `GET|POST|DELETE /api/gift-messages/compose/{ref}/{clé}` côté API. La clé est un HMAC de l'id de commande avec `kernel.secret` (rien à stocker) : le lien est donné par `GET /api/payments/checkout/{session}` (champ `giftMessage`), dans l'e-mail de confirmation du paiement et dans `GET /api/auth/me/orders`. Modifiable jusqu'à l'expédition (`shippedAt`) ; commandes payées, non remboursées, hors ateliers.
- **Vocal** : multipart `audio` (6 Mo au plus ; WebM/Opus, MP4/AAC, Ogg, MP3, WAV), rangé **hors du dossier public** dans `var/gift-messages/` (nom aléatoire) et servi par `GET /api/gift-messages/{token}/audio` (`BinaryFileResponse` : lecture par plages, indispensable sur iPhone). Le dossier `var/` n'est pas dans Git : il est conservé par `git pull`, mais pensez-y en cas de déménagement du serveur.
- **Destinataire** : `GET /api/gift-messages/{token}` (les ouvertures ne sont comptées qu'après l'expédition : un essai de la carte avant l'envoi ne compte pas) et `POST …/thanks` `{ text, name }` → e-mail à l'acheteur, 3 fois au plus, texte non conservé (limiteur `contact`). Le message reste lisible si l'option est désactivée ensuite.
- **Back-office** : `GET /api/admin/gift-messages` et `giftMessage` dans les commandes, **sans le contenu** (texte/vocal présents, ouvert ou non) ; la carte s'imprime depuis la commande ou la page « Galets messages ».
- **Conservation** : `app:purge-data` supprime les messages (et leurs vocaux) écrits il y a plus de 24 mois (`--gift-messages-months`).
- Limiteur `gift_message` (60 requêtes / 10 min par adresse IP) sur la page de rédaction.

## Ma collection (badges)

Activable dans le back-office (`features.collection`, désactivé par défaut ; réglages `collection` de `SiteContent` : `rewards.collector` / `rewards.bigCollector` en euros, 0 = aucun bon, et `disabled` = badges masqués). Onglet « Ma collection » de Mon compte : `GET /api/auth/me/collection` (vitrine des galets achetés avec certificats et carnet de suivi, badges avec progression).

- **Badges** : liste et objectifs dans `CollectionService::BADGES` (libellés dans les traductions React `collection.badge.<id>`). Ils se calculent à partir des commandes payées et de l'activité (avis et photos publiés, parrainage, galet message, carte cadeau achetée, atelier, acompte de fresque) ; un badge lié à une option éteinte est masqué. Les badges obtenus sont enregistrés dans `user_badge` (migration `Version20261221220000`) : date, « Nouveau ! » jusqu'à l'ouverture de la collection, bon offert.
- **Bons d'achat** : au paiement (`PaymentService` → `CollectionService::onOrderPaid`), seulement si **cette commande** fait franchir le palier récompensé (5 ou 10 galets) ; carte cadeau d'un an créée et envoyée par e-mail (`sendCollectionReward`). Rien de rétroactif.
- **Back-office** : `GET /api/admin/collection` (clients par badge, derniers bons).
- **Rattrapage** : `php bin/console app:collection:sync --env=prod` enregistre les badges déjà mérités par les clients existants (sans bon ni e-mail), à lancer une fois après l'activation.

## Vote du prochain motif

Activable dans le back-office (`features.polls`, désactivé par défaut). Tables `poll`, `poll_option`, `poll_vote` (migration `Version20261221230000`). Bloc d'accueil `poll` (ordre réglable dans Site → Page d'accueil).

- **Public** : `GET /api/polls?voter=<clé>` (vote en cours, ou dernier résultat pendant 45 jours, et votes passés), `POST /api/polls/{id}/vote` `{ option, voter }`, `POST /api/polls/{id}/subscribe` `{ voter, email, consent }`. Les résultats restent cachés tant que ce navigateur n'a pas voté ; le gagnant est annoncé à la date de fin.
- **Un vote par navigateur** : clé aléatoire gardée par le navigateur (seule son empreinte SHA-256 est stockée), et `PollService::MAX_PER_IP` (5) votes au plus par connexion (empreinte HMAC de l'IP, jamais l'IP elle-même). Limiteur `poll_vote`. Un client connecté qui vote gagne le badge « Juré » (Ma collection).
- **Back-office** : `GET|POST /api/admin/polls`, `PUT|DELETE /api/admin/polls/{id}` (2 à 4 esquisses ; une esquisse qui a des voix ne peut pas être retirée), `POST /api/admin/polls/{id}/announce` `{ productId }` : relie le galet gagnant et prévient une fois les votants inscrits (`sendPollWinner`), puis efface leurs e-mails.
- **Conservation** : `app:purge-data` efface les empreintes de connexion (et e-mails restants) des votes terminés depuis plus de 6 mois (`--poll-months`) ; les votes restent comptés, anonymes.
