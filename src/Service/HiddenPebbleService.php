<?php

namespace App\Service;

use App\Entity\HiddenPebbleFind;
use App\Entity\Product;
use App\Entity\PromoCode;
use App\Entity\User;
use App\Repository\HiddenPebbleFindRepository;
use App\Repository\ProductRepository;
use App\Repository\PromoCodeRepository;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Galet caché (option « hiddenPebble ») : chaque semaine (du lundi au dimanche, heure de Paris), un mini galet se cache
 * sur une page du site, tirée au sort par le serveur (ou imposée dans le back-office). Les premiers clients connectés qui
 * cliquent dessus reçoivent un bon d'achat à usage unique (montant fixe, minimum d'articles, validité limitée).
 *
 * Le tirage dépend de la semaine et du secret de l'application : il est stable toute la semaine, et le code du site ne
 * contient pas la réponse. L'indice (page, ou initiale du galet pour une fiche produit) est public : le jeu consiste à
 * repérer le galet sur la page.
 */
class HiddenPebbleService
{
    /** Pages possibles (clés des routes du site) */
    public const PAGES = ['home', 'shop', 'product', 'faq', 'contact', 'giftCard', 'gallery', 'workshops', 'about', 'blog', 'agenda', 'customerPhotos', 'travelers'];

    /** Poids du tirage : les fiches produits et la boutique sortent plus souvent */
    private const WEIGHTS = ['product' => 3, 'shop' => 2];

    /** Page → option qui doit être activée pour que la page existe sur le site */
    private const NEEDS = ['gallery' => 'realisations', 'workshops' => 'workshops', 'blog' => 'blog', 'agenda' => 'agenda', 'customerPhotos' => 'customerPhotos', 'travelers' => 'travelers'];

    private const TZ = 'Europe/Paris';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly HiddenPebbleFindRepository $finds,
        private readonly PromoCodeRepository $promos,
        private readonly ProductRepository $products,
        private readonly SiteContent $content,
        private readonly AppMailer $mailer,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->content->isEnabled('hiddenPebble');
    }

    /** @return array{winners: int, amount: float, minOrder: float, validDays: int, page: string} */
    public function settings(): array
    {
        $s = array_replace(SiteContent::DEFAULTS['hiddenPebble'], (array) ($this->content->get()['hiddenPebble'] ?? []));

        return ['winners' => (int) $s['winners'], 'amount' => (float) $s['amount'], 'minOrder' => (float) $s['minOrder'],
            'validDays' => (int) $s['validDays'], 'page' => \in_array($s['page'], self::PAGES, true) ? $s['page'] : 'auto'];
    }

    /** Semaine ISO en heure de Paris, ex. « 2026-W52 » */
    public static function weekKey(\DateTimeImmutable $now): string
    {
        return $now->setTimezone(new \DateTimeZone(self::TZ))->format('o-\WW');
    }

    /** Lundi suivant à minuit (heure de Paris) : fin de la semaine de jeu */
    public static function weekEnds(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->setTimezone(new \DateTimeZone(self::TZ))->modify('monday next week')->setTime(0, 0);
    }

    /** Nombres pseudo-aléatoires stables pour une semaine (0 ≤ n < 2^28), dérivés du secret */
    public static function seeds(string $secret, string $week): array
    {
        $hash = hash_hmac('sha256', 'hidden-pebble|'.$week, $secret);

        return array_map(static fn (string $chunk) => hexdec($chunk), str_split(substr($hash, 0, 49), 7));
    }

    /**
     * Tirage pur (testable) : page parmi celles proposées, rang du produit, position en % de la zone de contenu.
     *
     * @param string[] $pages
     * @return array{page: string, productIndex: int, x: float, y: float}
     */
    public static function pick(array $seeds, array $pages, int $productCount, string $forced = 'auto'): array
    {
        $pool = [];
        foreach ($pages as $p) {
            if ($p === 'product' && $productCount === 0) {
                continue;
            }
            array_push($pool, ...array_fill(0, self::WEIGHTS[$p] ?? 1, $p));
        }
        $page = $forced !== 'auto' && \in_array($forced, $pages, true) && !($forced === 'product' && $productCount === 0)
            ? $forced : ($pool[$seeds[0] % max(1, \count($pool))] ?? 'home');

        return [
            'page' => $page,
            'productIndex' => $productCount > 0 ? $seeds[1] % $productCount : 0,
            'x' => round(6 + ($seeds[2] % 8400) / 100, 1),   // 6 à 90 % de la largeur
            'y' => round(14 + ($seeds[3] % 7200) / 100, 1),  // 14 à 86 % de la hauteur
        ];
    }

    /**
     * La cachette de la semaine.
     *
     * @return array{week: string, page: string, product: ?Product, x: float, y: float}
     */
    public function current(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $week = self::weekKey($now);
        $products = array_values(array_filter($this->products->findPublished(false), static fn (Product $p) => $p->getId() !== null));
        usort($products, static fn (Product $a, Product $b) => $a->getId() <=> $b->getId());
        $pick = self::pick(self::seeds($this->secret, $week), $this->availablePages(), \count($products), $this->settings()['page']);

        return ['week' => $week, 'page' => $pick['page'], 'product' => $pick['page'] === 'product' ? $products[$pick['productIndex']] : null, 'x' => $pick['x'], 'y' => $pick['y']];
    }

    /** @return string[] pages qui existent actuellement sur le site */
    public function availablePages(): array
    {
        $c = $this->content->get();

        return array_values(array_filter(self::PAGES, function (string $p) use ($c) {
            if ($p === 'about') {
                return (bool) ($c['about']['enabled'] ?? false);
            }

            return !isset(self::NEEDS[$p]) || $this->content->isEnabled(self::NEEDS[$p]);
        }));
    }

    /** Jeton remis quand le galet est affiché, exigé pour réclamer le bon (lié à la semaine et à la cachette) */
    public function token(array $current): string
    {
        return substr(hash_hmac('sha256', 'claim|'.$current['week'].'|'.$current['page'].'|'.($current['product']?->getId() ?? ''), $this->secret), 0, 32);
    }

    /** Le galet est-il sur cette page ? Renvoie sa position et le jeton, ou null. */
    public function here(string $page, ?int $productId, ?\DateTimeImmutable $now = null): ?array
    {
        if (!$this->isEnabled()) {
            return null;
        }
        $c = $this->current($now);
        if ($c['page'] !== $page || ($page === 'product' && $c['product']?->getId() !== $productId)) {
            return null;
        }

        return ['x' => $c['x'], 'y' => $c['y'], 'token' => $this->token($c), 'remaining' => $this->remaining($c['week']), 'amount' => $this->settings()['amount']];
    }

    public function remaining(string $week): int
    {
        return max(0, $this->settings()['winners'] - $this->finds->countForWeek($week));
    }

    /** Initiale sans accent du nom d'un produit (indice des fiches produits) */
    public static function initial(string $name): string
    {
        $plain = (string) preg_replace('/[^A-Za-z0-9]/', '', (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', preg_replace('/^(galet|galets|lot de \d+ galets?|duo de galets?)\s+/iu', '', trim($name)) ?? ''));

        return strtoupper(substr($plain, 0, 1) ?: '?');
    }

    /** Vue publique : règles du moment, indice, places restantes et, pour un client connecté, son bon de la semaine */
    public function summary(?User $user, ?\DateTimeImmutable $now = null): array
    {
        if (!$this->isEnabled()) {
            return ['enabled' => false];
        }
        $now ??= new \DateTimeImmutable();
        $c = $this->current($now);
        $s = $this->settings();
        $mine = $user !== null ? $this->finds->findForUser($user, $c['week']) : null;

        return [
            'enabled' => true,
            'winners' => $s['winners'], 'amount' => $s['amount'], 'minOrder' => $s['minOrder'], 'validDays' => $s['validDays'],
            'remaining' => $this->remaining($c['week']),
            'weekEnds' => self::weekEnds($now)->format(\DATE_ATOM),
            'hint' => ['page' => $c['page'], 'letter' => $c['product'] !== null ? self::initial($c['product']->getName()) : null],
            'mine' => $user === null ? null : ['found' => $mine !== null, 'code' => $mine?->getPromoCode(), 'total' => $this->finds->countForUser($user)],
        ];
    }

    /**
     * Le client a cliqué sur le galet : bon d'achat à usage unique, au plus un par semaine, dans la limite des gagnants.
     *
     * @return array{code: string, amount: float, minOrder: float, endsAt: string}
     * @throws \DomainException 'disabled' | 'token' | 'already' | 'full'
     */
    public function claim(User $user, string $token, string $lang = 'fr', ?\DateTimeImmutable $now = null): array
    {
        if (!$this->isEnabled()) {
            throw new \DomainException('disabled');
        }
        $now ??= new \DateTimeImmutable();
        $c = $this->current($now);
        if (!hash_equals($this->token($c), $token)) {
            throw new \DomainException('token');
        }
        $s = $this->settings();
        $conn = $this->em->getConnection();
        $lock = $conn->getDatabasePlatform() instanceof AbstractMySQLPlatform; // deux clics simultanés : jamais plus de gagnants que prévu
        if ($lock) {
            $conn->executeQuery("SELECT GET_LOCK('dab_hidden_pebble', 10)");
        }
        try {
            if ($this->finds->findForUser($user, $c['week']) !== null) {
                throw new \DomainException('already');
            }
            $count = $this->finds->countForWeek($c['week']);
            if ($count >= $s['winners']) {
                throw new \DomainException('full');
            }
            do {
                $code = 'GALET-'.substr(str_shuffle(str_repeat('ABCDEFGHJKMNPQRSTUVWXYZ23456789', 2)), 0, 6);
            } while ($this->promos->findByCode($code) !== null);
            $endsAt = $now->setTimezone(new \DateTimeZone(self::TZ))->modify('+'.$s['validDays'].' days')->setTime(23, 59, 59);
            $promo = (new PromoCode())->setCode($code)->setKind(PromoCode::FIXED)->setValue((int) round($s['amount'] * 100))
                ->setMinOrderCents((int) round($s['minOrder'] * 100))->setMaxUses(1)->setOnePerCustomer(true)
                ->setEndsAt($endsAt->setTimezone(new \DateTimeZone('UTC')))->setActive(true);
            $this->em->persist($promo);
            $this->em->persist(new HiddenPebbleFind($user, $c['week'], $count + 1, $c['page'], $code));
            $this->em->flush();
        } finally {
            if ($lock) {
                $conn->executeQuery("SELECT RELEASE_LOCK('dab_hidden_pebble')");
            }
        }
        try {
            $this->mailer->sendHiddenPebbleReward($user, $code, $s['amount'], $s['minOrder'], $endsAt, $lang);
        } catch (\Throwable $e) {
            $this->logger->warning('Galet caché : e-mail du bon non envoyé', ['error' => $e->getMessage()]);
        }

        return ['code' => $code, 'amount' => $s['amount'], 'minOrder' => $s['minOrder'], 'endsAt' => $endsAt->format(\DATE_ATOM)];
    }

    /**
     * Back-office : renvoie tout de suite (sans file d'attente) l'e-mail du bon d'un gagnant.
     *
     * @return array{sent: bool, email: string, error: ?string}
     * @throws \DomainException 'unknown' si la trouvaille ou son code n'existe plus
     */
    public function resend(string $week, int $rank): array
    {
        $find = $this->finds->findOneByWeekRank($week, $rank);
        $promo = $find !== null ? $this->promos->findByCode($find->getPromoCode()) : null;
        if ($find === null || $promo === null) {
            throw new \DomainException('unknown');
        }
        $endsAt = $promo->getEndsAt() ?? new \DateTimeImmutable('+30 days');
        $sent = $this->mailer->sendHiddenPebbleReward($find->getUser(), $promo->getCode(), $promo->getValue() / 100, $promo->getMinOrderCents() / 100, $endsAt, 'fr', true);

        return ['sent' => $sent, 'email' => $find->getUser()->getEmail(), 'error' => $sent ? null : $this->mailer->lastError()];
    }

    /** Back-office : cachette de la semaine et dernières trouvailles (avec l'usage des bons) */
    public function admin(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $c = $this->current($now);
        $rows = [];
        foreach ($this->finds->recent() as $f) {
            $promo = $this->promos->findByCode($f->getPromoCode());
            $rows[] = ['week' => $f->getWeekKey(), 'rank' => $f->getRank(), 'page' => $f->getPage(), 'foundAt' => $f->getFoundAt()->format(\DATE_ATOM),
                'name' => $f->getUser()->getName(), 'email' => $f->getUser()->getEmail(), 'code' => $f->getPromoCode(),
                'used' => $promo !== null && $promo->getUsedCount() > 0];
        }

        return [
            'enabled' => $this->isEnabled(),
            'settings' => $this->settings(),
            'pages' => $this->availablePages(),
            'current' => ['week' => $c['week'], 'page' => $c['page'], 'productId' => $c['product']?->getId(), 'productName' => $c['product']?->getName(),
                'x' => $c['x'], 'y' => $c['y'], 'remaining' => $this->remaining($c['week']), 'weekEnds' => self::weekEnds($now)->format(\DATE_ATOM)],
            'finds' => $rows,
        ];
    }
}
