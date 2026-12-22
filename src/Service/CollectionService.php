<?php

namespace App\Service;

use App\Entity\CustomerPhoto;
use App\Entity\GiftCard;
use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\ReviewStatus;
use App\Entity\User;
use App\Entity\UserBadge;
use App\Repository\CertificateRepository;
use App\Repository\CustomerPhotoRepository;
use App\Repository\GiftCardRepository;
use App\Repository\GiftMessageRepository;
use App\Repository\MonthlyPebbleRepository;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use App\Repository\ProgressBookRepository;
use App\Repository\PromoCodeRepository;
use App\Repository\QuoteRequestRepository;
use App\Repository\ReviewRepository;
use App\Repository\UserBadgeRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * « Ma collection » : les galets achetés par un client, présentés comme une vitrine, et ses badges de collectionneur.
 * Les badges se calculent à partir des commandes et de l'activité (rien de nouveau n'est collecté) ; ils sont enregistrés
 * (user_badge) pour garder leur date, l'affichage « Nouveau ! » et l'éventuel bon d'achat offert.
 */
final class CollectionService
{
    /**
     * Badges : [emoji, option du site nécessaire (ou null), mesure, objectif]. L'ordre est celui de l'affichage.
     * Les libellés et descriptions sont dans les traductions du site React (collection.badge.<id>…).
     */
    public const BADGES = [
        'first' => ['🪨', null, 'pebbles', 1],
        'collector' => ['🎨', null, 'pebbles', 5],
        'bigCollector' => ['🏆', null, 'pebbles', 10],
        'loyal' => ['💎', null, 'orders', 3],
        'generous' => ['🎁', null, 'gift', 1],
        'mystery' => ['🎲', 'mystery', 'mystery', 1],
        'monthly' => ['🌙', 'monthlyPebble', 'monthly', 1],
        'ambassador' => ['📸', 'customerPhotos', 'photo', 1],
        'critic' => ['⭐', null, 'review', 1],
        'sponsor' => ['🤝', 'referral', 'referred', 1],
        'workshop' => ['🖌️', 'workshops', 'workshop', 1],
        'mural' => ['🏠', 'quotes', 'mural', 1],
        'juror' => ['🗳️', 'polls', 'votes', 1],
    ];
    /** Badges qui peuvent être récompensés par un bon d'achat (réglage du back-office) */
    public const REWARDABLE = ['collector', 'bigCollector'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SiteContent $content,
        private readonly OrderRepository $orders,
        private readonly UserRepository $users,
        private readonly UserBadgeRepository $badges,
        private readonly ProductRepository $products,
        private readonly CertificateRepository $certificates,
        private readonly ProgressBookRepository $books,
        private readonly GiftCardRepository $cards,
        private readonly GiftMessageRepository $giftMessages,
        private readonly MonthlyPebbleRepository $monthly,
        private readonly CustomerPhotoRepository $photos,
        private readonly ReviewRepository $reviews,
        private readonly PromoCodeRepository $promos,
        private readonly QuoteRequestRepository $quotes,
        private readonly AppMailer $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->content->isEnabled('collection');
    }

    /** @return array{rewards: array<string, float>, disabled: list<string>} */
    public function settings(): array
    {
        $s = $this->content->get()['collection'] ?? [];
        $rewards = [];
        foreach (self::REWARDABLE as $id) {
            $rewards[$id] = max(0.0, (float) ($s['rewards'][$id] ?? 0));
        }

        return ['rewards' => $rewards, 'disabled' => array_values(array_intersect(array_keys(self::BADGES), (array) ($s['disabled'] ?? [])))];
    }

    /**
     * Badges proposés sur le site : ni désactivés dans le back-office, ni liés à une option éteinte.
     *
     * @return list<string>
     */
    public function activeBadges(): array
    {
        $disabled = $this->settings()['disabled'];

        return array_values(array_filter(array_keys(self::BADGES), fn (string $id) => !\in_array($id, $disabled, true)
            && (self::BADGES[$id][1] === null || $this->content->isEnabled(self::BADGES[$id][1]))));
    }

    /**
     * Calcul pur (sans base de données) : où en est chaque badge à partir des « faits » du client.
     *
     * @param array<string, int|bool> $facts pebbles, orders, gift, mystery, monthly, photo, review, referred, workshop, mural
     * @return array<string, array{earned: bool, current: int, target: int}>
     */
    public static function evaluate(array $facts, ?array $only = null): array
    {
        $out = [];
        foreach (self::BADGES as $id => [, , $measure, $target]) {
            if ($only !== null && !\in_array($id, $only, true)) {
                continue;
            }
            $current = (int) ($facts[$measure] ?? 0);
            $out[$id] = ['earned' => $current >= $target, 'current' => min($current, $target), 'target' => $target];
        }

        return $out;
    }

    /**
     * « Ma collection » : vitrine + badges. Enregistre les nouveaux badges (sans bon d'achat : les récompenses ne
     * partent qu'au paiement de la commande qui fait franchir le palier) et les marque comme vus.
     */
    public function view(User $user): array
    {
        if (!$this->isEnabled()) {
            return ['enabled' => false];
        }
        [$facts, $shopOrders] = $this->facts($user);
        $stored = $this->record($user, $facts, null);
        $active = $this->activeBadges();
        $settings = $this->settings();

        $badges = [];
        foreach (self::evaluate($facts) as $id => $state) {
            $saved = $stored[$id] ?? null;
            // Badge d'une option désactivée : montré seulement s'il a déjà été obtenu
            if (!\in_array($id, $active, true) && ($saved === null || \in_array($id, $settings['disabled'], true))) {
                continue;
            }
            $reward = null;
            if ($saved?->getRewardCode() !== null && ($card = $this->cards->findOneBy(['code' => $saved->getRewardCode()])) !== null) {
                $reward = ['code' => $card->getCode(), 'amount' => $card->getInitialCents() / 100, 'balance' => $card->getBalanceCents() / 100,
                    'expiresAt' => $card->getExpiresAt()?->format(\DATE_ATOM)];
            } elseif ($saved === null && ($settings['rewards'][$id] ?? 0) > 0) {
                $reward = ['promised' => $settings['rewards'][$id]]; // « un bon de 5 € à la clé »
            }
            $badges[] = [
                'id' => $id,
                'emoji' => self::BADGES[$id][0],
                'earned' => $saved !== null,
                'earnedAt' => $saved?->getEarnedAt()->format(\DATE_ATOM),
                'new' => $saved !== null && $saved->getSeenAt() === null,
                'current' => $state['current'],
                'target' => $state['target'],
                'reward' => $reward,
            ];
        }
        foreach ($stored as $b) {
            $b->markSeen();
        }
        $this->em->flush();

        $since = null;
        foreach ($shopOrders as $o) {
            $since = $since === null || $o->getPaidAt() < $since ? $o->getPaidAt() : $since;
        }

        return [
            'enabled' => true,
            'pebbles' => (int) $facts['pebbles'],
            'since' => $since?->format(\DATE_ATOM),
            'items' => $this->showcase($shopOrders),
            'badges' => $badges,
        ];
    }

    /** Commande payée : enregistre les badges et offre le bon d'achat si cette commande fait franchir un palier récompensé */
    public function onOrderPaid(Order $order): void
    {
        if (!$this->isEnabled()) {
            return;
        }
        $user = $order->getUser() ?? $this->users->findOneByEmail($order->getCustomerEmail());
        if ($user === null) {
            return; // commande sans compte : la collection se trouve dans « Mon compte »
        }
        [$facts] = $this->facts($user);
        $this->record($user, $facts, $order);
    }

    /** Back-office : nombre de clients par badge et derniers bons offerts */
    public function stats(): array
    {
        $counts = $this->badges->counts();

        return [
            'enabled' => $this->isEnabled(),
            'badges' => array_map(fn (string $id) => ['id' => $id, 'emoji' => self::BADGES[$id][0], 'count' => $counts[$id] ?? 0,
                'active' => \in_array($id, $this->activeBadges(), true), 'feature' => self::BADGES[$id][1], 'target' => self::BADGES[$id][3],
                'rewardable' => \in_array($id, self::REWARDABLE, true)], array_keys(self::BADGES)),
            'rewards' => array_map(fn (UserBadge $b) => [
                'customer' => $b->getUser()->getName(), 'email' => $b->getUser()->getEmail(), 'badge' => $b->getBadge(),
                'code' => $b->getRewardCode(), 'amount' => ($this->cards->findOneBy(['code' => $b->getRewardCode()])?->getInitialCents() ?? 0) / 100,
                'earnedAt' => $b->getEarnedAt()->format(\DATE_ATOM),
            ], $this->badges->latestRewards()),
        ];
    }

    /** Rattrapage : enregistre les badges de tous les clients (sans bon d'achat ni e-mail). @return int badges ajoutés */
    public function syncAll(): int
    {
        $added = 0;
        foreach ($this->users->findAll() as $user) {
            $before = \count($this->badges->forUser($user));
            [$facts] = $this->facts($user);
            $added += \count($this->record($user, $facts, null)) - $before;
        }

        return $added;
    }

    /**
     * Enregistre les badges obtenus qui ne le sont pas encore. Avec $trigger (commande qui vient d'être payée) :
     * bon d'achat pour un palier récompensé franchi grâce à cette commande.
     *
     * @return array<string, UserBadge>
     */
    private function record(User $user, array $facts, ?Order $trigger): array
    {
        $stored = $this->badges->forUser($user);
        $active = $this->activeBadges();
        $rewards = $this->settings()['rewards'];
        $before = $trigger !== null ? (int) $facts['pebbles'] - $this->pebblesIn($trigger) : null;
        $toReward = [];
        foreach (self::evaluate($facts, $active) as $id => $state) {
            if (!$state['earned'] || isset($stored[$id])) {
                continue;
            }
            $badge = new UserBadge($user, $id);
            $this->em->persist($badge);
            $stored[$id] = $badge;
            if ($before !== null && ($rewards[$id] ?? 0) > 0 && $before < self::BADGES[$id][3]) {
                $toReward[] = $badge;
            }
        }
        foreach ($toReward as $badge) {
            $badge->setRewardCode($this->newCard($user, $rewards[$badge->getBadge()], $badge->getBadge())->getCode());
        }
        $this->em->flush();
        foreach ($toReward as $badge) {
            try {
                $card = $this->cards->findOneBy(['code' => $badge->getRewardCode()]);
                $this->mailer->sendCollectionReward($user, $badge->getBadge(), self::BADGES[$badge->getBadge()][0], (int) self::BADGES[$badge->getBadge()][3], $card);
            } catch (\Throwable $e) {
                $this->logger->error('Collection : e-mail du bon d’achat non envoyé ('.$e->getMessage().')', ['user' => $user->getEmail()]);
            }
        }

        return $stored;
    }

    private function newCard(User $user, float $amount, string $badge): GiftCard
    {
        do {
            $code = GiftCard::generateCode();
        } while ($this->cards->findOneBy(['code' => $code]) !== null);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $card = (new GiftCard())->setCode($code)->setInitialCents((int) round($amount * 100))
            ->setBuyer($user->getName(), $user->getEmail())->setRecipient(null, null)
            ->setMessage('Bravo pour votre collection !')->setStatus(GiftCard::ACTIVE)->setPaidAt($now)->setExpiresAt($now->modify(GiftCard::VALIDITY));
        $this->em->persist($card);

        return $card;
    }

    /**
     * Ce que l'on sait du client, et ses commandes de galets payées (les plus récentes d'abord).
     *
     * @return array{0: array<string, int|bool>, 1: Order[]}
     */
    private function facts(User $user): array
    {
        $paid = array_values(array_filter($this->orders->findForPerson($user), static fn (Order $o) => $o->getPaidAt() !== null
            && $o->getRefundedAt() === null && $o->getStatus() !== OrderStatus::Cancelled));
        $shop = array_values(array_filter($paid, static fn (Order $o) => $o->getWorkshop() === null));

        $pebbles = 0;
        $gift = false;
        $mystery = false;
        $monthly = false;
        foreach ($shop as $o) {
            $pebbles += $this->pebblesIn($o);
            $gift = $gift || $o->hasGiftWrap();
            $month = $o->getPaidAt()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m');
            $ofMonth = $this->monthly->forMonth($month)?->getProduct()->getId();
            foreach ($o->getItems() as $item) {
                $mystery = $mystery || !empty($item['custom']['theme']);
                $monthly = $monthly || ($ofMonth !== null && (int) ($item['productId'] ?? 0) === $ofMonth);
            }
        }
        $gift = $gift || $this->giftMessages->forOrders($shop) !== []
            || (int) $this->cards->createQueryBuilder('c')->select('COUNT(c.id)')->where('LOWER(c.buyerEmail) = :e')
                ->andWhere('c.paidAt IS NOT NULL')->andWhere('c.stripeSessionId IS NOT NULL') // cartes achetées (pas les bons offerts)
                ->setParameter('e', mb_strtolower($user->getEmail()))->getQuery()->getSingleScalarResult() > 0;

        $referred = 0;
        $promo = $this->promos->findOneBy(['referrer' => $user]);
        if ($promo !== null) {
            $referred = \count(array_filter($this->orders->findBy(['promoCode' => $promo->getCode()]), static fn (Order $o) => $o->getPaidAt() !== null));
        }

        return [[
            'pebbles' => $pebbles,
            'orders' => \count($shop),
            'gift' => $gift,
            'mystery' => $mystery,
            'monthly' => $monthly,
            'photo' => array_filter($this->photos->forUser($user), static fn (CustomerPhoto $p) => $p->getStatus() === CustomerPhoto::APPROVED) !== [],
            'review' => array_filter($this->reviews->findForUser($user), static fn ($r) => $r->getStatus() === ReviewStatus::Approved) !== [],
            'referred' => $referred,
            'workshop' => \count($paid) > \count($shop),
            'votes' => (int) $this->em->createQueryBuilder()->select('COUNT(v.id)')->from(\App\Entity\PollVote::class, 'v')->where('v.user = :u')
                ->setParameter('u', $user)->getQuery()->getSingleScalarResult(),
            'mural' => $user->isVerified() && array_filter($this->quotes->findByEmail($user->getEmail()), static fn ($q) => $q->getDepositPaidAt() !== null) !== [],
        ], $shop];
    }

    private function pebblesIn(Order $order): int
    {
        return $order->getWorkshop() !== null ? 0 : array_sum(array_map(static fn (array $i) => max(0, (int) ($i['qty'] ?? 1)), $order->getItems()));
    }

    /**
     * Vitrine : une case par article (photo, nom, personnalisation), avec ses certificats et le carnet de suivi de la commande.
     *
     * @param Order[] $orders
     */
    private function showcase(array $orders): array
    {
        $withCertificates = $this->content->isEnabled('certificates');
        $withProgress = $this->content->isEnabled('progress');
        $certs = [];
        if ($withCertificates && $orders !== []) {
            foreach (array_reverse($this->certificates->forOrders(array_map(static fn (Order $o) => $o->getReference(), $orders))) as $c) { // numéros croissants
                if (!$c->isRevoked()) {
                    $certs[$c->getOrderRef()][$c->getItemIndex()][] = ['code' => $c->getCode(), 'number' => $c->getNumber()];
                }
            }
        }
        $books = [];
        if ($withProgress && $orders !== []) {
            foreach ($this->books->forPerson($orders, []) as $b) {
                if ($b->getEntries() !== [] && $b->getOrder() !== null) {
                    $books[$b->getOrder()->getId()] = $b->getToken();
                }
            }
        }
        $images = [];
        $items = [];
        foreach ($orders as $o) {
            foreach ($o->getItems() as $index => $item) {
                $pid = (int) ($item['productId'] ?? 0);
                if ($pid > 0 && !\array_key_exists($pid, $images)) {
                    $images[$pid] = null;
                    foreach ($this->products->find($pid)?->getImages() ?? [] as $img) {
                        if (!empty($img['src'])) {
                            $images[$pid] = (string) $img['src'];
                            break;
                        }
                    }
                }
                $items[] = [
                    'order' => $o->getReference(),
                    'date' => $o->getPaidAt()->format(\DATE_ATOM),
                    'productId' => $pid ?: null,
                    'name' => (string) ($item['name'] ?? ''),
                    'qty' => max(1, (int) ($item['qty'] ?? 1)),
                    'custom' => \is_array($item['custom'] ?? null) ? (($item['custom']['summary'] ?? '') ?: null) : null,
                    'image' => $pid > 0 ? $images[$pid] : null,
                    'certificates' => $certs[$o->getReference()][$index] ?? [],
                    'progress' => $books[$o->getId()] ?? null,
                ];
            }
        }

        return $items;
    }
}
