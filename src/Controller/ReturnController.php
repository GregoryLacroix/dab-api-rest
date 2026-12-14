<?php

namespace App\Controller;

use App\Entity\Order;
use App\Entity\ReturnRequest;
use App\Entity\User;
use App\Repository\OrderRepository;
use App\Repository\ReturnRequestRepository;
use App\Service\ReturnService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Droit de rétractation : demande de retour par le client (« Mon compte »), traitement dans le back-office (page Retours).
final class ReturnController extends ApiController
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly ReturnRequestRepository $returns,
        private readonly ReturnService $service,
    ) {
    }

    // JSON { kind, items: [{ index, qty }], reason }, ou multipart/form-data (article abîmé avec photos) :
    // kind, items (JSON), reason, photos[] (3 au maximum, 8 Mo chacune) -> 201 la demande
    #[Route('/api/account/orders/{ref}/return', name: 'api_account_return', requirements: ['ref' => 'CMD-\d+'], methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function request(string $ref, Request $request): JsonResponse
    {
        $lang = $request->getPreferredLanguage(['fr', 'en']) === 'en' ? 'en' : 'fr';
        $photos = [];
        if (str_starts_with((string) $request->headers->get('Content-Type'), 'multipart/form-data')) {
            $d = $request->request->all();
            $d['items'] = \is_string($d['items'] ?? null) ? (json_decode($d['items'], true) ?: []) : [];
            $raw = $request->files->get('photos');
            $photos = array_values(array_filter(\is_array($raw) ? $raw : ($raw ? [$raw] : [])));
        } else {
            $d = $this->body($request);
        }

        return new JsonResponse($this->service->request($this->ownOrder($ref), $d, $lang, $photos)->toArray(), 201);
    }

    // ?open=0 : demandes traitées (refusées, remboursées) ; par défaut : en cours (demandées, acceptées)
    #[Route('/api/admin/returns', name: 'api_admin_returns', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function index(Request $request): JsonResponse
    {
        $open = $request->query->get('open', '1') !== '0';

        return new JsonResponse([
            'data' => array_map(fn (ReturnRequest $r) => $r->toAdminArray(), $this->returns->forAdmin($open)),
            'openCount' => $this->returns->countOpen(),
            'newCount' => $this->returns->countNew(),
        ]);
    }

    // Pastille du menu : nombre de demandes en attente de décision -> { new }
    #[Route('/api/admin/returns/count', name: 'api_admin_returns_count', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function count(): JsonResponse
    {
        return new JsonResponse(['new' => $this->returns->countNew()], 200, ['Cache-Control' => 'no-store']);
    }

    // { note } : message au client (instructions) ; l'adresse de retour (mentions légales) est ajoutée à l'e-mail
    #[Route('/api/admin/returns/{id}/accept', name: 'api_admin_returns_accept', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function accept(int $id, Request $request): JsonResponse
    {
        $r = $this->find($id);
        $this->service->accept($r, $this->note($request));

        return new JsonResponse($r->toAdminArray());
    }

    // { note } (obligatoire) : motif du refus envoyé au client
    #[Route('/api/admin/returns/{id}/refuse', name: 'api_admin_returns_refuse', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function refuse(int $id, Request $request): JsonResponse
    {
        $r = $this->find($id);
        $this->service->refuse($r, $this->note($request));

        return new JsonResponse($r->toAdminArray());
    }

    // Colis reçu : { restock: bool, other: euros (frais de port remboursés en plus, facultatif) }
    #[Route('/api/admin/returns/{id}/refund', name: 'api_admin_returns_refund', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function refund(int $id, Request $request): JsonResponse
    {
        $r = $this->find($id);
        $body = trim($request->getContent()) === '' ? [] : $this->body($request);
        $other = $body['other'] ?? 0;
        $this->service->refund($r, filter_var($body['restock'] ?? true, \FILTER_VALIDATE_BOOLEAN), is_numeric($other) ? $other : 0);

        return new JsonResponse($r->toAdminArray());
    }

    // Article abîmé : remboursement tout de suite, sans retour du colis ; { note, other }
    #[Route('/api/admin/returns/{id}/refund-without-return', name: 'api_admin_returns_refund_direct', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function refundWithoutReturn(int $id, Request $request): JsonResponse
    {
        $r = $this->find($id);
        $body = trim($request->getContent()) === '' ? [] : $this->body($request);
        $other = $body['other'] ?? 0;
        $this->service->refundWithoutReturn($r, $this->note($request), is_numeric($other) ? $other : 0);

        return new JsonResponse($r->toAdminArray());
    }

    private function find(int $id): ReturnRequest
    {
        return $this->returns->find($id) ?? throw new NotFoundHttpException('Demande de retour introuvable.');
    }

    private function note(Request $request): ?string
    {
        $body = trim($request->getContent()) === '' ? [] : $this->body($request);

        return \is_string($body['note'] ?? null) ? mb_substr($body['note'], 0, 2000) : null;
    }

    /** Commande de la personne connectée (compte lié, ou même adresse e-mail vérifiée) ; sinon « introuvable » */
    private function ownOrder(string $ref): Order
    {
        $id = (int) substr($ref, 4) - Order::REF_OFFSET;
        $order = $id > 0 ? $this->orders->find($id) : null;
        $user = $this->getUser();
        $owner = $order !== null && $user instanceof User && (
            $order->getUser()?->getId() === $user->getId()
            || ($user->isVerified() && mb_strtolower($order->getCustomerEmail()) === mb_strtolower($user->getEmail()))
        );
        if (!$owner) {
            throw new NotFoundHttpException('Commande introuvable.');
        }

        return $order;
    }
}
