<?php

namespace App\Controller;

use App\Dto\OrderInput;
use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\User;
use App\Repository\CustomerNoteRepository;
use App\Repository\GiftMessageRepository;
use App\Repository\OrderRepository;
use App\Service\ApiValidator;
use App\Service\DiscountService;
use App\Service\AppMailer;
use App\Service\InvoiceService;
use App\Service\StockService;
use App\Service\TrackingLinks;
use App\Service\OrderService;
use App\Service\PaymentService;
use App\Service\ValidationFailedException;
use App\Service\ProgressService;
use App\Repository\ProgressBookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/orders')]
final class OrderController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OrderRepository $orders,
        private readonly OrderService $service,
        private readonly PaymentService $payments,
        private readonly InvoiceService $invoices,
        private readonly StockService $stock,
        private readonly DiscountService $discounts,
        private readonly AppMailer $mailer,
        private readonly ApiValidator $validator,
        private readonly ProgressBookRepository $progressBooks,
        private readonly ProgressService $progress,
        #[Autowire(service: 'limiter.order')] private readonly RateLimiterFactory $orderLimiter,
        #[Autowire(service: 'limiter.order_track')] private readonly RateLimiterFactory $trackLimiter,
        private readonly ?GiftMessageRepository $giftMessages = null,
        private readonly ?CustomerNoteRepository $customerNotes = null,
    ) {
    }

    // Panier "Commander" (public, comme le React : nom + e-mail) : { customer: { name, email }, items: [{ productId, qty }], acceptTerms: true }
    // Réponse 201 : la commande + `checkoutUrl` (page de paiement Stripe vers laquelle rediriger le navigateur ; null si paiement en ligne désactivé)
    #[Route('', name: 'api_orders_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $this->throttle($this->orderLimiter, $request->getClientIp() ?? 'unknown');

        $input = OrderInput::fromArray($this->body($request));
        $this->validator->check($input);
        $user = $this->getUser();
        // La langue de la page de paiement suit celle du site (le React envoie Accept-Language : fr ou en)
        $locale = $request->getPreferredLanguage(['fr', 'en']) ?? 'fr';
        $placed = $this->service->create($input, $user instanceof User ? $user : null, $locale);

        return new JsonResponse($placed->order->toArray() + ['checkoutUrl' => $placed->checkoutUrl], 201);
    }

    // Page publique « Suivre ma commande » : { reference: "CMD-1042", email } -> état, colis et articles (jamais l'adresse).
    // Numéro inconnu ou e-mail différent : la même réponse 404, pour qu'on ne puisse pas deviner des commandes.
    #[Route('/track', name: 'api_orders_track', methods: ['POST'])]
    public function track(Request $request): JsonResponse
    {
        $this->throttle($this->trackLimiter, $request->getClientIp() ?? 'unknown');
        $body = $this->body($request);
        $ref = \is_string($body['reference'] ?? null) ? strtoupper(trim($body['reference'])) : '';
        $email = \is_string($body['email'] ?? null) ? mb_strtolower(trim($body['email'])) : '';
        $errors = [];
        if (!preg_match('/^CMD-\d{1,9}$/', $ref)) {
            $errors['reference'] = 'Numéro de commande invalide (exemple : CMD-1042).';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Saisissez l’adresse e-mail utilisée pour la commande.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        $order = null;
        try {
            $order = $this->find($ref);
        } catch (NotFoundHttpException) {
        }
        if ($order === null || mb_strtolower($order->getCustomerEmail()) !== $email || $order->getStatus() === OrderStatus::Pending) {
            throw new NotFoundHttpException('Aucune commande ne correspond à ces informations.');
        }
        $url = $order->getTrackingUrl();
        if (($url === null || $url === '') && $order->getTrackingNumber() !== null) {
            $url = TrackingLinks::urlFor($order->getCarrier(), $order->getTrackingNumber());
        }

        return new JsonResponse([
            'reference' => $order->getReference(),
            'date' => $order->toArray()['date'],
            'status' => $order->getStatus()->value,
            'items' => array_map(static fn (array $i) => ['name' => $i['name'].(($i['custom']['summary'] ?? '') !== '' ? ' ('.$i['custom']['summary'].')' : ''), 'qty' => $i['qty']], $order->getItems()),
            'tracking' => $order->toArray()['tracking'] === null ? null : [
                'carrier' => $order->getCarrier(), 'number' => $order->getTrackingNumber(), 'url' => $url,
                'shippedAt' => $order->toArray()['tracking']['shippedAt'],
            ],
            'progress' => $this->progressSummary($order),
        ]);
    }

    /**
     * « Sur l'établi » : le carnet de suivi de la commande, s'il a déjà des étapes (lien secret, nombre d'étapes, dernière photo).
     *
     * @return array{token: string, count: int, image: ?string, updatedAt: string}|null
     */
    private function progressSummary(Order $order): ?array
    {
        $book = $this->progress->isEnabled() ? $this->progressBooks->forOrder($order) : null;
        $entries = $book?->getEntries() ?? [];
        if ($book === null || $entries === []) {
            return null;
        }
        $image = null;
        foreach (array_reverse($entries) as $entry) {
            if ($entry->getImage() !== null) {
                $image = $entry->getImage();
                break;
            }
        }

        return ['token' => $book->getToken(), 'count' => \count($entries), 'image' => $image, 'updatedAt' => end($entries)->getCreatedAt()->format(\DATE_ATOM)];
    }

    // Back-office "Commandes" : ?status=payée &q=martin &page=1 &perPage=10
    #[Route('', name: 'api_orders_index', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function index(Request $request): JsonResponse
    {
        $status = null;
        $raw = $request->query->get('status');
        if ($raw !== null && $raw !== '' && $raw !== 'toutes') {
            $status = OrderStatus::tryFrom((string) $raw)
                ?? throw new ValidationFailedException(['status' => 'Statut invalide.']);
        }

        // + galet message (carte à glisser dans le colis), sans son contenu, et notes privées
        return $this->paginate($this->orders->search($status, $request->query->get('q')), $request, fn (Order $o) => $this->adminArray($o), 10);
    }

    #[Route('/{ref}', name: 'api_orders_show', requirements: ['ref' => 'CMD-\d+'], methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function show(string $ref): JsonResponse
    {
        return new JsonResponse($this->adminArray($this->find($ref)));
    }

    /** @var array<string, string> notes des clients déjà lues pendant cette requête (une liste de 10 commandes = peu de clients) */
    private array $notesSeen = [];

    // Vue du back-office : la commande + carte galet message + notes privées (commande, client). Jamais renvoyée au client.
    private function adminArray(Order $o): array
    {
        $email = mb_strtolower($o->getCustomerEmail());
        $this->notesSeen[$email] ??= $this->customerNotes?->findByEmail($email)?->getNote() ?? '';

        return $o->toArray() + [
            'giftMessage' => $this->giftMessages?->forOrder($o)?->toAdminArray(),
            'adminNote' => $o->getAdminNote(),
            'customerNote' => $this->notesSeen[$email] !== '' ? $this->notesSeen[$email] : null,
        ];
    }

    // Note privée sur la commande : { note } (vide = supprimée)
    #[Route('/{ref}/note', name: 'api_orders_note', requirements: ['ref' => 'CMD-\d+'], methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function note(string $ref, Request $request): JsonResponse
    {
        $order = $this->find($ref);
        $note = $this->body($request)['note'] ?? '';
        if (!\is_string($note) || mb_strlen($note) > 2000) {
            throw new ValidationFailedException(['note' => 'Note de 2 000 caractères au plus.']);
        }
        $order->setAdminNote($note);
        $this->em->flush();

        return new JsonResponse(['adminNote' => $order->getAdminNote()]);
    }

    // { "status": "expédiée", "tracking": { "carrier": "Colissimo", "number": "6A12345678901", "url": "https://…" (facultatif) }, "notify": true }
    // « expédiée » : enregistre le suivi et prévient le client par e-mail (notify=false pour ne pas l'envoyer).
    // « annulée » avant envoi : les pièces redeviennent disponibles.
    #[Route('/{ref}/status', name: 'api_orders_status', requirements: ['ref' => 'CMD-\d+'], methods: ['PATCH', 'PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function status(string $ref, Request $request): JsonResponse
    {
        $order = $this->find($ref);
        $body = $this->body($request);
        $value = $body['status'] ?? null;
        $status = is_string($value) ? OrderStatus::tryFrom($value) : null;
        if ($status === null) {
            throw new ValidationFailedException(['status' => 'Statut invalide.']);
        }
        $tracking = $status === OrderStatus::Shipped ? $this->tracking($body['tracking'] ?? null) : null;

        $previous = $order->getStatus();
        $order->setStatus($status);
        if ($status === OrderStatus::Shipped) {
            if ($previous !== OrderStatus::Shipped) {
                $order->setShippedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            }
            if ($tracking !== null) {
                $order->setTracking($tracking['carrier'], $tracking['number'], $tracking['url']);
            }
        }
        if ($status === OrderStatus::Delivered && $previous !== OrderStatus::Delivered) {
            $order->setDeliveredAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))); // point de départ des 14 jours de rétractation
        }
        $this->em->flush();

        if ($status === OrderStatus::Cancelled && \in_array($previous, [OrderStatus::Pending, OrderStatus::Paid], true)) {
            $this->stock->release($order);
            $this->discounts->release($order);
        }
        $notify = filter_var($body['notify'] ?? true, \FILTER_VALIDATE_BOOLEAN);
        if ($status === OrderStatus::Shipped && $notify && ($previous !== OrderStatus::Shipped || $tracking !== null)) {
            $this->mailer->sendShipped($order);
        }

        return new JsonResponse($order->toArray());
    }

    /** @return array{carrier: ?string, number: string, url: ?string}|null null si aucun suivi n'est fourni */
    private function tracking(mixed $raw): ?array
    {
        if (!\is_array($raw)) {
            return null;
        }
        $carrier = \is_string($raw['carrier'] ?? null) ? trim($raw['carrier']) : '';
        $number = \is_string($raw['number'] ?? null) ? trim($raw['number']) : '';
        $url = \is_string($raw['url'] ?? null) ? trim($raw['url']) : '';
        if ($carrier === '' && $number === '' && $url === '') {
            return null;
        }
        $errors = [];
        if (mb_strlen($carrier) > 40) {
            $errors['tracking.carrier'] = 'Nom du transporteur trop long (40 caractères maximum).';
        }
        if ($number === '' || !preg_match('~^[A-Za-z0-9][A-Za-z0-9 ._/-]{0,59}$~', $number)) {
            $errors['tracking.number'] = 'Numéro de suivi invalide (lettres, chiffres, 60 caractères maximum).';
        }
        // Le lien est repris dans l'e-mail du client : uniquement http(s)
        if ($url !== '' && (mb_strlen($url) > 500 || !filter_var($url, \FILTER_VALIDATE_URL) || !preg_match('~^https?://~i', $url))) {
            $errors['tracking.url'] = 'Lien de suivi invalide (adresse complète en http:// ou https://).';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        return ['carrier' => $carrier !== '' ? $carrier : null, 'number' => $number, 'url' => $url !== '' ? $url : TrackingLinks::urlFor($carrier, $number)];
    }

    // Remboursement d'une commande payée en ligne. Corps vide : tout ce qui reste (puis statut « annulée »).
    // Corps { items: [{ index, qty }], other: euros, reason, restock } : remboursement partiel (la commande garde son statut).
    #[Route('/{ref}/refund', name: 'api_orders_refund', requirements: ['ref' => 'CMD-\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function refund(string $ref, Request $request): JsonResponse
    {
        $order = $this->find($ref);
        $this->payments->refund($order, trim($request->getContent()) === '' ? [] : $this->body($request));

        return new JsonResponse($order->toArray());
    }

    // Facture PDF d'une commande payée : réservée à la personne concernée (compte lié, ou même adresse e-mail vérifiée) et aux administrateurs.
    // Une commande qui n'est pas la sienne répond « introuvable » (on ne révèle pas son existence).
    #[Route('/{ref}/invoice', name: 'api_orders_invoice', requirements: ['ref' => 'CMD-\d+'], methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function invoice(string $ref): Response
    {
        $order = $this->findAccessible($ref);
        if (!$order->isInvoiceable()) {
            throw new ConflictHttpException('Aucune facture n’est disponible pour cette commande (non payée, annulée ou remboursée).');
        }

        $pdf = $this->invoices->render($order);

        return new Response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $this->invoices->fileName($order)),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // Avoir PDF d'une commande remboursée (annule la facture) : mêmes droits d'accès que la facture
    #[Route('/{ref}/credit-note', name: 'api_orders_credit_note', requirements: ['ref' => 'CMD-\d+'], methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function creditNote(string $ref, Request $request): Response
    {
        $order = $this->findAccessible($ref);
        // ?refund=2 : avoir du 2e remboursement partiel
        $refundId = $request->query->getInt('refund');
        if ($refundId > 0) {
            $refund = $order->getRefund($refundId);
            if ($refund === null || ($refund['status'] ?? 'done') !== 'done') {
                throw new ConflictHttpException('Aucun avoir pour ce remboursement.');
            }
            $pdf = $this->invoices->renderPartialCreditNote($order, $refundId);
            $fileName = $this->invoices->partialCreditNoteFileName($order, $refundId);
        } else {
            if (!$order->isCreditNoteable()) {
                throw new ConflictHttpException('Aucun avoir pour cette commande (elle n’a pas été remboursée).');
            }
            $pdf = $this->invoices->renderCreditNote($order);
            $fileName = $this->invoices->creditNoteFileName($order);
        }

        return new Response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Commande de la personne connectée (compte lié ou même adresse e-mail vérifiée), ou n'importe laquelle pour un administrateur ; sinon « introuvable ». */
    private function findAccessible(string $ref): Order
    {
        $order = $this->find($ref);
        $user = $this->getUser();
        $owner = $user instanceof User && (
            $order->getUser()?->getId() === $user->getId()
            || ($user->isVerified() && mb_strtolower($order->getCustomerEmail()) === mb_strtolower($user->getEmail()))
        );
        if (!$owner && !$this->isGranted('ROLE_ADMIN')) {
            throw new NotFoundHttpException();
        }

        return $order;
    }

    private function find(string $ref): Order
    {
        $id = (int) substr($ref, 4) - Order::REF_OFFSET;

        return ($id > 0 ? $this->orders->find($id) : null) ?? throw new NotFoundHttpException();
    }
}
