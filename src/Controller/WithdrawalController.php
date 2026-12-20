<?php

namespace App\Controller;

use App\Entity\WithdrawalDeclaration;
use App\Repository\WithdrawalDeclarationRepository;
use App\Service\WithdrawalService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// « Renoncer au contrat ici » : déclaration de rétractation en ligne, sans compte ; suivi dans le back-office
final class WithdrawalController extends ApiController
{
    public function __construct(
        private readonly WithdrawalService $service,
        private readonly WithdrawalDeclarationRepository $declarations,
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'limiter.contact')] private readonly RateLimiterFactory $limiter,
    ) {
    }

    /** { firstName, lastName, email, orderRef, items, message, lang, website (piège à robots) } -> la déclaration enregistrée */
    #[Route('/api/withdrawals', name: 'api_withdrawals_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $this->throttle($this->limiter, 'withdrawal-'.($request->getClientIp() ?? 'unknown'));
        $body = $this->body($request);
        if (\is_string($body['website'] ?? null) && $body['website'] !== '') {
            throw new NotFoundHttpException(); // robot : rien n'est enregistré
        }
        $decl = $this->service->declare($body, (string) ($body['lang'] ?? 'fr'));

        return new JsonResponse($decl->toPublicArray(), 201, ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/admin/withdrawals', name: 'api_admin_withdrawals', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function list(Request $request): JsonResponse
    {
        return $this->paginate($this->declarations->search($request->query->get('status')), $request, static fn (WithdrawalDeclaration $w) => $w->toArray(), 20);
    }

    /** { handled: true|false } */
    #[Route('/api/admin/withdrawals/{id}', name: 'api_admin_withdrawals_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    #[IsGranted('ROLE_ADMIN')]
    public function update(int $id, Request $request): JsonResponse
    {
        $decl = $this->declarations->find($id) ?? throw new NotFoundHttpException('Déclaration introuvable.');
        $decl->setHandled(($this->body($request)['handled'] ?? false) === true);
        $this->em->flush();

        return new JsonResponse($decl->toArray());
    }
}
