<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\ReturnRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ReturnRequest> */
class ReturnRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ReturnRequest::class);
    }

    /** @return ReturnRequest[] */
    public function forOrder(Order $order): array
    {
        return $this->findBy(['order' => $order], ['id' => 'ASC']);
    }

    /** @return ReturnRequest[] back-office : en cours d'abord (les plus anciennes en premier), puis les autres (les plus récentes) */
    public function forAdmin(bool $open): array
    {
        return $this->createQueryBuilder('r')->join('r.order', 'o')->addSelect('o')
            ->where($open ? 'r.status IN (:s)' : 'r.status NOT IN (:s)')->setParameter('s', ReturnRequest::OPEN)
            ->orderBy('r.id', $open ? 'ASC' : 'DESC')->setMaxResults(200)->getQuery()->getResult();
    }

    /** Demandes en attente de décision (pastille du back-office) */
    public function countNew(): int
    {
        return $this->count(['status' => ReturnRequest::REQUESTED]);
    }

    public function countOpen(): int
    {
        return (int) $this->createQueryBuilder('r')->select('COUNT(r.id)')->where('r.status IN (:s)')
            ->setParameter('s', ReturnRequest::OPEN)->getQuery()->getSingleScalarResult();
    }
}
