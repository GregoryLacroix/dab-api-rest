<?php

namespace App\Controller;

use App\Entity\Money;
use App\Entity\Order;
use App\Repository\CategoryRepository;
use App\Service\AdminTodoService;
use App\Service\AnalyticsService;
use App\Service\StatsPdfService;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;
use App\Repository\ContactMessageRepository;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use App\Repository\CustomerPhotoRepository;
use App\Repository\WithdrawalDeclarationRepository;
use App\Repository\PebbleSightingRepository;
use App\Repository\QuoteRequestRepository;
use App\Repository\ReturnRequestRepository;
use App\Repository\StockAlertRepository;
use App\Entity\QuoteStatus;
use App\Repository\ReviewRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Chiffres du "Tableau de bord" du back-office
final class AdminStatsController extends ApiController
{
    #[Route('/api/admin/stats', name: 'api_admin_stats', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function stats(ProductRepository $products, CategoryRepository $categories, OrderRepository $orders, ContactMessageRepository $messages, ReviewRepository $reviews): JsonResponse
    {
        $recent = $orders->search(null, null)->setMaxResults(5)->getQuery()->getResult();

        return new JsonResponse([
            'products' => ['total' => $products->count([]), 'published' => $products->count(['published' => true])],
            'categories' => $categories->count([]),
            'orders' => [
                'total' => $orders->count([]),
                'toHandle' => $orders->countToHandle(),
            ],
            'messages' => ['total' => $messages->count([]), 'unread' => $messages->count(['isRead' => false])],
            'reviews' => ['pending' => $reviews->countPending()],
            'revenue' => Money::fromCents($orders->revenueCents()),
            'recentOrders' => array_map(fn (Order $o) => $o->toArray(), $recent),
        ]);
    }

    // Pastilles du menu du back-office, en une seule requête (rafraîchie toutes les 2 minutes)
    #[Route('/api/admin/badges', name: 'api_admin_badges', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function badges(ContactMessageRepository $messages, ReviewRepository $reviews, ReturnRequestRepository $returns,
        QuoteRequestRepository $quotes, StockAlertRepository $alerts, CustomerPhotoRepository $photos, PebbleSightingRepository $sightings,
        WithdrawalDeclarationRepository $withdrawals, OrderRepository $orders): JsonResponse
    {
        return new JsonResponse([
            'orders' => $orders->countToShip(),                    // commandes payées à expédier (barre du bas sur téléphone)
            'messages' => $messages->count(['isRead' => false]),   // messages non lus
            'reviews' => $reviews->countPending(),                 // avis à modérer
            'returns' => $returns->countNew(),                     // retours en attente de décision
            'quotes' => $quotes->count(['status' => QuoteStatus::New]), // demandes de devis à traiter
            'stockAlerts' => $alerts->countProducts(),             // produits attendus par des clients
            'customerPhotos' => $photos->countPending(),           // photos de clients à valider
            'travelers' => $sightings->countPendingPhotos(),       // photos de galets voyageurs à valider
            'withdrawals' => $withdrawals->countNew(),             // rétractations en ligne à traiter
        ], 200, ['Cache-Control' => 'no-store']);
    }

    // Tableau de bord « À faire aujourd'hui » : tâches en attente (commandes à expédier, devis, avis…) avec le lien vers la bonne page
    #[Route('/api/admin/todo', name: 'api_admin_todo', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function todo(AdminTodoService $todo): JsonResponse
    {
        return new JsonResponse($todo->today(), 200, ['Cache-Control' => 'no-store']);
    }

    // Statistiques détaillées : ?period=7|30|90|365|all (30 par défaut)
    #[Route('/api/admin/analytics', name: 'api_admin_analytics', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function analytics(Request $request, AnalyticsService $analytics): JsonResponse
    {
        return new JsonResponse($analytics->compute((string) $request->query->get('period', '30')), 200, ['Cache-Control' => 'no-store']);
    }

    // Les mêmes statistiques en PDF (téléchargement) : ?period=7|30|90|365|all
    #[Route('/api/admin/analytics/pdf', name: 'api_admin_analytics_pdf', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function analyticsPdf(Request $request, AnalyticsService $analytics, StatsPdfService $pdf): Response
    {
        $content = $pdf->render($analytics->compute((string) $request->query->get('period', '30')));

        return new Response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $pdf->fileName()),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
