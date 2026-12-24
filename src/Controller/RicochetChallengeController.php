<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\RicochetChallengeService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Défi ricochets du mois : classement (public), lancer compté (client connecté), suivi et renvoi d'e-mail (back-office)
final class RicochetChallengeController extends ApiController
{
    public function __construct(
        private readonly RicochetChallengeService $challenge,
        #[Autowire(service: 'limiter.ricochet')] private readonly RateLimiterFactory $limiter,
    ) {
    }

    // { enabled, month, monthEnds, winners, amount, minOrder, validDays, dailyThrows, players, leaderboard, mine, lastMonth }
    #[Route('/api/ricochet', name: 'api_ricochet', methods: ['GET'])]
    public function summary(): JsonResponse
    {
        $user = $this->getUser();

        return new JsonResponse($this->challenge->summary($user instanceof User ? $user : null), 200, ['Cache-Control' => 'no-store']);
    }

    // { power: 0…1 } → { skips, best, rank, throwsLeft, record } : le nombre de ricochets est calculé ici
    #[Route('/api/ricochet/throw', name: 'api_ricochet_throw', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function throw(Request $request): JsonResponse
    {
        $user = $this->getUser();
        \assert($user instanceof User);
        $this->throttle($this->limiter, 'u'.$user->getId());
        try {
            return new JsonResponse($this->challenge->throw($user, $this->body($request)['power'] ?? null));
        } catch (\DomainException $e) {
            throw match ($e->getMessage()) {
                'disabled' => new NotFoundHttpException('Le défi ricochets n’est pas actif.'),
                'power' => new BadRequestHttpException('Lancer invalide.'),
                'fast' => new TooManyRequestsHttpException(2, 'Doucement : attendez que le galet ait fini de ricocher.'),
                default => new ConflictHttpException('Vous avez fait tous vos lancers comptés pour aujourd’hui. Revenez demain !'),
            };
        }
    }

    #[Route('/api/admin/ricochet', name: 'api_admin_ricochet', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function admin(): JsonResponse
    {
        return new JsonResponse($this->challenge->admin(), 200, ['Cache-Control' => 'no-store']);
    }

    // { month, rank } → { sent, email, error }
    #[Route('/api/admin/ricochet/resend', name: 'api_admin_ricochet_resend', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function resend(Request $request): JsonResponse
    {
        $data = $this->body($request);
        try {
            return new JsonResponse($this->challenge->resend((string) ($data['month'] ?? ''), (int) ($data['rank'] ?? 0)));
        } catch (\DomainException) {
            throw new NotFoundHttpException('Ce gagnant ou son code n’existe plus.');
        }
    }
}
