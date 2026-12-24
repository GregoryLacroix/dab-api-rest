<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\HiddenPebbleService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Galet caché : indice et règles (public), « est-il sur cette page ? », réclamation du bon (client connecté), suivi (back-office)
final class HiddenPebbleController extends ApiController
{
    public function __construct(
        private readonly HiddenPebbleService $game,
        #[Autowire(service: 'limiter.hidden_pebble')] private readonly RateLimiterFactory $limiter,
    ) {
    }

    // { enabled, winners, amount, minOrder, validDays, remaining, weekEnds, hint: { page, letter }, mine: { found, code, total } | null }
    #[Route('/api/hidden-pebble', name: 'api_hidden_pebble', methods: ['GET'])]
    public function summary(): JsonResponse
    {
        $user = $this->getUser();

        return new JsonResponse($this->game->summary($user instanceof User ? $user : null), 200, ['Cache-Control' => 'no-store']);
    }

    // ?page=product&id=12 → { here: false } ou { here: true, x, y, token, remaining } (x, y en % de la zone de contenu)
    #[Route('/api/hidden-pebble/here', name: 'api_hidden_pebble_here', methods: ['GET'])]
    public function here(Request $request): JsonResponse
    {
        $this->throttle($this->limiter, $request->getClientIp() ?? 'unknown');
        $page = (string) $request->query->get('page', '');
        $id = $request->query->get('id');
        $spot = \in_array($page, HiddenPebbleService::PAGES, true) ? $this->game->here($page, is_numeric($id) ? (int) $id : null) : null;

        return new JsonResponse($spot === null ? ['here' => false] : ['here' => true] + $spot, 200, ['Cache-Control' => 'no-store']);
    }

    // { token, lang } → { code, amount, minOrder, endsAt } ; 409 si déjà gagné cette semaine ou si tous les bons sont partis
    #[Route('/api/hidden-pebble/claim', name: 'api_hidden_pebble_claim', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function claim(Request $request): JsonResponse
    {
        $user = $this->getUser();
        \assert($user instanceof User);
        $data = $this->body($request);
        try {
            $result = $this->game->claim($user, (string) ($data['token'] ?? ''), ($data['lang'] ?? 'fr') === 'en' ? 'en' : 'fr');
        } catch (\DomainException $e) {
            throw match ($e->getMessage()) {
                'disabled' => new NotFoundHttpException('Le jeu du galet caché n’est pas actif.'),
                'token' => new BadRequestHttpException('Ce galet n’est plus là : il a changé de cachette.'),
                'already' => new ConflictHttpException('Vous avez déjà trouvé le galet cette semaine. Rendez-vous lundi !'),
                default => new ConflictHttpException('Trop tard : tous les bons de la semaine ont été gagnés. Rendez-vous lundi !'),
            };
        }

        return new JsonResponse($result, 201);
    }

    // { week, rank } → { sent, email } : e-mail du bon renvoyé tout de suite (sent = false si le serveur d'envoi l'a refusé)
    #[Route('/api/admin/hidden-pebble/resend', name: 'api_admin_hidden_pebble_resend', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function resend(Request $request): JsonResponse
    {
        $data = $this->body($request);
        try {
            return new JsonResponse($this->game->resend((string) ($data['week'] ?? ''), (int) ($data['rank'] ?? 0)));
        } catch (\DomainException) {
            throw new NotFoundHttpException('Ce gagnant ou son code n’existe plus.');
        }
    }

    #[Route('/api/admin/hidden-pebble', name: 'api_admin_hidden_pebble', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function admin(): JsonResponse
    {
        return new JsonResponse($this->game->admin(), 200, ['Cache-Control' => 'no-store']);
    }
}
