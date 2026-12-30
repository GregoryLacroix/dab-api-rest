<?php

namespace App\Tests\Integration;

use App\Dto\OrderInput;
use App\Service\OrderService;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// « Mon prénom en galets » : produits choisis seulement, texte et couleurs vérifiés, prix = prix d'un galet × nombre de galets
final class NameStonesOrderTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
    }

    private function order(int $productId, array $custom): OrderInput
    {
        return OrderInput::fromArray([
            'customer' => ['name' => 'Sophie Martin', 'email' => 'sophie@example.test'],
            'items' => [['productId' => $productId, 'qty' => 1, 'custom' => $custom]],
            'acceptTerms' => true,
            'country' => 'FR',
        ]);
    }

    public function testLettersArePricedPerPebbleValidatedAndSaved(): void
    {
        $letter = $this->product(name: 'Galet lettre', priceCents: 800);
        $other = $this->product(name: 'Galet tortue', priceCents: 2500);
        $this->em->flush();
        static::getContainer()->get(SiteContent::class)->update(['features' => ['nameStones' => true], 'letterProducts' => [$letter->getId()]]);
        $orders = static::getContainer()->get(OrderService::class);

        foreach ([
            [$letter->getId(), [], 'items.0.custom'],
            [$other->getId(), ['letters' => ['text' => 'Léa']], 'items.0.custom'],
            [$letter->getId(), ['letters' => ['text' => '!!']], 'items.0.custom.letters.text'],
            [$letter->getId(), ['letters' => ['text' => 'Maximilienneeeee']], 'items.0.custom.letters.text'],
            [$letter->getId(), ['letters' => ['text' => 'Léa', 'palette' => 'fluo']], 'items.0.custom.letters'],
            [$letter->getId(), ['letters' => ['text' => 'Léa', 'font' => 'gothique']], 'items.0.custom.letters'],
        ] as [$id, $custom, $key]) {
            try {
                $orders->create($this->order($id, $custom), null);
                self::fail('commande refusée attendue : '.$key);
            } catch (ValidationFailedException $e) {
                self::assertArrayHasKey($key, $e->violations);
            }
        }

        $placed = $orders->create($this->order($letter->getId(), ['letters' => ['text' => 'tom <3 inès', 'palette' => 'nuit', 'decor' => 'dots', 'font' => 'elegante']]), null);
        $order = $this->reload($placed->order);
        $item = $order->getItems()[0];
        self::assertSame(['text' => 'TOM ♥ INÈS', 'count' => 8, 'palette' => 'nuit', 'decor' => 'dots', 'font' => 'elegante'], $item['custom']['letters']);
        self::assertSame('Prénom en galets : TOM ♥ INÈS (8 galets) · Galets noirs, lettres élégantes, bordure de points', $item['custom']['summary']);
        self::assertSame(6400, $order->getTotalCents()); // 8 galets × 8 €
    }

    public function testDisabledPageRefusesLetterOrders(): void
    {
        $letter = $this->product(name: 'Galet lettre', priceCents: 800);
        $this->em->flush();
        static::getContainer()->get(SiteContent::class)->update(['features' => ['nameStones' => false], 'letterProducts' => [$letter->getId()]]);
        $this->expectException(ValidationFailedException::class);
        static::getContainer()->get(OrderService::class)->create($this->order($letter->getId(), ['letters' => ['text' => 'Léa']]), null);
    }
}
