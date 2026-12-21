<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\CollectionService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// « Ma collection » (Mon compte) et statistiques des badges (back-office)
final class CollectionController extends ApiController
{
    public function __construct(private readonly CollectionService $service)
    {
    }

    /** { enabled, pebbles, since, items: [...], badges: [...] } — marque aussi les nouveaux badges comme vus */
    #[Route('/api/auth/me/collection', name: 'api_account_collection', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function mine(): JsonResponse
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return new JsonResponse($this->service->view($user), 200, ['Cache-Control' => 'no-store']);
    }

    /** { enabled, badges: [{ id, emoji, count, active, feature, target, rewardable }], rewards: [...] } */
    #[Route('/api/admin/collection', name: 'api_admin_collection', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function stats(): JsonResponse
    {
        return new JsonResponse($this->service->stats(), 200, ['Cache-Control' => 'no-store']);
    }
}
