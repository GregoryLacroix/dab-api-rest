<?php

namespace App\Controller;

use App\Entity\Order;
use App\Entity\User;
use App\Repository\OrderRepository;
use App\Repository\PromoCodeRepository;
use App\Entity\Money;
use App\Service\ReferralService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Parrainage : le code et le bilan du client (« Mon compte »), le suivi dans le back-office
final class ReferralController extends ApiController
{
    public function __construct(private readonly ReferralService $referral, private readonly OrderRepository $orders, private readonly PromoCodeRepository $promos)
    {
    }

    // { enabled, code, settings: { percent, minOrder, reward }, referred, rewards: [{ code, amount, balance, expiresAt }] }
    #[Route('/api/auth/me/referral', name: 'api_account_referral', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function mine(): JsonResponse
    {
        $user = $this->getUser();
        \assert($user instanceof User);
        if (!$this->referral->isEnabled()) {
            return new JsonResponse(['enabled' => false], 200, ['Cache-Control' => 'no-store']);
        }

        return new JsonResponse($this->referral->summary($user), 200, ['Cache-Control' => 'no-store']);
    }

    // Back-office : réglages et commandes des filleuls (avec le parrain et le bon offert)
    #[Route('/api/admin/referral', name: 'api_admin_referral', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function admin(): JsonResponse
    {
        $rows = array_map(function (Order $o) {
            $referrer = $this->promos->findByCode((string) $o->getPromoCode())?->getReferrer();

            return [
                'order' => $o->getReference(),
                'paidAt' => $o->getPaidAt()?->format(\DATE_ATOM),
                'customer' => $o->getCustomerName(),
                'discount' => Money::fromCents($o->getPromoCents()),
                'code' => $o->getPromoCode(),
                'referrer' => $referrer === null ? null : ['name' => $referrer->getName(), 'email' => $referrer->getEmail()],
                'reward' => $o->getReferralReward(),
            ];
        }, $this->orders->referred());

        return new JsonResponse(['enabled' => $this->referral->isEnabled(), 'settings' => $this->referral->settings(), 'data' => $rows]);
    }
}
