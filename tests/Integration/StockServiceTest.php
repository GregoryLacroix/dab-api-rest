<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Service\StockService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

// Pièces uniques : une pièce réservée ne peut pas être vendue une deuxième fois, et n'est jamais rendue deux fois.
final class StockServiceTest extends KernelTestCase
{
    use DatabaseHelpers;

    private StockService $stock;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
        $this->stock = static::getContainer()->get(StockService::class);
    }

    public function testReserveTakesThePiece(): void
    {
        $galet = $this->product(stock: 1);

        $this->stock->reserve([$galet->getId() => 1]);

        self::assertSame(0, $this->stockOf($galet));
    }

    public function testTheSamePieceCannotBeSoldTwice(): void
    {
        $galet = $this->product(name: 'Galet « Phare »', stock: 1);
        $this->stock->reserve([$galet->getId() => 1]);

        try {
            $this->stock->reserve([$galet->getId() => 1]);
            self::fail('La deuxième réservation aurait dû être refusée.');
        } catch (ConflictHttpException $e) {
            self::assertStringContainsString('Galet « Phare »', $e->getMessage());
        }
        self::assertSame(0, $this->stockOf($galet), 'le stock ne doit jamais devenir négatif');
    }

    public function testQuantityAboveStockIsRefused(): void
    {
        $galet = $this->product(stock: 2);

        $this->expectException(ConflictHttpException::class);
        $this->stock->reserve([$galet->getId() => 3], 'en');
    }

    public function testReleaseGivesThePieceBackOnlyOnce(): void
    {
        $galet = $this->product(stock: 0);
        $order = (new Order())->setCustomer('Marie Durand', 'marie@example.test')->setTotalCents(2500)
            ->setItems([['productId' => $galet->getId(), 'name' => $galet->getName(), 'price' => 25, 'qty' => 1]]);
        $this->em->persist($order);
        $this->em->flush();

        $this->stock->release($order);
        $this->stock->release($order); // webhook « expired » rejoué, annulation en double… : sans effet

        self::assertSame(1, $this->stockOf($galet));
    }
}
