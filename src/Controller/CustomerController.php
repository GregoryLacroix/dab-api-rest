<?php

namespace App\Controller;

use App\Entity\ContactMessage;
use App\Entity\CustomerPhoto;
use App\Entity\Money;
use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\QuoteRequest;
use App\Entity\Review;
use App\Entity\User;
use App\Entity\UserBadge;
use App\Entity\WorkshopWaitlist;
use App\Service\CollectionService;
use App\Repository\OAuthIdentityRepository;
use App\Repository\CustomerNoteRepository;
use App\Repository\OrderRepository;
use App\Repository\SubscriberRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Back-office « Clients » : comptes inscrits, avec leurs commandes, le total dépensé et leur abonnement à la newsletter.
// Lecture seule. Les commandes d'un client sont celles rattachées à son compte ET celles passées avec son adresse e-mail.
#[Route('/api/admin/customers')]
#[IsGranted('ROLE_ADMIN')]
final class CustomerController extends ApiController
{
    /** Commandes comptées dans « commandes » et « total dépensé » (payées, même si remboursées ensuite : voir « refunded ») */
    private const PAID = [OrderStatus::Paid, OrderStatus::Shipped, OrderStatus::Delivered];

    public function __construct(
        private readonly UserRepository $users,
        private readonly OrderRepository $orders,
        private readonly SubscriberRepository $subscribers,
        private readonly OAuthIdentityRepository $identities,
        private readonly ?CustomerNoteRepository $notes = null,
    ) {
    }

    // Chiffres du haut de page : { total, newThisMonth, withOrders }
    #[Route('/summary', name: 'api_customers_summary', methods: ['GET'])]
    public function summary(): JsonResponse
    {
        $withOrders = (int) $this->orders->createQueryBuilder('o')->select('COUNT(DISTINCT IDENTITY(o.user))')
            ->where('o.user IS NOT NULL AND o.status IN (:paid)')->setParameter('paid', array_map(fn (OrderStatus $s) => $s->value, self::PAID))
            ->getQuery()->getSingleScalarResult();

        return new JsonResponse([
            'total' => $this->users->count([]),
            'newThisMonth' => $this->users->countSince(new \DateTimeImmutable('first day of this month 00:00')),
            'withOrders' => $withOrders,
        ]);
    }

    // GET /api/admin/customers?q=…&sort=recent|oldest|name&page=…&perPage=… -> { data: [...], meta }
    #[Route('', name: 'api_customers_index', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = min(100, max(1, (int) $request->query->get('perPage', 25)));
        $qb = $this->users->search($request->query->getString('q'), $request->query->getString('sort', 'recent'))
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage);
        $paginator = new Paginator($qb, false);
        $total = \count($paginator);
        /** @var User[] $people */
        $people = iterator_to_array($paginator, false);

        // Une requête pour les commandes de toute la page, une pour la newsletter, une pour Google/Facebook (pas une par client)
        $stats = $this->stats($people);
        $news = $this->newsletter($people);
        $providers = $this->providers($people);
        $notes = $this->notes?->notesFor(array_map(static fn (User $u) => $u->getEmail(), $people)) ?? []; // notes privées

        return new JsonResponse([
            'data' => array_map(fn (User $u) => $this->row($u, $stats[$u->getId()], $news[$u->getEmail()] ?? null, $providers[$u->getId()] ?? [])
                + ['note' => $notes[mb_strtolower($u->getEmail())] ?? null], $people),
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => $total, 'pageCount' => max(1, (int) ceil($total / $perPage))],
        ]);
    }

    // Fiche complète d'un client : compte, commandes, ateliers, devis, avis, photos, messages et badges de sa collection
    #[Route('/{id}', name: 'api_customers_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id, EntityManagerInterface $em): JsonResponse
    {
        $user = $this->users->find($id) ?? throw new NotFoundHttpException('Client introuvable.');
        $orders = $this->orders->forPeople([$id], [mb_strtolower($user->getEmail())]);

        // array_replace (et non « + ») : « orders » doit REMPLACER le nombre de commandes de row() par leur liste
        return new JsonResponse(array_replace($this->row($user, $this->stats([$user], $orders)[$id], $this->newsletter([$user])[$user->getEmail()] ?? null, $this->providers([$user])[$id] ?? []), [
            'note' => $this->notes?->findByEmail($user->getEmail())?->getNote(),
            'orders' => array_map(fn (Order $o) => [
                'id' => $o->getReference(),
                'date' => $o->getCreatedAt()->format(\DATE_ATOM),
                'status' => $o->getStatus()->value,
                'total' => Money::fromCents($o->getTotalCents()),
                'refunded' => $o->getRefundedAt() !== null,
                'workshop' => $o->getWorkshop()?->getTitle(),
            ], $orders),
            'activity' => $this->activity($user, $orders, $em),
        ]));
    }

    /**
     * Tout ce que le client a fait d'autre sur le site (une requête par rubrique, sur un seul client).
     *
     * @param Order[] $orders
     */
    private function activity(User $user, array $orders, EntityManagerInterface $em): array
    {
        $email = mb_strtolower($user->getEmail());
        $date = static fn (?\DateTimeInterface $d) => $d?->format(\DATE_ATOM);
        $rows = static function (string $entity, string $select, string $where, array $params, string $order, ?array $join = null) use ($em): array {
            $qb = $em->createQueryBuilder()->select($select)->from($entity, 'x')->where($where)->orderBy($order, 'DESC')->setMaxResults(50);
            foreach ($params as $k => $v) {
                $qb->setParameter($k, $v);
            }
            if ($join !== null) {
                $qb->leftJoin($join[0], $join[1]);
            }

            return $qb->getQuery()->getArrayResult();
        };
        $val = static fn (mixed $v) => $v instanceof \BackedEnum ? $v->value : $v; // énumérations : selon la version de Doctrine, objet ou texte

        $paid = array_values(array_filter($orders, static fn (Order $o) => $o->getRefundedAt() === null
            && \in_array($o->getStatus(), [OrderStatus::Paid, OrderStatus::Shipped, OrderStatus::Delivered], true)));
        $first = $paid === [] ? null : end($paid);

        return [
            'firstOrderAt' => $date($first?->getCreatedAt()),
            'averageBasket' => $paid === [] ? 0 : Money::fromCents(intdiv(array_sum(array_map(static fn (Order $o) => $o->getTotalCents(), $paid)), \count($paid))),
            'workshops' => array_values(array_map(static fn (Order $o) => [
                'order' => $o->getReference(), 'title' => $o->getWorkshop()->getTitle(), 'startsAt' => $date($o->getWorkshop()->getStartsAt()),
                'status' => $o->getStatus()->value, 'refunded' => $o->getRefundedAt() !== null,
            ], array_filter($orders, static fn (Order $o) => $o->getWorkshop() !== null))),
            'waitlist' => array_map(static fn (array $w) => ['title' => $w['title'], 'seats' => $w['seats'],
                // heure de l'atelier stockée en heure de Paris (comme Workshop::getStartsAt())
                'startsAt' => (new \DateTimeImmutable($w['startsAt']->format('Y-m-d H:i:s'), new \DateTimeZone(\App\Entity\Workshop::TZ)))->format(\DATE_ATOM)],
                $rows(WorkshopWaitlist::class, 'x.seats, w.title, w.startsAt', 'x.email = :e', ['e' => $email], 'x.id', ['x.workshop', 'w'])),
            'quotes' => array_map(static fn (array $q) => ['id' => 'DEV-'.(QuoteRequest::REF_OFFSET + $q['id']), 'date' => $date($q['createdAt']),
                'status' => $val($q['status']), 'projectType' => $q['projectType']],
                $rows(QuoteRequest::class, 'x.id, x.createdAt, x.status, x.projectType', 'LOWER(x.email) = :e', ['e' => $email], 'x.id')),
            'reviews' => array_map(static fn (array $r) => ['id' => $r['id'], 'product' => $r['product'], 'rating' => $r['rating'], 'status' => $val($r['status']), 'date' => $date($r['createdAt'])],
                $rows(Review::class, 'x.id, x.rating, x.status, x.createdAt, p.name AS product', 'x.user = :u', ['u' => $user], 'x.id', ['x.product', 'p'])),
            'photos' => array_map(static fn (array $p) => ['id' => $p['id'], 'image' => $p['image'], 'product' => $p['product'], 'status' => $p['status'], 'date' => $date($p['createdAt'])],
                $rows(CustomerPhoto::class, 'x.id, x.image, x.status, x.createdAt, p.name AS product', 'x.user = :u', ['u' => $user], 'x.id', ['x.product', 'p'])),
            'messages' => array_map(static fn (array $m) => ['id' => $m['id'], 'subject' => ContactMessage::SUBJECTS[$m['subject']] ?? 'Autre demande', 'read' => $m['isRead'], 'date' => $date($m['createdAt'])],
                $rows(ContactMessage::class, 'x.id, x.subject, x.isRead, x.createdAt', 'LOWER(x.email) = :e', ['e' => $email], 'x.id')),
            'badges' => array_map(static fn (array $b) => ['badge' => $b['badge'], 'emoji' => CollectionService::BADGES[$b['badge']][0] ?? '🏅', 'earnedAt' => $date($b['earnedAt'])],
                $rows(UserBadge::class, 'x.badge, x.earnedAt', 'x.user = :u', ['u' => $user], 'x.earnedAt')),
        ];
    }

    // ---------------------------------------------------------------------------------------------------------------------

    private function row(User $u, array $stats, ?array $newsletter, array $providers): array
    {
        return [
            'id' => $u->getId(),
            'name' => $u->getName(),
            'email' => $u->getEmail(),
            'createdAt' => $u->getCreatedAt()->format(\DATE_ATOM),
            'verified' => $u->isVerified(),
            'isAdmin' => $u->isAdmin(),
            'twoFactor' => $u->getTotpEnabledAt() !== null,
            'hasPassword' => $u->hasPassword(),
            'providers' => $providers,
            'newsletter' => $newsletter, // null = pas inscrit ; sinon { status: 'confirmé' | 'en attente', since }
            'orders' => $stats['count'],
            'spent' => Money::fromCents($stats['cents']),
            'lastOrderAt' => $stats['last']?->format(\DATE_ATOM),
        ];
    }

    /**
     * @param User[] $people
     * @param Order[]|null $orders commandes déjà chargées (fiche client)
     *
     * @return array<int, array{count: int, cents: int, last: ?\DateTimeImmutable}>
     */
    private function stats(array $people, ?array $orders = null): array
    {
        $byId = [];
        $byEmail = [];
        $stats = [];
        foreach ($people as $u) {
            $byId[$u->getId()] = $u->getId();
            $byEmail[mb_strtolower($u->getEmail())] = $u->getId();
            $stats[$u->getId()] = ['count' => 0, 'cents' => 0, 'last' => null];
        }
        $orders ??= $this->orders->forPeople(array_keys($byId), array_keys($byEmail));

        foreach ($orders as $o) {
            if (!\in_array($o->getStatus(), self::PAID, true)) {
                continue;
            }
            $owner = $byId[$o->getUser()?->getId() ?? 0] ?? $byEmail[mb_strtolower($o->getCustomerEmail())] ?? null;
            if ($owner === null) {
                continue;
            }
            ++$stats[$owner]['count'];
            $stats[$owner]['cents'] += $o->getTotalCents();
            if ($stats[$owner]['last'] === null || $o->getCreatedAt() > $stats[$owner]['last']) {
                $stats[$owner]['last'] = $o->getCreatedAt();
            }
        }

        return $stats;
    }

    /** @param User[] $people @return array<string, array{status: string, since: string}> indexé par e-mail */
    private function newsletter(array $people): array
    {
        $emails = array_map(fn (User $u) => $u->getEmail(), $people);
        $found = [];
        foreach ($emails === [] ? [] : $this->subscribers->findBy(['email' => $emails]) as $s) {
            $found[$s->getEmail()] = [
                'status' => $s->isConfirmed() ? 'confirmé' : 'en attente',
                'since' => $s->getCreatedAt()->format(\DATE_ATOM),
            ];
        }

        return $found;
    }

    /** @param User[] $people @return array<int, string[]> fournisseurs (google, facebook) par compte */
    private function providers(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $rows = $this->identities->createQueryBuilder('i')->select('IDENTITY(i.user) AS user, i.provider')
            ->where('i.user IN (:u)')->setParameter('u', $people)->getQuery()->getArrayResult();
        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r['user']][] = $r['provider'];
        }

        return array_map(fn (array $p) => array_values(array_unique($p)), $map);
    }
}
