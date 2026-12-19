<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\ProgressBook;
use App\Entity\QuoteRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ProgressBook> */
class ProgressBookRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProgressBook::class);
    }

    public function forOrder(Order $order): ?ProgressBook
    {
        return $this->findOneBy(['order' => $order]);
    }

    public function forQuote(QuoteRequest $quote): ?ProgressBook
    {
        return $this->findOneBy(['quote' => $quote]);
    }

    /**
     * Carnets d'une personne : ses commandes et ses devis.
     *
     * @param Order[]        $orders
     * @param QuoteRequest[] $quotes
     * @return ProgressBook[]
     */
    public function forPerson(array $orders, array $quotes): array
    {
        if ($orders === [] && $quotes === []) {
            return [];
        }
        $qb = $this->createQueryBuilder('b')->orderBy('b.updatedAt', 'DESC');
        $or = $qb->expr()->orX();
        if ($orders !== []) {
            $or->add('b.order IN (:orders)');
            $qb->setParameter('orders', $orders);
        }
        if ($quotes !== []) {
            $or->add('b.quote IN (:quotes)');
            $qb->setParameter('quotes', $quotes);
        }

        return $qb->where($or)->getQuery()->getResult();
    }

    /** @return array{0: ProgressBook[], 1: int} carnets les plus récemment mis à jour (back-office) */
    public function latest(int $page, int $perPage): array
    {
        $total = (int) $this->createQueryBuilder('b')->select('COUNT(b.id)')->getQuery()->getSingleScalarResult();
        $items = $this->createQueryBuilder('b')->orderBy('b.updatedAt', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

        return [$items, $total];
    }
}
