<?php

namespace App\Tests\Integration;

use App\Entity\Category;
use App\Entity\Order;
use App\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

// Base SQLite jetable (var/test.db) recréée vide avant chaque test, et petits raccourcis pour créer des données.
trait DatabaseHelpers
{
    protected EntityManagerInterface $em;

    protected function resetDatabase(): void
    {
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool = new SchemaTool($this->em);
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
    }

    protected function product(string $name = 'Galet « Mer calme »', int $priceCents = 2500, int $stock = 1, ?int $weightG = null): Product
    {
        $category = $this->em->find(Category::class, 'galets');
        if ($category === null) {
            $category = (new Category())->setId('galets')->setName('Galets');
            $this->em->persist($category);
        }
        $product = (new Product())->setName($name)->setCategory($category)->setPriceCents($priceCents)->setStock($stock)
            ->setDescription('Galet peint à la main.')->setWeightG($weightG);
        $this->em->persist($product);
        $this->em->flush();

        return $product;
    }

    /** Stock lu directement en base (les mises à jour atomiques ne passent pas par les objets déjà chargés). */
    protected function stockOf(Product $product): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT stock FROM product WHERE id = ?', [$product->getId()]);
    }

    protected function orderCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM shop_order');
    }

    /** Recharge une commande depuis la base (après une requête HTTP ou une mise à jour atomique). */
    protected function reload(Order $order): Order
    {
        $this->em->clear();

        return $this->em->find(Order::class, $order->getId());
    }
}
