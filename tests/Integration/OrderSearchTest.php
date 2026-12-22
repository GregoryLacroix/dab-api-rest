<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Repository\OrderRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// Recherche de commandes par numéro : « CMD » seul, début de numéro, numéro complet
final class OrderSearchTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
    }

    public function testReferencePrefixes(): void
    {
        $refs = [];
        for ($i = 0; $i < 3; ++$i) {
            $o = (new Order())->setCustomer('Marie Durand', 'marie@example.test')->setTotalCents(2500)->setItems([['productId' => 1, 'name' => 'Galet', 'price' => 25, 'qty' => 1]]);
            $this->em->persist($o);
            $this->em->flush();
            $refs[] = $o->getReference();
        }
        $repo = static::getContainer()->get(OrderRepository::class);
        $find = fn (string $q) => array_map(static fn (Order $o) => $o->getReference(), $repo->search(null, $q)->getQuery()->getResult());

        self::assertCount(3, $find('CMD'), '« CMD » seul : toutes les commandes');
        self::assertCount(3, $find('cmd-'));
        self::assertCount(3, $find('CMD-10'), 'début de numéro (les premières commandes sont CMD-1001…)');
        self::assertSame([$refs[1]], $find($refs[1]), 'numéro complet : une seule commande');
        self::assertSame([], $find('CMD-9'), 'aucun numéro ne commence par 9');
        self::assertCount(3, $find('durand'), 'la recherche par nom marche toujours');
    }
}
