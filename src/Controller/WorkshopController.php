<?php

namespace App\Controller;

use App\Entity\Order;
use App\Entity\User;
use App\Entity\Workshop;
use App\Repository\OrderRepository;
use App\Repository\WorkshopRepository;
use App\Repository\WorkshopWaitlistRepository;
use App\Service\SiteContent;
use App\Service\WorkshopService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Ateliers de peinture : sessions à venir (public), réservation et liste d'attente, annulation par le client, gestion (back-office).
final class WorkshopController extends ApiController
{
    public function __construct(
        private readonly WorkshopRepository $workshops,
        private readonly WorkshopWaitlistRepository $waitlist,
        private readonly OrderRepository $orders,
        private readonly WorkshopService $service,
        private readonly SiteContent $content,
        #[Autowire(service: 'limiter.order')] private readonly RateLimiterFactory $orderLimiter,
        #[Autowire(service: 'limiter.contact')] private readonly RateLimiterFactory $waitlistLimiter,
    ) {
    }

    // ---- Public -------------------------------------------------------------------------------------------------------

    // Sessions à venir, de la plus proche à la plus lointaine
    #[Route('/api/workshops', name: 'api_workshops_index', methods: ['GET'])]
    public function index(): JsonResponse
    {
        // Ateliers désactivés dans le back-office : rien à afficher
        if (!$this->content->isEnabled('workshops')) {
            return new JsonResponse(['enabled' => false, 'data' => []], 200, ['Cache-Control' => 'no-cache']);
        }

        return new JsonResponse(['enabled' => true, 'data' => array_map(fn (Workshop $w) => $w->toArray(), $this->workshops->upcoming())], 200, ['Cache-Control' => 'no-cache']);
    }

    // Une session (même passée ou annulée : la page l'indique)
    #[Route('/api/workshops/{id}', name: 'api_workshops_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        $this->ensureEnabled();
        $w = $this->find($id);
        if (!$w->isPublished() && $w->getCancelledAt() === null) {
            throw new NotFoundHttpException('Atelier introuvable.');
        }

        return new JsonResponse($w->toArray());
    }

    // Réservation : { customer: { name, email, phone }, adults, children, acceptTerms } -> 201 { …commande, checkoutUrl }
    #[Route('/api/workshops/{id}/book', name: 'api_workshops_book', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function book(int $id, Request $request): JsonResponse
    {
        $this->ensureEnabled();
        $this->throttle($this->orderLimiter, $request->getClientIp() ?? 'unknown');
        $user = $this->getUser();
        $placed = $this->service->book($this->find($id), $this->body($request), $user instanceof User ? $user : null, $this->lang($request));

        return new JsonResponse($placed->order->toArray() + ['checkoutUrl' => $placed->checkoutUrl], 201);
    }

    // Liste d'attente d'une session complète : { name, email, seats }
    #[Route('/api/workshops/{id}/waitlist', name: 'api_workshops_waitlist', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function joinWaitlist(int $id, Request $request): JsonResponse
    {
        $this->ensureEnabled();
        $this->throttle($this->waitlistLimiter, $request->getClientIp() ?? 'unknown');
        $this->service->joinWaitlist($this->find($id), $this->body($request), $this->lang($request));

        return new JsonResponse(['ok' => true], 201);
    }

    // « Mon compte » : annuler sa réservation (jusqu'à 48 h avant), remboursement total
    #[Route('/api/account/workshops/{ref}/cancel', name: 'api_account_workshop_cancel', requirements: ['ref' => 'CMD-\d+'], methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function cancelMine(string $ref, Request $request): JsonResponse
    {
        $order = $this->ownOrder($ref);
        $this->service->cancelByCustomer($order, $this->lang($request));

        return new JsonResponse($order->toArray());
    }

    // ---- Back-office --------------------------------------------------------------------------------------------------

    // ?past=1 : sessions passées
    #[Route('/api/admin/workshops', name: 'api_admin_workshops', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminIndex(Request $request): JsonResponse
    {
        $list = $this->workshops->forAdmin($request->query->getBoolean('past'));

        return new JsonResponse(['enabled' => $this->content->isEnabled('workshops'),
            'data' => array_map(fn (Workshop $w) => $w->toAdminArray() + ['waiting' => $this->waitlist->countWaiting($w)], $list)]);
    }

    #[Route('/api/admin/workshops', name: 'api_admin_workshops_create', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse($this->service->save(new Workshop(), $this->body($request))->toAdminArray(), 201);
    }

    #[Route('/api/admin/workshops/{id}', name: 'api_admin_workshops_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function update(int $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->service->save($this->find($id), $this->body($request))->toAdminArray());
    }

    #[Route('/api/admin/workshops/{id}', name: 'api_admin_workshops_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    public function delete(int $id): Response
    {
        $this->service->delete($this->find($id));

        return new Response(null, 204);
    }

    // Annulation de la session : toutes les réservations payées sont remboursées -> { refunded, failed: [CMD-…] }
    #[Route('/api/admin/workshops/{id}/cancel', name: 'api_admin_workshops_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function cancelSession(int $id): JsonResponse
    {
        return new JsonResponse($this->service->cancelSession($this->find($id)));
    }

    // Participants (réservations) et liste d'attente d'une session
    #[Route('/api/admin/workshops/{id}/participants', name: 'api_admin_workshops_participants', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function participants(int $id): JsonResponse
    {
        return new JsonResponse($this->service->participants($this->find($id)));
    }

    // ---------------------------------------------------------------------------------------------------------------------

    private function find(int $id): Workshop
    {
        return $this->workshops->find($id) ?? throw new NotFoundHttpException('Atelier introuvable.');
    }

    private function lang(Request $request): string
    {
        return $request->getPreferredLanguage(['fr', 'en']) === 'en' ? 'en' : 'fr';
    }

    /** Réservation de la personne connectée (compte lié, ou même adresse e-mail vérifiée) ; sinon « introuvable » */
    private function ownOrder(string $ref): Order
    {
        $id = (int) substr($ref, 4) - Order::REF_OFFSET;
        $order = $id > 0 ? $this->orders->find($id) : null;
        $user = $this->getUser();
        $owner = $order !== null && $user instanceof User && (
            $order->getUser()?->getId() === $user->getId()
            || ($user->isVerified() && mb_strtolower($order->getCustomerEmail()) === mb_strtolower($user->getEmail()))
        );
        if (!$owner || $order->getWorkshop() === null) {
            throw new NotFoundHttpException('Réservation introuvable.');
        }

        return $order;
    }

    /** Ateliers désactivés : plus de page ni de réservation (les réservations déjà faites restent annulables depuis « Mon compte »). */
    private function ensureEnabled(): void
    {
        if (!$this->content->isEnabled('workshops')) {
            throw new NotFoundHttpException('Les ateliers ne sont pas proposés pour le moment.');
        }
    }
}
