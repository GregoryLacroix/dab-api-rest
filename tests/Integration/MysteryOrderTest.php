<?php

namespace App\Tests\Integration;

use App\Dto\OrderInput;
use App\Service\OrderService;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// Galet mystère : thème obligatoire et choisi parmi ceux du back-office ; option désactivée = produit indisponible
final class MysteryOrderTest extends KernelTestCase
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
            'customer' => ['name' => 'Marie Durand', 'email' => 'marie@example.test'],
            'items' => [['productId' => $productId, 'qty' => 1, 'custom' => $custom]],
            'acceptTerms' => true,
            'country' => 'FR',
        ]);
    }

    private function mysteryProduct(): int
    {
        $p = $this->product(name: 'Galet mystère', priceCents: 2000)->setMystery(true);
        $this->em->flush();

        return $p->getId();
    }

    public function testThemeIsRequiredAndSaved(): void
    {
        static::getContainer()->get(SiteContent::class)->update(['features' => ['mystery' => true]]);
        $orders = static::getContainer()->get(OrderService::class);
        $id = $this->mysteryProduct();

        try {
            $orders->create($this->order($id, []), null);
            self::fail('sans thème, la commande est refusée');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('items.0.custom.theme', $e->violations);
        }
        try {
            $orders->create($this->order($id, ['theme' => 'Dinosaures']), null);
            self::fail('un thème inconnu est refusé');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('items.0.custom.theme', $e->violations);
        }

        $placed = $orders->create($this->order($id, ['theme' => 'animals', 'note' => 'Elle adore les chats']), null);
        $item = $this->reload($placed->order)->getItems()[0];
        self::assertSame('Animaux', $item['custom']['theme'], 'thème enregistré avec son nom français');
        self::assertSame('Elle adore les chats', $item['custom']['note']);
        self::assertStringContainsString('Thème mystère : Animaux', $item['custom']['summary']);
        self::assertSame(2000, $this->reload($placed->order)->getTotalCents());
    }

    public function testDisabledOptionMakesTheProductUnavailable(): void
    {
        $id = $this->mysteryProduct();
        $this->expectException(ValidationFailedException::class);
        static::getContainer()->get(OrderService::class)->create($this->order($id, ['theme' => 'Animaux']), null);
    }
}
