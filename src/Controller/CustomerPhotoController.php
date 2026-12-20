<?php

namespace App\Controller;

use App\Entity\CustomerPhoto;
use App\Entity\User;
use App\Repository\CustomerPhotoRepository;
use App\Service\CustomerPhotoService;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// « Vos galets chez vous » : galerie publique (si la rubrique est activée), envoi par les clients, modération
final class CustomerPhotoController extends ApiController
{
    public function __construct(
        private readonly CustomerPhotoRepository $photos,
        private readonly CustomerPhotoService $service,
        private readonly SiteContent $content,
        #[Autowire(service: 'limiter.review')] private readonly RateLimiterFactory $limiter,
    ) {
    }

    // Public : ?page=1&perPage=24&productId=… -> { enabled, data, meta } ; rubrique désactivée -> liste vide
    #[Route('/api/customer-photos', name: 'api_customer_photos', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        if (!$this->content->isEnabled('customerPhotos')) {
            return new JsonResponse(['enabled' => false, 'data' => [], 'meta' => ['page' => 1, 'perPage' => 24, 'total' => 0, 'pageCount' => 1]]);
        }
        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = min(60, max(1, (int) $request->query->get('perPage', 24)));
        $productId = $request->query->getInt('productId') ?: null;
        $paginator = new Paginator($this->photos->approved($productId)->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage), true);
        $total = \count($paginator);

        return new JsonResponse([
            'enabled' => true,
            'data' => array_map(static fn (CustomerPhoto $p) => $p->toPublicArray(), iterator_to_array($paginator, false)),
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => $total, 'pageCount' => max(1, (int) ceil($total / $perPage))],
        ], 200, ['Cache-Control' => 'no-cache']);
    }

    // Client connecté : ses photos, et les galets qu'il peut photographier -> { enabled, eligible, products, data }
    #[Route('/api/customer-photos/mine', name: 'api_customer_photos_mine', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function mine(): JsonResponse
    {
        $user = $this->user();
        $products = $this->service->purchasedProducts($user);

        return new JsonResponse([
            'enabled' => $this->content->isEnabled('customerPhotos'),
            'eligible' => $products !== [],
            'products' => $products,
            'data' => array_map(static fn (CustomerPhoto $p) => $p->toPublicArray() + ['status' => $p->getStatus()], $this->photos->forUser($user)),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    // multipart/form-data : photo, caption?, productId?, consent
    #[Route('/api/customer-photos', name: 'api_customer_photos_create', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function create(Request $request): JsonResponse
    {
        if (!$this->content->isEnabled('customerPhotos')) {
            throw new NotFoundHttpException('Cette rubrique n’est pas ouverte pour le moment.');
        }
        $user = $this->user();
        $this->throttle($this->limiter, 'photo'.$user->getId());
        $lang = $request->getPreferredLanguage(['fr', 'en']) === 'en' ? 'en' : 'fr';
        $photo = $this->service->submit($user, $request->request->all(), $request->files->get('photo'), $lang);

        return new JsonResponse($photo->toPublicArray() + ['status' => $photo->getStatus()], 201);
    }

    // Le client retire sa photo
    #[Route('/api/customer-photos/{id}', name: 'api_customer_photos_delete_own', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function deleteOwn(int $id): Response
    {
        $photo = $this->photos->find($id);
        if ($photo === null || $photo->getUser()?->getId() !== $this->user()->getId()) {
            throw new NotFoundHttpException('Photo introuvable.');
        }
        $this->service->delete($photo);

        return new Response(null, 204);
    }

    // --- Back-office

    // ?status=pending|approved|rejected&page=…
    #[Route('/api/admin/customer-photos', name: 'api_admin_customer_photos', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminIndex(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = min(60, max(1, (int) $request->query->get('perPage', 24)));
        $paginator = new Paginator($this->photos->forAdmin($request->query->getString('status') ?: null)->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage), true);
        $total = \count($paginator);

        return new JsonResponse([
            'enabled' => $this->content->isEnabled('customerPhotos'),
            'pending' => $this->photos->countPending(),
            'data' => array_map(static fn (CustomerPhoto $p) => $p->toArray(), iterator_to_array($paginator, false)),
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => $total, 'pageCount' => max(1, (int) ceil($total / $perPage))],
        ]);
    }

    // { status: approved | rejected | pending }
    #[Route('/api/admin/customer-photos/{id}', name: 'api_admin_customer_photos_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminUpdate(int $id, Request $request): JsonResponse
    {
        $photo = $this->photos->find($id) ?? throw new NotFoundHttpException('Photo introuvable.');
        $status = $this->body($request)['status'] ?? null;
        if (!\in_array($status, [CustomerPhoto::APPROVED, CustomerPhoto::REJECTED, CustomerPhoto::PENDING], true)) {
            throw new ValidationFailedException(['status' => 'Statut invalide.']);
        }
        $this->service->moderate($photo, $status);

        return new JsonResponse($photo->toArray());
    }

    // { reply: "…" } (vide pour effacer la réponse)
    #[Route('/api/admin/customer-photos/{id}/reply', name: 'api_admin_customer_photos_reply', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminReply(int $id, Request $request): JsonResponse
    {
        $photo = $this->photos->find($id) ?? throw new NotFoundHttpException('Photo introuvable.');
        $this->service->reply($photo, $this->body($request)['reply'] ?? '');

        return new JsonResponse($photo->toArray());
    }

    #[Route('/api/admin/customer-photos/{id}', name: 'api_admin_customer_photos_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminDelete(int $id): Response
    {
        $this->service->delete($this->photos->find($id) ?? throw new NotFoundHttpException('Photo introuvable.'));

        return new Response(null, 204);
    }

    private function user(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }
}
