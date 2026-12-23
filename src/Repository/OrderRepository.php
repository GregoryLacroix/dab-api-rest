<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\PromoCode;
use App\Entity\OrderStatus;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Order> */
class OrderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    // Recherche par n° (CMD-1002 ou 1002), nom ou e-mail ; les plus récentes d'abord (comme le store React)
    public function search(?OrderStatus $status, ?string $q): QueryBuilder
    {
        $qb = $this->createQueryBuilder('o')->orderBy('o.id', 'DESC');
        if ($status !== null) {
            $qb->andWhere('o.status = :status')->setParameter('status', $status->value);
        }
        $q = $q === null ? '' : trim($q);
        // « CMD » seul : toutes les commandes (les plus récentes d'abord) ; « CMD-10 » : numéros qui commencent par 10
        if (preg_match('/^cmd(?:[-\s]?(\d{0,9}))?$/i', $q, $m)) {
            self::refPrefix($qb, 'o.id', $m[1] ?? '', Order::REF_OFFSET);

            return $qb;
        }
        if ($q !== '') {
            $or = $qb->expr()->orX('LOWER(o.customerName) LIKE :q', 'LOWER(o.customerEmail) LIKE :q');
            $qb->setParameter('q', '%'.mb_strtolower($q).'%');
            if (preg_match('/^(?:cmd-)?(\d+)$/i', $q, $m)) {
                $or->add('o.id = :ref');
                $qb->setParameter('ref', (int) $m[1] - Order::REF_OFFSET);
            }
            $qb->andWhere($or);
        }

        return $qb;
    }

    /**
     * Numéros (id + décalage, ex. 1042) qui commencent par $digits : une tranche par longueur possible
     * (10 -> 10, 100 à 109, 1000 à 1099…). Sans chiffres : aucun filtre. Sert aussi aux devis (DEV-…).
     */
    public static function refPrefix(QueryBuilder $qb, string $idField, string $digits, int $offset): void
    {
        if ($digits === '') {
            return;
        }
        $or = $qb->expr()->orX();
        $base = (int) $digits;
        for ($k = 0, $mult = 1; $k <= 9 - \strlen($digits); ++$k, $mult *= 10) {
            $from = $base * $mult - $offset;
            $to = ($base + 1) * $mult - 1 - $offset;
            if ($to < 1) {
                continue;
            }
            $or->add("$idField BETWEEN :refFrom$k AND :refTo$k");
            $qb->setParameter("refFrom$k", max(1, $from))->setParameter("refTo$k", $to);
        }
        $qb->andWhere($or->count() > 0 ? $or : '1 = 0');
    }

    /** Commandes rattachées au compte, ou passées avec la même adresse e-mail (export RGPD) */
    public function findForPerson(User $user): array
    {
        return $this->createQueryBuilder('o')
            ->where('o.user = :u OR LOWER(o.customerEmail) = :e')
            ->setParameter('u', $user)->setParameter('e', mb_strtolower($user->getEmail()))
            ->orderBy('o.id', 'DESC')->getQuery()->getResult();
    }

    /** Suppression de compte : les commandes sont conservées (obligation comptable) mais détachées du compte */
    public function detachUser(User $user): void
    {
        $this->createQueryBuilder('o')->update()->set('o.user', 'NULL')
            ->where('o.user = :u')->setParameter('u', $user)->getQuery()->execute();
    }

    /** Chiffre d'affaires : hors annulées et hors commandes en ligne pas encore payées */
    public function revenueCents(): int
    {
        return (int) $this->createQueryBuilder('o')->select('COALESCE(SUM(o.totalCents), 0)')
            ->where('o.status != :c')
            ->andWhere('NOT (o.status = :p AND o.stripeSessionId IS NOT NULL)')
            ->setParameter('c', OrderStatus::Cancelled->value)->setParameter('p', OrderStatus::Pending->value)
            ->getQuery()->getSingleScalarResult();
    }

    /** Commandes à traiter : payées, et celles enregistrées sans paiement en ligne (« en attente » sans session Stripe) */
    /** Commandes payées à expédier (hors réservations d'ateliers) : pastille « Commandes » du back-office */
    public function countToShip(): int
    {
        return (int) $this->createQueryBuilder('o')->select('COUNT(o.id)')->where('o.status = :paid')->andWhere('o.workshop IS NULL')
            ->setParameter('paid', OrderStatus::Paid->value)->getQuery()->getSingleScalarResult();
    }

    /** Tableau de production : commandes payées, pas encore expédiées, hors ateliers et remboursements totaux, les plus anciennes d'abord */
    public function toProduce(): array
    {
        return $this->createQueryBuilder('o')->where('o.status = :paid')->andWhere('o.workshop IS NULL')->andWhere('o.refundedAt IS NULL')
            ->setParameter('paid', OrderStatus::Paid->value)->orderBy('o.paidAt', 'ASC')->addOrderBy('o.id', 'ASC')->setMaxResults(300)->getQuery()->getResult();
    }

    public function countToHandle(): int
    {
        return (int) $this->createQueryBuilder('o')->select('COUNT(o.id)')
            ->where('o.status = :paid OR (o.status = :pending AND o.stripeSessionId IS NULL)')
            ->setParameter('paid', OrderStatus::Paid->value)->setParameter('pending', OrderStatus::Pending->value)
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * Change le statut SEULEMENT si la commande est encore dans l'état $from (un seul gagnant si le webhook et la page de retour
     * arrivent en même temps : l'e-mail de confirmation n'est envoyé qu'une fois). Renvoie true si c'est nous qui l'avons changé.
     */
    public function transition(Order $order, OrderStatus $from, OrderStatus $to): bool
    {
        $changed = $this->createQueryBuilder('o')->update()
            ->set('o.status', ':to')
            ->where('o.id = :id')->andWhere('o.status = :from')
            ->setParameter('to', $to->value)->setParameter('from', $from->value)->setParameter('id', $order->getId())
            ->getQuery()->execute();

        return $changed === 1;
    }

    /** Marque le stock comme restitué, SEULEMENT s'il ne l'était pas (un seul gagnant, jamais de restitution en double). */
    public function claimStockRelease(Order $order): bool
    {
        $changed = $this->createQueryBuilder('o')->update()
            ->set('o.stockReleased', ':yes')
            ->where('o.id = :id')->andWhere('o.stockReleased = :no')
            ->setParameter('yes', true)->setParameter('no', false)->setParameter('id', $order->getId())
            ->getQuery()->execute();

        return $changed === 1;
    }

    /** Marque les remises comme rendues, SEULEMENT si elles ne l'étaient pas. */
    public function claimDiscountRelease(Order $order): bool
    {
        return 1 === $this->createQueryBuilder('o')->update()
            ->set('o.discountReleased', ':yes')
            ->where('o.id = :id')->andWhere('o.discountReleased = :no')
            ->setParameter('yes', true)->setParameter('no', false)->setParameter('id', $order->getId())
            ->getQuery()->execute();
    }

    /** Nombre de commandes non annulées qui ont utilisé ce code promo avec cette adresse e-mail. */
    public function countWithPromo(string $code, string $email): int
    {
        return (int) $this->createQueryBuilder('o')->select('COUNT(o.id)')
            ->where('o.promoCode = :c')->andWhere('o.customerEmail = :e')->andWhere('o.status <> :x')
            ->setParameter('c', $code)->setParameter('e', mb_strtolower($email))->setParameter('x', OrderStatus::Cancelled->value)
            ->getQuery()->getSingleScalarResult();
    }

    /** Commandes déjà payées avec cette adresse (parrainage : réservé aux nouveaux clients) */
    public function countPaidForEmail(string $email): int
    {
        return (int) $this->createQueryBuilder('o')->select('COUNT(o.id)')
            ->where('o.customerEmail = :e')->andWhere('o.paidAt IS NOT NULL')
            ->setParameter('e', mb_strtolower(trim($email)))->getQuery()->getSingleScalarResult();
    }

    /** @return Order[] commandes payées avec un code de parrainage (back-office), les plus récentes d'abord */
    public function referred(int $limit = 200): array
    {
        return $this->createQueryBuilder('o')->innerJoin(PromoCode::class, 'p', 'WITH', 'p.code = o.promoCode')
            ->where('p.referrer IS NOT NULL')->andWhere('o.paidAt IS NOT NULL')
            ->orderBy('o.paidAt', 'DESC')->setMaxResults($limit)->getQuery()->getResult();
    }

    /** Commandes en ligne restées « en attente » après l'expiration de la session Stripe (webhook manqué) */
    public function findStalePending(\DateTimeImmutable $createdBefore): array
    {
        return $this->createQueryBuilder('o')
            ->where('o.status = :p')->andWhere('o.stripeSessionId IS NOT NULL')->andWhere('o.createdAt < :before')
            ->setParameter('p', OrderStatus::Pending->value)->setParameter('before', $createdBefore, Types::DATETIME_IMMUTABLE)
            ->getQuery()->getResult();
    }

    /** @param OrderStatus[] $statuses */
    public function countByStatuses(array $statuses): int
    {
        return (int) $this->createQueryBuilder('o')->select('COUNT(o.id)')
            ->where('o.status IN (:s)')->setParameter('s', array_map(fn (OrderStatus $s) => $s->value, $statuses))
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * Commandes à relancer : page de paiement expirée (annulée sans jamais avoir été payée), accord donné, pas encore relancées,
     * entre $olderThan et $newerThan.
     *
     * @return Order[]
     */
    public function findReminderCandidates(\DateTimeImmutable $olderThan, \DateTimeImmutable $newerThan): array
    {
        return $this->createQueryBuilder('o')
            ->where('o.status = :c')->andWhere('o.paidAt IS NULL')->andWhere('o.stripeSessionId IS NOT NULL')
            ->andWhere('o.reminderConsent = true')->andWhere('o.reminderSentAt IS NULL')
            ->andWhere('o.createdAt < :old')->andWhere('o.createdAt > :new')
            ->setParameter('c', OrderStatus::Cancelled->value)
            ->setParameter('old', $olderThan, Types::DATETIME_IMMUTABLE)->setParameter('new', $newerThan, Types::DATETIME_IMMUTABLE)
            ->orderBy('o.id', 'ASC')->setMaxResults(200)
            ->getQuery()->getResult();
    }

    /**
     * Commandes expédiées depuis au moins $olderThan (et pas plus de $newerThan), sans demande d'avis ni désinscription.
     * @return Order[]
     */
    public function findReviewRequestCandidates(\DateTimeImmutable $olderThan, \DateTimeImmutable $newerThan): array
    {
        return $this->createQueryBuilder('o')
            ->where('o.status IN (:s)')->andWhere('o.reviewRequestSentAt IS NULL')->andWhere('o.reviewOptOut = false')
            ->andWhere('COALESCE(o.shippedAt, o.paidAt) < :old')->andWhere('COALESCE(o.shippedAt, o.paidAt) > :new')
            ->setParameter('s', [OrderStatus::Shipped->value, OrderStatus::Delivered->value])
            ->setParameter('old', $olderThan, Types::DATETIME_IMMUTABLE)->setParameter('new', $newerThan, Types::DATETIME_IMMUTABLE)
            ->orderBy('o.id', 'ASC')->setMaxResults(100)
            ->getQuery()->getResult();
    }

    /**
     * Export comptable : commandes payées dans la période, et commandes remboursées dans la période.
     * @return Order[]
     */
    public function findForAccounting(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('o')
            // + les commandes ayant des remboursements partiels (leurs dates sont dans le JSON : triées ensuite par le contrôleur)
            ->where('(o.paidAt >= :from AND o.paidAt < :to) OR (o.refundedAt >= :from AND o.refundedAt < :to AND o.paidAt IS NOT NULL) OR (o.refunds IS NOT NULL AND o.paidAt IS NOT NULL)')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)->setParameter('to', $to, Types::DATETIME_IMMUTABLE)
            ->orderBy('o.id', 'ASC')->getQuery()->getResult();
    }

    /** Désinscription des demandes d'avis : toutes les commandes de cette adresse. */
    public function withdrawReviewRequests(string $email): int
    {
        return (int) $this->createQueryBuilder('o')->update()
            ->set('o.reviewOptOut', 'true')
            ->where('LOWER(o.customerEmail) = :e')->setParameter('e', mb_strtolower($email))
            ->getQuery()->execute();
    }

    /** Le client a-t-il passé (et payé) une commande depuis celle-ci ? Dans ce cas, inutile de le relancer. */
    public function hasPaidSince(string $email, \DateTimeImmutable $since): bool
    {
        return (int) $this->createQueryBuilder('o')->select('COUNT(o.id)')
            ->where('LOWER(o.customerEmail) = :e')->andWhere('o.paidAt IS NOT NULL')->andWhere('o.createdAt >= :since')
            ->setParameter('e', mb_strtolower($email))->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->getQuery()->getSingleScalarResult() > 0;
    }

    /** Désinscription : retire l'accord de toutes les commandes de cette adresse. */
    public function withdrawReminderConsent(string $email): int
    {
        return (int) $this->createQueryBuilder('o')->update()
            ->set('o.reminderConsent', 'false')
            ->where('LOWER(o.customerEmail) = :e')->setParameter('e', mb_strtolower($email))
            ->getQuery()->execute();
    }

    /**
     * Back-office « Clients » : commandes de plusieurs comptes d'un coup (rattachées au compte, ou passées avec son adresse e-mail).
     *
     * @param int[] $userIds
     * @param string[] $emails en minuscules
     *
     * @return Order[]
     */
    public function forPeople(array $userIds, array $emails): array
    {
        if ($userIds === [] && $emails === []) {
            return [];
        }

        return $this->createQueryBuilder('o')
            ->where('IDENTITY(o.user) IN (:u) OR LOWER(o.customerEmail) IN (:e)')
            ->setParameter('u', $userIds === [] ? [0] : $userIds)->setParameter('e', $emails === [] ? [''] : $emails)
            ->orderBy('o.id', 'DESC')->getQuery()->getResult();
    }
}
