<?php

namespace App\Controller;

use App\Entity\Money;
use App\Repository\ProductRepository;
use App\Service\DiscountService;
use App\Service\ShippingService;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Frais de port : informations publiques (pays livrés), devis du panier, réglages du back-office
#[Route('/api')]
final class ShippingController extends ApiController
{
    public function __construct(
        private readonly ShippingService $shipping,
        private readonly ProductRepository $products,
        private readonly DiscountService $discounts,
        private readonly SiteContent $content,
        #[Autowire(service: 'limiter.shipping_quote')] private readonly RateLimiterFactory $quoteLimiter,
    ) {
    }

    // { enabled, zones: [{ name, countries: ["FR"], freeFrom: 60|null }] }
    #[Route('/shipping', name: 'api_shipping_info', methods: ['GET'])]
    public function info(): JsonResponse
    {
        return new JsonResponse($this->shipping->publicInfo(), 200, ['Cache-Control' => 'public, max-age=60']);
    }

    // { country: "FR", items: [{ productId, qty }], codes?: [], shippingMethod?: "relay" }
    //   -> { enabled, methods: [{ id, shipping, zone, freeFrom }], shipping, zone, freeFrom } (shipping/zone/freeFrom : mode demandé, sinon le premier)
    #[Route('/shipping/quote', name: 'api_shipping_quote', methods: ['POST'])]
    public function quote(Request $request): JsonResponse
    {
        $this->throttle($this->quoteLimiter, $request->getClientIp() ?? 'unknown');
        $body = $this->body($request);

        $qty = [];
        foreach (\is_array($body['items'] ?? null) ? $body['items'] : [] as $row) {
            if (\is_array($row) && \is_int($row['productId'] ?? null) && \is_int($row['qty'] ?? null) && $row['qty'] > 0 && $row['qty'] <= 99) {
                $qty[$row['productId']] = ($qty[$row['productId']] ?? 0) + $row['qty'];
            }
        }
        $found = $this->products->findPublishedByIds(array_keys($qty));
        $items = 0;
        foreach ($qty as $id => $n) {
            if (isset($found[$id])) {
                $items += $found[$id]->getUnitCents() * $n;
            }
        }
        // Remise éventuelle : elle compte pour le seuil de livraison offerte (un code invalide est simplement ignoré ici)
        $bundle = $this->content->bundleDiscount((int) array_sum($qty), $items);
        $discount = $bundle['cents'];
        $codes = array_values(array_filter(\is_array($body['codes'] ?? null) ? array_slice($body['codes'], 0, 2) : [], 'is_string'));
        if ($codes !== []) {
            try {
                $r = $this->discounts->evaluate($codes, $items - $bundle['cents']);
                $discount = $bundle['cents'] + $r['promoCents'] + $r['giftCents'];
            } catch (ValidationFailedException) {
            }
        }

        $country = strtoupper(\is_string($body['country'] ?? null) ? $body['country'] : 'FR');
        if (!$this->shipping->get()['enabled']) {
            return new JsonResponse(['enabled' => false, 'methods' => [], 'shipping' => 0, 'zone' => null, 'freeFrom' => null]);
        }
        $methods = $this->shipping->quoteAll($this->shipping->weightOf($qty, $found), $items - $discount, $country);
        if ($methods === []) {
            // Aucun mode possible : même message qu'à la commande (pays non desservi, colis trop lourd)
            $this->shipping->quote($this->shipping->weightOf($qty, $found), $items - $discount, $country);
        }
        $wanted = \is_string($body['shippingMethod'] ?? null) ? $body['shippingMethod'] : null;
        $picked = array_values(array_filter($methods, static fn (array $m) => $m['id'] === $wanted))[0] ?? $methods[0];

        return new JsonResponse([
            'enabled' => true,
            'methods' => array_map(static fn (array $m) => ['id' => $m['id'], 'shipping' => Money::fromCents($m['cents']), 'zone' => $m['zone'], 'freeFrom' => $m['freeFrom']], $methods),
            'method' => $picked['id'],
            'shipping' => Money::fromCents($picked['cents']),
            'zone' => $picked['zone'],
            'freeFrom' => $picked['freeFrom'],
        ]);
    }

    #[Route('/admin/shipping', name: 'api_shipping_admin_get', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminGet(): JsonResponse
    {
        return new JsonResponse($this->shipping->get());
    }

    #[Route('/admin/shipping', name: 'api_shipping_admin_put', methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminPut(Request $request): JsonResponse
    {
        return new JsonResponse($this->shipping->update($this->body($request)));
    }
}
