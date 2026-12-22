<?php

namespace App\Controller;

use App\Entity\Poll;
use App\Entity\User;
use App\Service\PollService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Vote du prochain motif : page publique (/vote), encadré d'accueil, gestion dans le back-office
final class PollController extends ApiController
{
    public function __construct(
        private readonly PollService $service,
        #[Autowire(service: 'limiter.poll_vote')] private readonly RateLimiterFactory $limiter,
    ) {
    }

    /** ?voter=<clé du navigateur> -> { enabled, poll (mis en avant, avec mon vote), history } */
    #[Route('/api/polls', name: 'api_polls', methods: ['GET'])]
    public function overview(Request $request): JsonResponse
    {
        $voter = $request->query->get('voter');

        return new JsonResponse($this->service->overview(\is_string($voter) ? $voter : null), 200, ['Cache-Control' => 'no-store']);
    }

    /** { option, voter } -> résultats du vote */
    #[Route('/api/polls/{id}/vote', name: 'api_polls_vote', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function vote(int $id, Request $request): JsonResponse
    {
        $this->throttle($this->limiter, $request->getClientIp() ?? 'unknown');
        $user = $this->getUser();
        $lang = $request->getPreferredLanguage(['fr', 'en']) ?? 'fr';

        return new JsonResponse($this->service->vote($id, $this->body($request), $request->getClientIp(), $user instanceof User ? $user : null, $lang), 201);
    }

    /** { voter, email, consent } : prévenir de la mise en vente du galet gagnant */
    #[Route('/api/polls/{id}/subscribe', name: 'api_polls_subscribe', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function subscribe(int $id, Request $request): JsonResponse
    {
        $this->throttle($this->limiter, $request->getClientIp() ?? 'unknown');
        $this->service->subscribe($id, $this->body($request));

        return new JsonResponse(['subscribed' => true]);
    }

    // --- Back-office

    #[Route('/api/admin/polls', name: 'api_admin_polls', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function list(): JsonResponse
    {
        return new JsonResponse(['enabled' => $this->service->isEnabled(), 'data' => $this->service->adminList()], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/admin/polls', name: 'api_admin_polls_create', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function create(Request $request): JsonResponse
    {
        $this->service->save(null, $this->body($request));

        return new JsonResponse(['data' => $this->service->adminList()], 201);
    }

    #[Route('/api/admin/polls/{id}', name: 'api_admin_polls_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function update(int $id, Request $request): JsonResponse
    {
        $this->service->save($this->poll($id), $this->body($request));

        return new JsonResponse(['data' => $this->service->adminList()]);
    }

    #[Route('/api/admin/polls/{id}', name: 'api_admin_polls_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    public function delete(int $id): JsonResponse
    {
        $this->service->delete($this->poll($id));

        return new JsonResponse(null, 204);
    }

    /** { productId } : galet gagnant en vente -> produit relié, votants prévenus -> { sent } */
    #[Route('/api/admin/polls/{id}/announce', name: 'api_admin_polls_announce', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function announce(int $id, Request $request): JsonResponse
    {
        $sent = $this->service->announce($this->poll($id), (int) ($this->body($request)['productId'] ?? 0));

        return new JsonResponse(['sent' => $sent, 'data' => $this->service->adminList()]);
    }

    private function poll(int $id): Poll
    {
        return $this->service->find($id) ?? throw new NotFoundHttpException('Vote introuvable.');
    }
}
