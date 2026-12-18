<?php

namespace App\Controller;

use App\Entity\Product;
use App\Service\GiftFinderService;
use App\Service\ValidationFailedException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

// Trouveur de cadeau (public) : les questions viennent du contenu du site (/api/content), ce point d'entrée calcule les suggestions
final class GiftFinderController extends ApiController
{
    public function __construct(private readonly GiftFinderService $finder)
    {
    }

    /** Corps : { picks: [indice de réponse | null, …], budget: 'u15'|'15-30'|'30-50'|'50+'|null, personalized: bool } -> { enabled, fallback, data } */
    #[Route('/api/gift-finder', name: 'api_gift_finder', methods: ['POST'])]
    public function suggest(Request $request): JsonResponse
    {
        if (!$this->finder->isEnabled()) {
            return new JsonResponse(['enabled' => false, 'fallback' => false, 'data' => []]);
        }
        $body = json_decode($request->getContent(), true);
        $body = \is_array($body) ? $body : [];
        $picks = $body['picks'] ?? [];
        $budget = $body['budget'] ?? null;
        if (!\is_array($picks) || \count($picks) > 10 || array_filter($picks, static fn ($v) => $v !== null && !\is_int($v)) !== []) {
            throw new ValidationFailedException(['picks' => 'Réponses invalides.']);
        }
        if ($budget !== null && !\array_key_exists($budget, GiftFinderService::BUDGETS)) {
            throw new ValidationFailedException(['budget' => 'Budget invalide.']);
        }

        $result = $this->finder->suggest(array_values($picks), $budget, ($body['personalized'] ?? false) === true);

        return new JsonResponse([
            'enabled' => true,
            'fallback' => $result['fallback'],
            'data' => array_map(static fn (Product $p) => $p->toArray(), $result['products']),
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
