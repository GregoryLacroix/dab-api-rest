<?php

namespace App\Controller;

use App\Entity\Product;
use App\Entity\User;
use App\Repository\FavoriteRepository;
use App\Repository\ProductRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Favoris de la personne connectée (liste conservée sur son compte, donc sur tous ses appareils).
#[Route('/api/auth/me/favorites')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class FavoriteController extends ApiController
{
    public function __construct(private readonly FavoriteRepository $favorites, private readonly ProductRepository $products)
    {
    }

    // { ids: [3, 8], items: [produit…] } : les produits dépubliés ou supprimés sont omis
    #[Route('', name: 'api_favorites_index', methods: ['GET'])]
    public function index(): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $ids = $this->favorites->productIds($user);
        $byId = [];
        foreach ($ids ? $this->products->findBy(['id' => $ids]) : [] as $p) {
            if ($p->isPublished()) {
                $byId[$p->getId()] = $p;
            }
        }
        $items = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $items[] = $byId[$id]->toArray();
            }
        }

        return new JsonResponse(['ids' => array_map(static fn (array $p) => $p['id'], $items), 'items' => $items], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/{productId}', name: 'api_favorites_add', requirements: ['productId' => '\d+'], methods: ['PUT'])]
    public function add(int $productId): Response
    {
        /** @var Product|null $product */
        $product = $this->products->find($productId);
        if ($product === null || !$product->isPublished()) {
            throw new NotFoundHttpException();
        }
        /** @var User $user */
        $user = $this->getUser();
        $this->favorites->add($user, $productId);

        return new Response(status: 204);
    }

    #[Route('/{productId}', name: 'api_favorites_remove', requirements: ['productId' => '\d+'], methods: ['DELETE'])]
    public function remove(int $productId): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $this->favorites->remove($user, $productId);

        return new Response(status: 204);
    }
}
