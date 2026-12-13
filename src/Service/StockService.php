<?php

namespace App\Service;

use App\Entity\Order;
use App\Entity\Product;
use App\Repository\OrderRepository;
use App\Repository\WorkshopRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

// Stock des pièces uniques. Une commande RÉSERVE les pièces dès sa création (même « en attente de paiement » : la page de
// paiement dure 31 minutes) ; la réservation est rendue si le paiement échoue, expire ou si la commande est annulée avant envoi.
// Le décompte est fait par une requête atomique (« retirer N SI stock >= N ») : deux clients ne peuvent jamais acheter la même pièce.
final class StockService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OrderRepository $orders,
        private readonly WorkshopRepository $workshops,
        private readonly WorkshopWaitlistNotifier $waitlist,
    ) {
    }

    /**
     * À appeler DANS la transaction de création de la commande : retire les quantités, ou lève une 409 si une pièce manque.
     *
     * @param array<int, int> $qtyById produit => quantité
     */
    public function reserve(array $qtyById, string $locale = 'fr'): void
    {
        ksort($qtyById); // toujours dans le même ordre : pas de blocage croisé entre deux commandes simultanées
        foreach ($qtyById as $id => $qty) {
            $done = $this->em->createQueryBuilder()->update(Product::class, 'p')
                ->set('p.stock', 'p.stock - :qty')
                ->where('p.id = :id')->andWhere('p.stock >= :qty')
                ->setParameter('qty', $qty)->setParameter('id', $id)
                ->getQuery()->execute();
            if ($done !== 1) {
                $name = $this->em->getRepository(Product::class)->find($id)?->getName() ?? '#'.$id;
                throw new ConflictHttpException($locale === 'en'
                    ? sprintf('Sorry, “%s” is no longer available in the requested quantity. It may have just been sold.', $name)
                    : sprintf('Désolé, « %s » n’est plus disponible dans la quantité demandée : la pièce vient peut-être d’être vendue.', $name));
            }
        }
    }

    /**
     * Remet en vente les pièces d'une commande (idempotent : sans effet si déjà fait).
     * Les quantités déjà remises en stock lors d'un remboursement partiel ne sont pas rendues une deuxième fois.
     */
    public function release(Order $order): void
    {
        if (!$this->orders->claimStockRelease($order)) {
            return;
        }
        $already = $order->getRestockedQtyByIndex();
        foreach ($order->getItems() as $index => $item) {
            $this->add($item, (int) $item['qty'] - ($already[$index] ?? 0));
        }
        $this->afterSeatsFreed($order);
    }

    /** Places d'atelier rendues : les personnes en liste d'attente sont prévenues */
    private function afterSeatsFreed(Order $order): void
    {
        if ($order->getWorkshop() !== null) {
            $this->waitlist->notify($order->getWorkshop());
        }
    }

    /**
     * Remboursement partiel : remet en vente certaines lignes de la commande.
     *
     * @param array<int, int> $qtyByIndex index de ligne => quantité
     */
    public function restockLines(Order $order, array $qtyByIndex): void
    {
        $items = $order->getItems();
        foreach ($qtyByIndex as $index => $qty) {
            if (isset($items[$index])) {
                $this->add($items[$index], $qty);
            }
        }
        $this->afterSeatsFreed($order);
    }

    /** Ligne de commande : pièce de la boutique (stock du produit) ou place d'atelier (places de la session) */
    private function add(array $item, int $qty): void
    {
        if ($qty <= 0) {
            return;
        }
        if (isset($item['workshopId'])) {
            $this->workshops->releaseSeats((int) $item['workshopId'], $qty);

            return;
        }
        $productId = (int) ($item['productId'] ?? 0);
        $this->em->createQueryBuilder()->update(Product::class, 'p')
            ->set('p.stock', 'p.stock + :qty')
            ->where('p.id = :id')
            ->setParameter('qty', $qty)->setParameter('id', $productId)
            ->getQuery()->execute();
    }
}
