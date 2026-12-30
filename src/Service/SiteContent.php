<?php

namespace App\Service;

use App\Entity\Setting;
use App\Repository\ProductRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraints as Assert;

// Contenu éditable du site (page d'accueil, pied de page, slider) : même structure que `content` du store React.
final class SiteContent
{
    /** Blocs de la page d'accueil que l'admin peut ordonner et masquer */
    public const HOME_SECTIONS = ['pebbleOfMonth', 'latest', 'poll', 'hiddenPebble', 'ricochet', 'giftFinder', 'paintStory', 'photos', 'reviews', 'travelers', 'trust', 'nextMarket', 'band'];

    public const DEFAULTS = [
        'hero' => [
            'title' => 'Des paysages de mer peints sur pierre, des murs qui prennent vie.',
            'text' => 'Chaque galet est peint à la main et verni, chaque fresque est pensée pour votre mur. Choisissez une pièce unique ou demandez la vôtre.',
            'primaryLabel' => 'Voir la boutique', 'primaryTo' => '/produits',
            'secondaryLabel' => 'Demander une fresque', 'secondaryTo' => '/devis',
        ],
        'marquee' => ['Peinture sur galet', 'Fresque murale', 'Boutique en ligne'],
        'story' => [
            ['title' => 'Le galet nu', 'text' => 'Je choisis une pierre sur la plage. Sa forme décide du paysage.'],
            ['title' => 'La mer prend forme', 'text' => 'À l’acrylique, couche après couche, la vague et l’horizon apparaissent.'],
            ['title' => 'Le vernis', 'text' => 'Un vernis brillant protège la peinture. Votre galet est prêt à vivre chez vous.'],
        ],
        // Galet de l'accueil : « animation » (galet qui se peint au scroll) ou « photos » (une photo par étape, dans la même forme de galet)
        'storyView' => ['mode' => 'animation', 'images' => ['', '', '']],
        // Fonctionnalités activables : demandes de devis (page « Demander un devis », boutons et formulaire)
        // workshops : ateliers de peinture (page /ateliers, réservations) ; activés par défaut, comme avant cette option
        'features' => ['quotes' => true, 'workshops' => true, 'realisations' => true, 'agenda' => false, 'blog' => false, 'customerPhotos' => false, 'referral' => false, 'travelers' => false, 'certificates' => false, 'giftFinder' => false, 'progress' => false, 'mystery' => false, 'reminders' => false, 'monthlyPebble' => false, 'muralSimulator' => false, 'giftMessages' => false, 'collection' => false, 'polls' => false, 'vacation' => false,
            'animations' => true, 'seasonal' => false, 'realSize' => true, 'colorFilter' => true, 'showcase' => true, 'reviewsAutoplay' => true,
            'stickyBuy' => true, 'recentlyViewed' => true, 'heroInteractive' => true, 'quickView' => true, 'ricochet' => true, 'hiddenPebble' => false, 'ricochetChallenge' => false, 'colorMatch' => true, 'staging' => true, 'mandala' => true, 'coloring' => true, 'nameStones' => true],
        // Certificats d'authenticité : technique indiquée par défaut et signature (prénom de l'artiste)
        // Trouveur de cadeau : questions (réponses reliées à des catégories et/ou à des mots-clés cherchés dans les fiches produits), budget, personnalisation
        'giftFinder' => [
            'title' => 'Trouver le cadeau idéal', 'titleEn' => 'Find the perfect gift',
            'intro' => 'Quelques questions, et je vous propose les galets qui feront plaisir.', 'introEn' => 'A few questions, and I will suggest the pebbles that will delight them.',
            'askBudget' => true, 'askPersonalized' => true,
            'questions' => [
                ['label' => 'Pour qui est ce cadeau ?', 'labelEn' => 'Who is the gift for?', 'answers' => [
                    ['label' => 'Un enfant', 'labelEn' => 'A child', 'emoji' => '🧒', 'categories' => [], 'keywords' => 'enfant, licorne, dinosaure, animal, prénom'],
                    ['label' => 'Une maman, une mamie', 'labelEn' => 'A mum or grandma', 'emoji' => '💐', 'categories' => [], 'keywords' => 'maman, mamie, fleur, cœur'],
                    ['label' => 'Un papa, un papi', 'labelEn' => 'A dad or grandpa', 'emoji' => '🧔', 'categories' => [], 'keywords' => 'papa, papi, mer, bateau, nature'],
                    ['label' => 'Un couple', 'labelEn' => 'A couple', 'emoji' => '💑', 'categories' => [], 'keywords' => 'amour, cœur, couple, mariage'],
                    ['label' => 'Un ou une amie', 'labelEn' => 'A friend', 'emoji' => '🤝', 'categories' => [], 'keywords' => 'ami, amitié, humour, message'],
                    ['label' => 'Une maîtresse, un collègue', 'labelEn' => 'A teacher or colleague', 'emoji' => '🍎', 'categories' => [], 'keywords' => 'maîtresse, merci, école, bureau'],
                    ['label' => 'Moi-même !', 'labelEn' => 'Myself!', 'emoji' => '😊', 'categories' => [], 'keywords' => ''],
                ]],
                ['label' => 'Pour quelle occasion ?', 'labelEn' => 'What is the occasion?', 'answers' => [
                    ['label' => 'Un anniversaire', 'labelEn' => 'A birthday', 'emoji' => '🎂', 'categories' => [], 'keywords' => 'anniversaire, prénom, fête'],
                    ['label' => 'Noël', 'labelEn' => 'Christmas', 'emoji' => '🎄', 'categories' => [], 'keywords' => 'noël, sapin, hiver, renne, neige'],
                    ['label' => 'Une naissance', 'labelEn' => 'A new baby', 'emoji' => '👶', 'categories' => [], 'keywords' => 'naissance, bébé, prénom'],
                    ['label' => 'Un mariage', 'labelEn' => 'A wedding', 'emoji' => '💍', 'categories' => [], 'keywords' => 'mariage, amour, cœur'],
                    ['label' => 'Fête des mères ou des pères', 'labelEn' => 'Mother’s or Father’s Day', 'emoji' => '💝', 'categories' => [], 'keywords' => 'maman, papa, mamie, papi, fête'],
                    ['label' => 'Dire merci', 'labelEn' => 'To say thank you', 'emoji' => '🙏', 'categories' => [], 'keywords' => 'merci, maîtresse'],
                    ['label' => 'Juste pour faire plaisir', 'labelEn' => 'Just because', 'emoji' => '✨', 'categories' => [], 'keywords' => ''],
                ]],
                ['label' => 'Qu’est-ce qui lui plaît ?', 'labelEn' => 'What do they love?', 'answers' => [
                    ['label' => 'Les animaux', 'labelEn' => 'Animals', 'emoji' => '🦊', 'categories' => [], 'keywords' => 'animal, chat, chien, renard, hibou, oiseau, coccinelle'],
                    ['label' => 'Les fleurs et la nature', 'labelEn' => 'Flowers and nature', 'emoji' => '🌸', 'categories' => [], 'keywords' => 'fleur, feuille, arbre, nature, papillon'],
                    ['label' => 'La mer', 'labelEn' => 'The seaside', 'emoji' => '🌊', 'categories' => [], 'keywords' => 'mer, plage, poisson, bateau, coquillage, phare'],
                    ['label' => 'Les mandalas et motifs', 'labelEn' => 'Mandalas and patterns', 'emoji' => '🌀', 'categories' => [], 'keywords' => 'mandala, motif, zen, géométrique'],
                    ['label' => 'Les messages et l’humour', 'labelEn' => 'Messages and humour', 'emoji' => '💬', 'categories' => [], 'keywords' => 'message, texte, citation, humour'],
                    ['label' => 'Les couleurs vives', 'labelEn' => 'Bright colours', 'emoji' => '🌈', 'categories' => [], 'keywords' => 'couleur, arc-en-ciel, coloré, vif'],
                ]],
            ],
        ],
        // Galet mystère : thèmes proposés sur la fiche des produits « mystère », texte d'explication, précision libre du client
        'mystery' => [
            'intro' => 'Choisissez un thème, je peins votre galet selon mon inspiration du moment : vous découvrez le motif en ouvrant le colis !',
            'introEn' => 'Pick a theme and I will paint your pebble as inspiration strikes: you discover the design when you open the parcel!',
            'askNote' => true,
            'themes' => [
                ['label' => 'Animaux', 'labelEn' => 'Animals', 'emoji' => '🦊'],
                ['label' => 'Fleurs et nature', 'labelEn' => 'Flowers and nature', 'emoji' => '🌸'],
                ['label' => 'La mer', 'labelEn' => 'The seaside', 'emoji' => '🌊'],
                ['label' => 'Mandalas', 'labelEn' => 'Mandalas', 'emoji' => '🌀'],
                ['label' => 'Noël et hiver', 'labelEn' => 'Christmas and winter', 'emoji' => '🎄'],
                ['label' => 'Surprise totale', 'labelEn' => 'Total surprise', 'emoji' => '✨'],
            ],
        ],
        // Rappel des dates importantes : petit mot ajouté à l'e-mail de rappel
        'reminders' => [
            'intro' => 'Un galet peint à la main, c’est un cadeau unique qui se garde toute une vie. Je vous ai préparé quelques idées pour faire plaisir.',
            'introEn' => 'A hand-painted pebble is a unique gift to keep for a lifetime. Here are a few ideas to delight them.',
        ],
        // Page d'accueil : ordre et affichage des blocs sous le grand titre (le bandeau d'annonce, le slider, le titre et les mots qui défilent restent en haut)
        'homeSections' => [
            ['id' => 'pebbleOfMonth', 'visible' => true],
            ['id' => 'latest', 'visible' => true],
            ['id' => 'poll', 'visible' => true],
            ['id' => 'hiddenPebble', 'visible' => true],
            ['id' => 'ricochet', 'visible' => true],
            ['id' => 'giftFinder', 'visible' => true],
            ['id' => 'paintStory', 'visible' => true],
            ['id' => 'photos', 'visible' => true],
            ['id' => 'reviews', 'visible' => true],
            ['id' => 'travelers', 'visible' => true],
            ['id' => 'trust', 'visible' => true],
            ['id' => 'nextMarket', 'visible' => true],
            ['id' => 'band', 'visible' => true],
        ],
        // Simulation de fresque (page Devis) : motifs que le client place sur la photo de son mur
        'muralSimulator' => [
            'intro' => 'Envoyez une photo de votre mur, choisissez un motif et placez-le où vous voulez : vous voyez tout de suite ce que ça donnerait chez vous !',
            'introEn' => 'Upload a photo of your wall, choose a design and place it where you like: you instantly see what it would look like at home!',
            'motifs' => [],
        ],
        // Référencement : description de l'accueil dans les résultats de Google (vide : texte par défaut du site)
        'seo' => ['description' => '', 'descriptionEn' => ''],
        // Ma collection : bons d'achat offerts aux paliers (en euros, 0 = aucun) et badges masqués
        'collection' => ['rewards' => ['collector' => 0, 'bigCollector' => 0], 'disabled' => []],
        // Galet message : message écrit et/ou vocal laissé par l'acheteur, carte avec QR code dans le colis
        'giftMessages' => [
            'voice' => true,
            'maxSeconds' => 60,
            'intro' => 'Glissez dans le colis une carte avec un QR code : en la scannant, la personne qui reçoit le galet découvre votre message, écrit ou vocal.',
            'introEn' => 'We slip a card with a QR code into the parcel: by scanning it, the person receiving the pebble discovers your message, written or spoken.',
        ],
        'certificate' => ['technique' => 'Peint à la main à l’acrylique, détails au feutre Posca, vernis de protection.', 'signature' => 'Ambre'],
        // Parrainage : remise du filleul (%) sur sa première commande dès un minimum d'achat (€), bon d'achat offert au parrain (€)
        'referral' => ['percent' => 10, 'minOrder' => 30, 'reward' => 5], // agenda : page « Agenda » et encart « Prochain marché » de l'accueil
        // Emballage cadeau : option au panier (prix en euros, TTC) avec petit message joint
        'giftWrap' => ['enabled' => false, 'price' => 3.0],
        // Remise automatique selon le nombre de pièces au panier (pourcentage sur les articles) : le palier le plus haut atteint s'applique
        'bundles' => ['enabled' => false, 'tiers' => [['minQty' => 3, 'percent' => 10], ['minQty' => 5, 'percent' => 15]]],
        // Bandeau de réassurance (accueil) et liste courte (fiche produit) : 4 éléments ; un titre vide masque l'élément
        'trust' => [
            'enabled' => true,
            'items' => [
                ['icon' => 'hand', 'title' => 'Peint à la main', 'text' => 'Chaque pièce est unique', 'titleEn' => 'Hand-painted', 'textEn' => 'Every piece is unique'],
                ['icon' => 'varnish', 'title' => 'Vernis protecteur', 'text' => 'Une peinture faite pour durer', 'titleEn' => 'Protective varnish', 'textEn' => 'Paint made to last'],
                ['icon' => 'ship', 'title' => 'Expédition soignée', 'text' => 'Colis protégé, suivi par e-mail', 'titleEn' => 'Careful shipping', 'textEn' => 'Protected parcel, tracked by e-mail'],
                ['icon' => 'pay', 'title' => 'Paiement sécurisé', 'text' => 'Par carte, via Stripe', 'titleEn' => 'Secure payment', 'textEn' => 'By card, through Stripe'],
            ],
        ],
        // Page « À propos » : masquée tant qu'elle n'est pas activée dans le back-office (texte de départ à personnaliser avec votre histoire)
        // Message temporaire en haut de l'accueil (Noël, Saint-Valentin…), affiché seulement s'il est activé,
        // et entre les dates de début et de fin si elles sont renseignées (AAAA-MM-JJ, heure de Paris)
        // Mode vacances (option « vacation ») : dates de fermeture AAAA-MM-JJ (heure de Paris, incluses), bandeau annoncé
        // « announceDays » jours avant ; mode « delay » = commandes possibles, expédiées au retour ; « pause » = panier en pause
        // Touche de saison : « auto » = selon la date, sinon saison imposée (winter, spring, autumn)
        // Défi ricochets du mois (option « ricochetChallenge ») : gagnants du mois, bon en euros, minimum d'articles, validité, lancers comptés par jour
        'ricochetChallenge' => ['winners' => 1, 'amount' => 10, 'minOrder' => 25, 'validDays' => 30, 'dailyThrows' => 10],
        // « Mon mandala unique » : produits (tailles) qui se commandent avec un mandala depuis sa page
        'mandalaProducts' => [],
        // « Mon prénom en galets » : produits (tailles) vendus au galet, commandés depuis sa page
        'letterProducts' => [],
        'seasonMode' => 'auto',
        // Galet caché (option « hiddenPebble ») : gagnants par semaine, bon en euros, minimum d'articles en euros, validité en jours,
        // page imposée (« auto » = tirée au sort chaque semaine)
        'hiddenPebble' => ['winners' => 5, 'amount' => 5, 'minOrder' => 25, 'validDays' => 30, 'page' => 'auto'],
        'vacation' => ['from' => '', 'to' => '', 'mode' => 'delay', 'announceDays' => 7, 'message' => '', 'messageEn' => ''],
        'announcement' => [
            'enabled' => false,
            'theme' => 'christmas',
            'title' => 'Bientôt Noël !',
            'text' => 'Découvrez nos galets spéciaux fêtes : de jolis cadeaux uniques, peints à la main.',
            'titleEn' => 'Christmas is coming!',
            'textEn' => 'Discover our festive pebbles: lovely unique gifts, hand-painted.',
            'ctaLabel' => 'Découvrir', 'ctaLabelEn' => 'Discover', 'to' => '/produits',
            'startsAt' => '', 'endsAt' => '',
        ],
        'about' => [
            'enabled' => false,
            'title' => 'À propos', 'lead' => 'Des galets et des murs peints à la main, un par un.',
            'text' => "Chaque galet est peint à la main à l’acrylique, puis verni pour durer. Chaque pièce est unique.\n\nLes fresques murales sont pensées pour votre mur : on échange sur votre projet, puis je peins sur place.",
            'titleEn' => 'About', 'leadEn' => 'Pebbles and walls painted by hand, one at a time.',
            'textEn' => "Every pebble is hand-painted in acrylic, then varnished to last. Every piece is unique.\n\nMurals are designed for your wall: we talk about your project, then I paint on site.",
            'image' => '', 'signature' => '',
        ],
        'slider' => ['enabled' => true, 'mode' => 'auto', 'count' => 5, 'delay' => 5, 'productIds' => []],
        'latest' => ['title' => 'Les dernières créations', 'count' => 3],
        // Zoom des photos sur la fiche produit : loupe à la souris (on/off, grossissement) et grossissement en plein écran
        'zoom' => ['lens' => true, 'lensLevel' => 2.5, 'fullLevel' => 2.5],
        'blocks' => [
            ['title' => 'Peinture sur galet', 'text' => 'Des galets ramassés, peints à l’acrylique, vernis pour durer. Chacun est unique.', 'cta' => 'Voir les galets', 'to' => '/produits?categorie=galets'],
            ['title' => 'Fresque murale', 'text' => 'Intérieur ou extérieur : on échange sur votre projet, puis je peins sur place.', 'cta' => 'Demander un devis', 'to' => '/devis'],
        ],
        'contact' => [
            'title' => 'Contactez-nous',
            'text' => 'Une question sur un galet, une commande sur mesure ou une fresque ? Écrivez-nous, nous répondons en général sous 48 h ouvrées.',
            'email' => 'contact@dab-boutique.fr',
            'instagram' => 'https://www.instagram.com/piloute_s/',
        ],
        // Informations légales : à compléter dans le back-office, elles alimentent mentions légales, confidentialité et CGV
        'legal' => [
            'company' => '', 'status' => '', 'siret' => '', 'address' => '', 'email' => '', 'phone' => '', 'publisher' => '',
            'host' => '', 'hostAddress' => '', 'mediator' => '',
            'vatNote' => 'Les prix sont indiqués en euros, toutes taxes comprises (TTC).',
            'deliveryDelay' => '1 à 2 semaines après la commande pour les galets en stock',
            'shippingTerms' => 'Les frais de livraison sont indiqués avant la validation de la commande.',
        ],
        // Page d'attente « Bientôt disponible » : quand `enabled` est vrai, les visiteurs ne voient que cette page (l'administrateur connecté voit le site)
        'comingSoon' => [
            'enabled' => false,
            'title' => 'Bientôt disponible',
            'text' => 'La boutique de galets peints à la main et de décoration murale ouvre très prochainement. Revenez nous voir !',
            'date' => '',         // date d'ouverture facultative (AAAA-MM-JJ), affichée sur la page
            'autoOpen' => false,  // vrai : le site s'ouvre tout seul à cette date
        ],
        'footer' => ['text' => 'Les galets d’Ambre – Peinture sur galets & décoration murale'],
    ];

    private const KEY = 'content';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ApiValidator $validator,
        private readonly ProductRepository $products,
    ) {
    }

    /** Contenu enregistré, complété par les valeurs par défaut (fusion de premier niveau, comme le store React). */
    public function get(): array
    {
        $saved = $this->em->find(Setting::class, self::KEY)?->getValue() ?? [];

        $content = array_replace(self::DEFAULTS, $saved);
        // Options ajoutées au fil des versions : complétées avec leur valeur par défaut si le contenu enregistré ne les a pas encore
        $content['features'] = array_replace(self::DEFAULTS['features'], \is_array($saved['features'] ?? null) ? $saved['features'] : []);

        return $content;
    }

    /**
     * Mode vacances aujourd'hui (heure de Paris) :
     * state = off | upcoming (bandeau d'annonce) | closed (atelier fermé) ; pause = commandes de galets refusées en ce moment.
     *
     * @return array{state: string, from: string, to: string, reopens: string, mode: string, pause: bool}
     */
    /** @return int[] produits vendus au galet depuis « Mon prénom en galets » */
    public function letterProductIds(): array
    {
        return array_values(array_filter(array_map('intval', (array) ($this->get()['letterProducts'] ?? [])), static fn (int $id) => $id > 0));
    }

    /** @return int[] produits qui se commandent avec un mandala (« Mon mandala unique ») */
    public function mandalaProductIds(): array
    {
        return array_values(array_filter(array_map('intval', (array) ($this->get()['mandalaProducts'] ?? [])), static fn (int $id) => $id > 0));
    }

    public function vacation(?\DateTimeImmutable $now = null): array
    {
        $c = $this->get();
        $v = array_replace(self::DEFAULTS['vacation'], \is_array($c['vacation'] ?? null) ? $c['vacation'] : []);
        $off = ['state' => 'off', 'from' => $v['from'], 'to' => $v['to'], 'reopens' => '', 'mode' => $v['mode'], 'pause' => false];
        if (empty($c['features']['vacation']) || $v['from'] === '' || $v['to'] === '' || $v['to'] < $v['from']) {
            return $off;
        }
        $paris = new \DateTimeZone('Europe/Paris');
        $today = ($now ?? new \DateTimeImmutable('now'))->setTimezone($paris)->format('Y-m-d');
        $reopens = (new \DateTimeImmutable($v['to'], $paris))->modify('+1 day')->format('Y-m-d');
        $announce = (new \DateTimeImmutable($v['from'], $paris))->modify('-'.(int) $v['announceDays'].' days')->format('Y-m-d');
        if ($today > $v['to'] || $today < $announce) {
            return $off;
        }
        $closed = $today >= $v['from'];

        return ['state' => $closed ? 'closed' : 'upcoming', 'reopens' => $reopens, 'pause' => $closed && $v['mode'] === 'pause'] + $off;
    }

    public function isEnabled(string $feature): bool
    {
        return (bool) ($this->get()['features'][$feature] ?? false);
    }

    /** Prix de l'emballage cadeau en centimes, ou null s'il n'est pas proposé */
    public function giftWrapCents(): ?int
    {
        $g = $this->get()['giftWrap'] ?? [];

        return !empty($g['enabled']) ? (int) round(((float) ($g['price'] ?? 0)) * 100) : null;
    }

    /**
     * Remise « lot » : pourcentage du palier atteint par le nombre de pièces. Sans palier atteint (ou désactivée) : 0.
     * @return array{cents: int, percent: int}
     */
    public function bundleDiscount(int $qty, int $itemsCents): array
    {
        $b = $this->get()['bundles'] ?? [];
        $percent = 0;
        if (!empty($b['enabled'])) {
            foreach ($b['tiers'] ?? [] as $t) {
                if ($qty >= (int) ($t['minQty'] ?? PHP_INT_MAX)) {
                    $percent = max($percent, (int) ($t['percent'] ?? 0));
                }
            }
        }

        return ['cents' => (int) round($itemsCents * $percent / 100), 'percent' => $percent];
    }

    /** @param array<string, mixed> $input clés de premier niveau à remplacer ; les autres sont conservées */
    public function update(array $input): array
    {
        $current = $this->get();
        $content = array_replace($current, $input);
        // Options du site : on ne remplace que celles envoyées (une page qui ne connaît pas encore une option ne la perd pas)
        if (\is_array($input['features'] ?? null)) {
            $content['features'] = array_replace($current['features'], $input['features']);
        }
        $this->validator->check($content, self::constraint());
        $this->store($content);

        return $content;
    }

    public function reset(): array
    {
        $this->store(self::DEFAULTS);

        return self::DEFAULTS;
    }

    /** Réglages du slider avec valeurs par défaut (équivalent de sliderSettings() côté React) */
    public function sliderSettings(?array $content = null): array
    {
        return array_replace(self::DEFAULTS['slider'], ($content ?? $this->get())['slider'] ?? []);
    }

    /** Produits affichés dans le slider (équivalent de pickSliderProducts() côté React) */
    public function sliderProducts(array $settings): array
    {
        if (!$settings['enabled']) {
            return [];
        }
        if ($settings['mode'] === 'manual') {
            $byId = $this->products->findPublishedByIds(array_map('intval', $settings['productIds']));
            $ordered = [];
            foreach ($settings['productIds'] as $id) {
                if (isset($byId[$id])) {
                    $ordered[] = $byId[$id];
                }
            }

            return $ordered;
        }

        return array_slice($this->products->findPublished(), 0, (int) $settings['count']);
    }

    private function store(array $content): void
    {
        $setting = $this->em->find(Setting::class, self::KEY);
        if ($setting === null) {
            $setting = new Setting(self::KEY);
            $this->em->persist($setting);
        }
        $setting->setValue($content);
        $this->em->flush();
    }

    public static function constraint(): Assert\Collection
    {
        $text = fn (int $max) => [
            new Assert\Type('string', message: 'Texte attendu.'),
            new Assert\NotBlank(message: 'Ce champ est obligatoire.'),
            new Assert\Length(max: $max, maxMessage: 'Texte trop long ({{ limit }} caractères maximum).'),
        ];
        $link = [
            new Assert\Type('string', message: 'Texte attendu.'),
            new Assert\Regex(pattern: '~^(/\S*|https?://\S+)$~', message: 'Lien interne (ex. /produits) ou adresse http(s)://…'),
        ];
        $int = fn (int $min, int $max) => [
            new Assert\Type('integer', message: 'Nombre entier attendu.'),
            new Assert\Range(min: $min, max: $max, notInRangeMessage: 'Valeur comprise entre {{ min }} et {{ max }}.'),
        ];
        // Champ texte facultatif (peut rester vide)
        $opt = fn (int $max) => [
            new Assert\Type('string', message: 'Texte attendu.'),
            new Assert\Length(max: $max, maxMessage: 'Texte trop long ({{ limit }} caractères maximum).'),
        ];
        // Messages communs aux Collection. NB : PHP interdit `...$tableau` APRÈS un argument nommé (fields: …), d'où les arguments nommés écrits en toutes lettres.
        $extra = 'Champ inattendu.';
        $missing = 'Champ manquant.';

        return new Assert\Collection(fields: [
            'hero' => new Assert\Collection(fields: [
                'title' => $text(200), 'text' => $text(600),
                'primaryLabel' => $text(60), 'primaryTo' => $link,
                'secondaryLabel' => $text(60), 'secondaryTo' => $link,
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'marquee' => [
                new Assert\Type('array', message: 'Liste attendue.'),
                new Assert\Count(min: 1, max: 6, minMessage: 'Au moins un mot.', maxMessage: '6 mots maximum.'),
                new Assert\All(constraints: $text(60)),
            ],
            'story' => [
                new Assert\Type('array', message: 'Liste attendue.'),
                new Assert\Count(exactly: 3, exactMessage: 'Les 3 étapes sont obligatoires.'),
                new Assert\All(constraints: [new Assert\Collection(fields: ['title' => $text(80), 'text' => $text(300)], extraFieldsMessage: $extra, missingFieldsMessage: $missing)]),
            ],
            'trust' => new Assert\Collection(fields: [
                'enabled' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'items' => [
                    new Assert\Type('array', message: 'Liste attendue.'),
                    new Assert\Count(exactly: 4, exactMessage: 'Les 4 éléments sont attendus (titre vide = masqué).'),
                    new Assert\All(constraints: [new Assert\Collection(fields: [
                        'icon' => new Assert\Choice(choices: ['hand', 'varnish', 'ship', 'pay'], message: 'Icône invalide.'),
                        'title' => $opt(60), 'text' => $opt(120), 'titleEn' => $opt(60), 'textEn' => $opt(120),
                    ], extraFieldsMessage: $extra, missingFieldsMessage: $missing)]),
                ],
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'giftFinder' => new Assert\Collection(fields: [
                'title' => $opt(80), 'titleEn' => $opt(80), 'intro' => $opt(300), 'introEn' => $opt(300),
                'askBudget' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'askPersonalized' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'questions' => new Assert\Sequentially([
                    new Assert\Type('array', message: 'Liste attendue.'),
                    new Assert\Count(min: 1, max: 5, minMessage: 'Au moins une question.', maxMessage: '5 questions au maximum.'),
                    new Assert\All(constraints: [new Assert\Collection(fields: [
                        'label' => $text(120), 'labelEn' => $opt(120),
                        'answers' => new Assert\Sequentially([
                            new Assert\Type('array', message: 'Liste attendue.'),
                            new Assert\Count(min: 2, max: 8, minMessage: 'Au moins 2 réponses par question.', maxMessage: '8 réponses au maximum par question.'),
                            new Assert\All(constraints: [new Assert\Collection(fields: [
                                'label' => $text(60), 'labelEn' => $opt(60), 'emoji' => $opt(16), 'keywords' => $opt(300),
                                'categories' => new Assert\Sequentially([
                                    new Assert\Type('array', message: 'Liste attendue.'),
                                    new Assert\Count(max: 30),
                                    new Assert\All(constraints: [new Assert\Type('string', message: 'Catégorie invalide.')]),
                                ]),
                            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing)]),
                        ]),
                    ], extraFieldsMessage: $extra, missingFieldsMessage: $missing)]),
                ]),
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'mystery' => new Assert\Collection(fields: [
                'intro' => $opt(400), 'introEn' => $opt(400),
                'askNote' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'themes' => new Assert\Sequentially([
                    new Assert\Type('array', message: 'Liste attendue.'),
                    new Assert\Count(min: 1, max: 12, minMessage: 'Au moins un thème.', maxMessage: '12 thèmes au maximum.'),
                    new Assert\All(constraints: [new Assert\Collection(fields: [
                        'label' => $text(40), 'labelEn' => $opt(40), 'emoji' => $opt(16),
                    ], extraFieldsMessage: $extra, missingFieldsMessage: $missing)]),
                ]),
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'reminders' => new Assert\Collection(fields: ['intro' => $opt(500), 'introEn' => $opt(500)], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'homeSections' => new Assert\Sequentially([
                new Assert\Type('array', message: 'Liste attendue.'),
                new Assert\Count(max: 20),
                new Assert\All(constraints: [new Assert\Collection(fields: [
                    'id' => new Assert\Choice(choices: self::HOME_SECTIONS, message: 'Bloc inconnu.'),
                    'visible' => new Assert\Type('bool', message: 'Booléen attendu.'),
                ], extraFieldsMessage: $extra, missingFieldsMessage: $missing)]),
            ]),
            'muralSimulator' => new Assert\Collection(fields: [
                'intro' => $opt(400), 'introEn' => $opt(400),
                'motifs' => new Assert\Sequentially([
                    new Assert\Type('array', message: 'Liste attendue.'),
                    new Assert\Count(max: 16, maxMessage: '16 motifs au maximum.'),
                    new Assert\All(constraints: [new Assert\Collection(fields: [
                        'src' => [new Assert\NotBlank(message: 'Ajoutez l’image du motif.'), new Assert\Length(max: 500), new Assert\Regex(pattern: '~^https?://\S+$~', message: 'Adresse d’image invalide.')],
                        'label' => $opt(60), 'labelEn' => $opt(60),
                    ], extraFieldsMessage: $extra, missingFieldsMessage: $missing)]),
                ]),
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'seo' => new Assert\Collection(fields: ['description' => $opt(200), 'descriptionEn' => $opt(200)], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'collection' => new Assert\Collection(fields: [
                'rewards' => new Assert\Collection(fields: [
                    'collector' => [new Assert\Type(type: ['int', 'float'], message: 'Nombre attendu.'), new Assert\Range(min: 0, max: 100, notInRangeMessage: 'Entre 0 et 100 €.')],
                    'bigCollector' => [new Assert\Type(type: ['int', 'float'], message: 'Nombre attendu.'), new Assert\Range(min: 0, max: 100, notInRangeMessage: 'Entre 0 et 100 €.')],
                ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
                'disabled' => new Assert\Sequentially([
                    new Assert\Type('array', message: 'Liste attendue.'),
                    new Assert\All(constraints: [new Assert\Choice(choices: array_keys(CollectionService::BADGES), message: 'Badge inconnu.')]),
                ]),
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'giftMessages' => new Assert\Collection(fields: [
                'voice' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'maxSeconds' => [new Assert\Type('int', message: 'Nombre entier attendu.'), new Assert\Range(min: 15, max: 180, notInRangeMessage: 'Entre 15 et 180 secondes.')],
                'intro' => $opt(400), 'introEn' => $opt(400),
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'certificate' => new Assert\Collection(fields: [
                'technique' => $opt(400), 'signature' => $opt(60),
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'referral' => new Assert\Collection(fields: [
                'percent' => [new Assert\Type('int', message: 'Nombre entier attendu.'), new Assert\Range(min: 1, max: 50, notInRangeMessage: 'Entre 1 et 50 %.')],
                'minOrder' => [new Assert\Type('numeric', message: 'Montant attendu.'), new Assert\Range(min: 0, max: 500, notInRangeMessage: 'Entre 0 et 500 €.')],
                'reward' => [new Assert\Type('numeric', message: 'Montant attendu.'), new Assert\Range(min: 1, max: 100, notInRangeMessage: 'Entre 1 et 100 €.')],
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'announcement' => new Assert\Collection(fields: [
                'enabled' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'theme' => new Assert\Choice(choices: ['neutral', 'christmas', 'valentine', 'easter', 'mothers', 'summer', 'sale'], message: 'Thème invalide.'),
                'title' => $opt(100), 'text' => $opt(300), 'titleEn' => $opt(100), 'textEn' => $opt(300),
                'ctaLabel' => $opt(40), 'ctaLabelEn' => $opt(40),
                'to' => [new Assert\Type('string', message: 'Texte attendu.'), new Assert\Regex(pattern: '~^(/\S*|https?://\S+)?$~', message: 'Lien interne (ex. /produits) ou adresse http(s)://…')],
                'startsAt' => [new Assert\Type('string', message: 'Texte attendu.'), new Assert\Regex(pattern: '~^(\d{4}-\d{2}-\d{2})?$~', message: 'Date invalide.')],
                'endsAt' => [new Assert\Type('string', message: 'Texte attendu.'), new Assert\Regex(pattern: '~^(\d{4}-\d{2}-\d{2})?$~', message: 'Date invalide.')],
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'about' => new Assert\Collection(fields: [
                'enabled' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'title' => $text(80), 'lead' => $opt(300), 'text' => $opt(5000),
                'titleEn' => $opt(80), 'leadEn' => $opt(300), 'textEn' => $opt(5000),
                'image' => [new Assert\Type('string', message: 'Texte attendu.'), new Assert\Regex(pattern: '~^(https?://\S{1,480})?$~', message: 'Adresse de photo invalide.')],
                'signature' => $opt(80),
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'features' => new Assert\Collection(fields: [
                'quotes' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'workshops' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'realisations' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'agenda' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'blog' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'customerPhotos' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'referral' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'travelers' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'certificates' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'giftFinder' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'progress' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'mystery' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'reminders' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'monthlyPebble' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'muralSimulator' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'giftMessages' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'collection' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'polls' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'vacation' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'animations' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'seasonal' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'realSize' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'colorFilter' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'showcase' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'reviewsAutoplay' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'stickyBuy' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'recentlyViewed' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'heroInteractive' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'quickView' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'ricochet' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'hiddenPebble' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'ricochetChallenge' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'colorMatch' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'staging' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'mandala' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'coloring' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'nameStones' => new Assert\Type('bool', message: 'Booléen attendu.'),
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'hiddenPebble' => new Assert\Collection(fields: [
                'winners' => [new Assert\Type('int', message: 'Nombre entier attendu.'), new Assert\Range(min: 1, max: 50, notInRangeMessage: 'Entre 1 et 50 gagnants.')],
                'amount' => [new Assert\Type('numeric', message: 'Montant attendu.'), new Assert\Range(min: 1, max: 50, notInRangeMessage: 'Entre 1 et 50 €.')],
                'minOrder' => [new Assert\Type('numeric', message: 'Montant attendu.'), new Assert\Range(min: 0, max: 500, notInRangeMessage: 'Entre 0 et 500 €.')],
                'validDays' => [new Assert\Type('int', message: 'Nombre entier attendu.'), new Assert\Range(min: 7, max: 365, notInRangeMessage: 'Entre 7 et 365 jours.')],
                'page' => new Assert\Choice(choices: ['auto', ...\App\Service\HiddenPebbleService::PAGES], message: 'Page inconnue.'),
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'ricochetChallenge' => new Assert\Collection(fields: [
                'winners' => [new Assert\Type('int', message: 'Nombre entier attendu.'), new Assert\Range(min: 1, max: 5, notInRangeMessage: 'Entre 1 et 5 gagnants.')],
                'amount' => [new Assert\Type('numeric', message: 'Montant attendu.'), new Assert\Range(min: 1, max: 100, notInRangeMessage: 'Entre 1 et 100 €.')],
                'minOrder' => [new Assert\Type('numeric', message: 'Montant attendu.'), new Assert\Range(min: 0, max: 500, notInRangeMessage: 'Entre 0 et 500 €.')],
                'validDays' => [new Assert\Type('int', message: 'Nombre entier attendu.'), new Assert\Range(min: 7, max: 365, notInRangeMessage: 'Entre 7 et 365 jours.')],
                'dailyThrows' => [new Assert\Type('int', message: 'Nombre entier attendu.'), new Assert\Range(min: 1, max: 50, notInRangeMessage: 'Entre 1 et 50 lancers.')],
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'mandalaProducts' => [new Assert\Type('array', message: 'Liste attendue.'), new Assert\Count(max: 6, maxMessage: '6 produits au maximum.'),
                new Assert\All([new Assert\Type('int', message: 'Produit invalide.'), new Assert\Positive(message: 'Produit invalide.')])],
            'letterProducts' => [new Assert\Type('array', message: 'Liste attendue.'), new Assert\Count(max: 4, maxMessage: '4 produits au maximum.'),
                new Assert\All([new Assert\Type('int', message: 'Produit invalide.'), new Assert\Positive(message: 'Produit invalide.')])],
            'seasonMode' => new Assert\Choice(choices: ['auto', 'winter', 'spring', 'autumn'], message: 'Saison invalide.'),
            'vacation' => new Assert\Collection(fields: [
                'from' => [new Assert\Type('string', message: 'Texte attendu.'), new Assert\Regex(pattern: '~^(\d{4}-\d{2}-\d{2})?$~', message: 'Date invalide.')],
                'to' => [new Assert\Type('string', message: 'Texte attendu.'), new Assert\Regex(pattern: '~^(\d{4}-\d{2}-\d{2})?$~', message: 'Date invalide.')],
                'mode' => new Assert\Choice(choices: ['delay', 'pause'], message: 'Choix invalide.'),
                'announceDays' => [new Assert\Type('int', message: 'Nombre attendu.'), new Assert\Range(min: 0, max: 30, notInRangeMessage: 'Entre 0 et 30 jours.')],
                'message' => $opt(300), 'messageEn' => $opt(300),
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'giftWrap' => new Assert\Collection(fields: [
                'enabled' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'price' => [
                    new Assert\Type(type: ['int', 'float'], message: 'Nombre attendu.'),
                    new Assert\Range(min: 0, max: 50, notInRangeMessage: 'Prix compris entre {{ min }} et {{ max }} €.'),
                ],
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'bundles' => new Assert\Collection(fields: [
                'enabled' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'tiers' => [
                    new Assert\Type('array', message: 'Liste attendue.'),
                    new Assert\Count(max: 5, maxMessage: '5 paliers au maximum.'),
                    new Assert\All(constraints: [new Assert\Collection(fields: [
                        'minQty' => [new Assert\Type('int', message: 'Nombre entier attendu.'), new Assert\Range(min: 2, max: 50, notInRangeMessage: 'Entre {{ min }} et {{ max }} pièces.')],
                        'percent' => [new Assert\Type('int', message: 'Nombre entier attendu.'), new Assert\Range(min: 1, max: 50, notInRangeMessage: 'Remise de {{ min }} à {{ max }} %.')],
                    ], extraFieldsMessage: $extra, missingFieldsMessage: $missing)]),
                ],
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'storyView' => new Assert\Collection(fields: [
                'mode' => new Assert\Choice(choices: ['animation', 'photos'], message: 'Mode invalide (animation ou photos).'),
                'images' => [
                    new Assert\Type('array', message: 'Liste attendue.'),
                    new Assert\Count(exactly: 3, exactMessage: 'Une photo (ou vide) par étape : 3 au total.'),
                    new Assert\All(constraints: [
                        new Assert\Type('string', message: 'Texte attendu.'),
                        new Assert\Regex(pattern: '~^(https?://\S{1,480})?$~', message: 'Adresse de photo invalide.'),
                    ]),
                ],
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'slider' => new Assert\Collection(fields: [
                'enabled' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'mode' => new Assert\Choice(choices: ['auto', 'manual'], message: 'Mode invalide (auto ou manual).'),
                'count' => $int(1, 8),
                'delay' => $int(3, 10),
                'productIds' => [
                    new Assert\Type('array', message: 'Liste attendue.'),
                    new Assert\Count(max: 30, maxMessage: '30 produits maximum.'),
                    new Assert\All(constraints: [new Assert\Type('integer', message: 'Identifiant de produit attendu.')]),
                ],
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'latest' => new Assert\Collection(fields: ['title' => $text(80), 'count' => $int(1, 6)], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'zoom' => new Assert\Collection(fields: [
                'lens' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'lensLevel' => [
                    new Assert\Type(type: ['int', 'float'], message: 'Nombre attendu.'),
                    new Assert\Range(min: 1.5, max: 5, notInRangeMessage: 'Valeur comprise entre {{ min }} et {{ max }}.'),
                ],
                'fullLevel' => [
                    new Assert\Type(type: ['int', 'float'], message: 'Nombre attendu.'),
                    new Assert\Range(min: 1.5, max: 5, notInRangeMessage: 'Valeur comprise entre {{ min }} et {{ max }}.'),
                ],
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'blocks' => [
                new Assert\Type('array', message: 'Liste attendue.'),
                new Assert\Count(exactly: 2, exactMessage: 'Les 2 blocs sont obligatoires.'),
                new Assert\All(constraints: [new Assert\Collection(fields: [
                    'title' => $text(80), 'text' => $text(300), 'cta' => $text(60), 'to' => $link,
                ], extraFieldsMessage: $extra, missingFieldsMessage: $missing)]),
            ],
            'contact' => new Assert\Collection(fields: [
                'title' => $text(80), 'text' => $text(400),
                'email' => [new Assert\Type('string', message: 'Texte attendu.'), new Assert\NotBlank(message: 'Ce champ est obligatoire.'), new Assert\Email(message: 'Adresse e-mail invalide.')],
                'instagram' => [new Assert\Type('string', message: 'Texte attendu.'), new Assert\Regex(pattern: '~^(https?://\S+)?$~', message: 'Adresse complète (https://…) ou vide.')],
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'legal' => new Assert\Collection(fields: [
                'company' => $opt(160), 'status' => $opt(160), 'siret' => $opt(40), 'address' => $opt(300),
                'email' => [new Assert\Type('string', message: 'Texte attendu.'), new Assert\Email(message: 'Adresse e-mail invalide.')],
                'phone' => $opt(40), 'publisher' => $opt(160), 'host' => $opt(160), 'hostAddress' => $opt(300), 'mediator' => $opt(500),
                'vatNote' => $opt(300), 'deliveryDelay' => $opt(200), 'shippingTerms' => $opt(500),
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'comingSoon' => new Assert\Collection(fields: [
                'enabled' => new Assert\Type('bool', message: 'Booléen attendu.'),
                'title' => $text(80), 'text' => $text(400),
                'date' => [new Assert\Type('string', message: 'Texte attendu.'), new Assert\Regex(pattern: '~^(\d{4}-\d{2}-\d{2})?$~', message: 'Date au format AAAA-MM-JJ, ou vide.')],
                'autoOpen' => new Assert\Type('bool', message: 'Booléen attendu.'),
            ], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
            'footer' => new Assert\Collection(fields: ['text' => $text(160)], extraFieldsMessage: $extra, missingFieldsMessage: $missing),
        ], extraFieldsMessage: $extra, missingFieldsMessage: $missing);
    }
}
