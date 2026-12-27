<?php

namespace App\Controller;

use App\Service\StagingSceneService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Mises en scène : décors du back-office (liste, enregistrement de toute la liste)
#[Route('/api/admin/staging-scenes')]
#[IsGranted('ROLE_ADMIN')]
final class AdminStagingController extends ApiController
{
    public function __construct(private readonly StagingSceneService $scenes)
    {
    }

    #[Route('', name: 'api_admin_staging_scenes', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(['data' => $this->scenes->all()]);
    }

    // { items: [{ id?, name, src, x, y, size, light: 'left'|'top'|'right', active }] }
    #[Route('', name: 'api_admin_staging_scenes_save', methods: ['PUT'])]
    public function save(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => $this->scenes->save($this->body($request)['items'] ?? null)]);
    }
}
