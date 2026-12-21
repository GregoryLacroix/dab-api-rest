<?php

namespace App\Repository;

use App\Entity\GiftMessage;
use App\Entity\Order;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<GiftMessage> */
class GiftMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GiftMessage::class);
    }

    public function forOrder(Order $order): ?GiftMessage
    {
        return $order->getId() === null ? null : $this->findOneBy(['order' => $order]);
    }

    /**
     * Messages de plusieurs commandes, rangés par id de commande (« Mon compte »).
     *
     * @param Order[] $orders
     * @return array<int, GiftMessage>
     */
    public function forOrders(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $byOrder = [];
        foreach ($this->findBy(['order' => $orders]) as $m) {
            $byOrder[(int) $m->getOrder()->getId()] = $m;
        }

        return $byOrder;
    }

    /** @return array{0: GiftMessage[], 1: int} les plus récents d'abord */
    public function latest(int $page, int $perPage): array
    {
        $total = (int) $this->count([]);
        $items = $this->createQueryBuilder('m')->orderBy('m.updatedAt', 'DESC')->addOrderBy('m.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

        return [$items, $total];
    }

    /** @return GiftMessage[] messages écrits avant la date (fin de conservation) */
    public function olderThan(\DateTimeImmutable $cut): array
    {
        return $this->createQueryBuilder('m')->where('m.createdAt < :cut')->setParameter('cut', $cut)->getQuery()->getResult();
    }
}
