<?php

namespace App\Controller;

use App\Entity\Order;
use App\Repository\OrderRepository;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Tableau de production : les commandes payées à fabriquer, par étape (à peindre, séchage, vernis, prêt à emballer).
// Pour l'organisation de l'atelier seulement : le client ne voit rien (le carnet de suivi, lui, est fait pour lui).
#[Route('/api/admin/production')]
#[IsGranted('ROLE_ADMIN')]
final class ProductionController extends ApiController
{
    public function __construct(private readonly OrderRepository $orders, private readonly EntityManagerInterface $em, private readonly SiteContent $content)
    {
    }

    #[Route('', name: 'api_admin_production', methods: ['GET'])]
    public function board(): JsonResponse
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return new JsonResponse([
            'progress' => $this->content->isEnabled('progress'), // carnet de suivi activé : le tableau propose d'y ajouter l'étape
            'data' => array_map(static fn (Order $o) => [
                'id' => $o->getReference(),
                'paidAt' => $o->getPaidAt()?->format(DATE_ATOM),
                'days' => $o->getPaidAt() ? (int) $o->getPaidAt()->diff($now)->days : 0,
                'customer' => $o->getCustomerName(),
                'items' => array_map(static fn (array $i) => ['name' => $i['name'] ?? '', 'qty' => (int) ($i['qty'] ?? 1), 'custom' => $i['custom'] ?? null], $o->getItems()),
                'giftWrap' => $o->getGiftWrapCents() > 0,
                'giftMessage' => $o->getGiftMessage() !== null && $o->getGiftMessage() !== '',
                'shippingMethod' => $o->getShippingMethod(),
                'note' => $o->getAdminNote(),
                'stage' => $o->getProductionStage(),
            ], $this->orders->toProduce()),
        ]);
    }

    // { stage: todo | drying | varnish | ready }
    #[Route('/{ref}', name: 'api_admin_production_move', requirements: ['ref' => 'CMD-\d+'], methods: ['PATCH'])]
    public function move(string $ref, Request $request): JsonResponse
    {
        $id = (int) substr($ref, 4) - Order::REF_OFFSET;
        $order = ($id > 0 ? $this->orders->find($id) : null) ?? throw new NotFoundHttpException('Commande introuvable.');
        $stage = $this->body($request)['stage'] ?? null;
        if (!\in_array($stage, Order::PRODUCTION_STAGES, true)) {
            throw new ValidationFailedException(['stage' => 'Étape inconnue.']);
        }
        $order->setProductionStage($stage);
        $this->em->flush();

        return new JsonResponse(['id' => $ref, 'stage' => $order->getProductionStage()]);
    }
}
