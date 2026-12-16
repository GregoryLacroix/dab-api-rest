<?php

namespace App\Controller;

use App\Entity\ActivityLog;
use App\Repository\ActivityLogRepository;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Journal d'activité du back-office (lecture seule)
#[Route('/api/admin/activity')]
#[IsGranted('ROLE_ADMIN')]
final class ActivityController extends ApiController
{
    public function __construct(private readonly ActivityLogRepository $logs)
    {
    }

    // GET /api/admin/activity?category=orders&q=…&page=…&perPage=… -> { data: [...], meta, categories }
    #[Route('', name: 'api_admin_activity', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = min(100, max(1, (int) $request->query->get('perPage', 50)));
        $category = $request->query->getString('category') ?: null;
        $qb = $this->logs->search($category, $request->query->getString('q'))
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage);
        $paginator = new Paginator($qb, false);
        $total = \count($paginator);

        return new JsonResponse([
            'data' => array_map(static fn (ActivityLog $l) => $l->toArray(), iterator_to_array($paginator, false)),
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => $total, 'pageCount' => max(1, (int) ceil($total / $perPage))],
            'categories' => ActivityLog::CATEGORIES,
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
