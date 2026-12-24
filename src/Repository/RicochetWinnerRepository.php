<?php

namespace App\Repository;

use App\Entity\RicochetWinner;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<RicochetWinner> */
class RicochetWinnerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RicochetWinner::class);
    }

    /** @return RicochetWinner[] */
    public function forMonth(string $month): array
    {
        return $this->createQueryBuilder('w')->join('w.user', 'u')->addSelect('u')->where('w.month = :m')->setParameter('m', $month)
            ->orderBy('w.rank', 'ASC')->getQuery()->getResult();
    }

    /** @return RicochetWinner[] */
    public function recent(int $limit = 36): array
    {
        return $this->createQueryBuilder('w')->join('w.user', 'u')->addSelect('u')
            ->orderBy('w.month', 'DESC')->addOrderBy('w.rank', 'ASC')->setMaxResults($limit)->getQuery()->getResult();
    }
}
