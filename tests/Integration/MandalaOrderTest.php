<?php

namespace App\Tests\Integration;

use App\Dto\OrderInput;
use App\Service\OrderService;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// « Mon mandala unique » : seuls les produits choisis se commandent avec un mandala, ils l'exigent, et les choix sont enregistrés
final class MandalaOrderTest extends KernelTestCase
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

    public function testMandalaIsRequiredValidatedAndSaved(): void
    {
        $mandala = $this->product(name: 'Galet mandala — moyen', priceCents: 3500);
        $other = $this->product(name: 'Galet tortue', priceCents: 2500);
        $this->em->flush();
        static::getContainer()->get(SiteContent::class)->update(['features' => ['mandala' => true], 'mandalaProducts' => [$mandala->getId()]]);
        $orders = static::getContainer()->get(OrderService::class);

        try {
            $orders->create($this->order($mandala->getId(), []), null);
            self::fail('sans mandala, le produit mandala ne se commande pas');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('items.0.custom', $e->violations);
        }
        try {
            $orders->create($this->order($other->getId(), ['mandala' => ['name' => 'Léa']]), null);
            self::fail('un produit ordinaire refuse un mandala');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('items.0.custom', $e->violations);
        }
        try {
            $orders->create($this->order($mandala->getId(), ['mandala' => ['name' => 'Léa', 'palette' => 'fluo', 'stone' => 'lagon']]), null);
            self::fail('une palette inconnue est refusée');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('items.0.custom.mandala', $e->violations);
        }

        $placed = $orders->create($this->order($mandala->getId(), ['mandala' => ['name' => 'Léa', 'date' => '2026-05-12', 'palette' => 'ocean', 'stone' => 'nuit']]), null);
        $item = $this->reload($placed->order)->getItems()[0];
        self::assertSame(['name' => 'Léa', 'date' => '2026-05-12', 'palette' => 'ocean', 'stone' => 'nuit'], $item['custom']['mandala']);
        self::assertSame('Mandala : Léa · 12/05/2026 · Océan, galet bleu nuit', $item['custom']['summary']);
        self::assertSame(3500, $this->reload($placed->order)->getTotalCents());
    }

    public function testDisabledPageRefusesMandalaOrders(): void
    {
        $mandala = $this->product(name: 'Galet mandala', priceCents: 3000);
        $this->em->flush();
        static::getContainer()->get(SiteContent::class)->update(['features' => ['mandala' => false], 'mandalaProducts' => [$mandala->getId()]]);
        $this->expectException(ValidationFailedException::class);
        static::getContainer()->get(OrderService::class)->create($this->order($mandala->getId(), ['mandala' => ['name' => 'Léa']]), null);
    }
}
