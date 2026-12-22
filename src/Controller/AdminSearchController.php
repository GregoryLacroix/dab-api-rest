<?php

namespace App\Controller;

use App\Entity\Order;
use App\Entity\Product;
use App\Entity\QuoteRequest;
use App\Entity\User;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use App\Repository\QuoteRequestRepository;
use App\Repository\UserRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Recherche rapide du back-office (Ctrl + K) : commandes, clients, produits et devis, 5 résultats au plus pour chaque
final class AdminSearchController extends ApiController
{
    private const LIMIT = 5;

    /** ?q=… (2 caractères au moins) -> { orders, customers, products, quotes } */
    #[Route('/api/admin/search', name: 'api_admin_search', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function search(Request $request, OrderRepository $orders, UserRepository $users, ProductRepository $products, QuoteRequestRepository $quotes): JsonResponse
    {
        $q = trim(mb_substr((string) $request->query->get('q', ''), 0, 100));
        if (mb_strlen($q) < 2) {
            return new JsonResponse(['orders' => [], 'customers' => [], 'products' => [], 'quotes' => []], 200, ['Cache-Control' => 'no-store']);
        }

        // Un devis se cherche aussi par son numéro : « DEV » seul = les plus récents, « DEV-10 » = numéros qui commencent par 10
        if (preg_match('/^dev(?:[-\s]?(\d{0,9}))?$/i', $q, $m)) {
            $qb = $quotes->search(null, null);
            OrderRepository::refPrefix($qb, 'r.id', $m[1] ?? '', QuoteRequest::REF_OFFSET);
            $quoteList = $qb->setMaxResults(self::LIMIT)->getQuery()->getResult();
        } else {
            $quoteList = $quotes->search(null, $q)->setMaxResults(self::LIMIT)->getQuery()->getResult();
        }
        // « CMD… » ou « DEV… » : seulement les commandes ou les devis (pas de recherche de nom avec ce texte)
        $refOnly = preg_match('/^(cmd|dev)(?:[-\s]?\d{0,9})?$/i', $q, $kind) === 1;
        $isOrderRef = $refOnly && strtolower($kind[1]) === 'cmd';

        return new JsonResponse([
            'orders' => array_map(static fn (Order $o) => [
                'reference' => $o->getReference(), 'customer' => $o->getCustomerName(), 'email' => $o->getCustomerEmail(),
                'total' => $o->getTotalCents() / 100, 'status' => $o->getStatus()->value, 'date' => $o->getCreatedAt()->format(\DATE_ATOM),
            ], $refOnly && !$isOrderRef ? [] : $orders->search(null, $q)->setMaxResults(self::LIMIT)->getQuery()->getResult()),
            'customers' => array_map(static fn (User $u) => [
                'id' => $u->getId(), 'name' => $u->getName(), 'email' => $u->getEmail(), 'since' => $u->getCreatedAt()->format(\DATE_ATOM),
            ], $refOnly ? [] : $users->search($q)->setMaxResults(self::LIMIT)->getQuery()->getResult()),
            'products' => array_map(static fn (Product $p) => [
                'id' => $p->getId(), 'name' => $p->getName(), 'published' => $p->isPublished(), 'stock' => $p->getStock(),
            ], $refOnly ? [] : $products->search(null, $q, null)->setMaxResults(self::LIMIT)->getQuery()->getResult()),
            'quotes' => array_map(static fn (QuoteRequest $r) => [
                'id' => $r->getId(), 'reference' => $r->getReference(), 'name' => $r->getName(), 'email' => $r->getEmail(),
                'status' => $r->getStatus()->value, 'date' => $r->getCreatedAt()->format(\DATE_ATOM),
            ], $refOnly && $isOrderRef ? [] : $quoteList),
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
