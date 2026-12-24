<?php

namespace App\Repository;

use App\Entity\RicochetScore;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<RicochetScore> */
class RicochetScoreRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RicochetScore::class);
    }

    public function findFor(User $user, string $month): ?RicochetScore
    {
        return $this->findOneBy(['user' => $user, 'month' => $month]);
    }

    /** @return RicochetScore[] classement du mois : meilleur score, puis le premier à l'avoir atteint */
    public function top(string $month, int $limit): array
    {
        return $this->createQueryBuilder('s')->join('s.user', 'u')->addSelect('u')
            ->where('s.month = :m')->andWhere('s.best > 0')->setParameter('m', $month)
            ->orderBy('s.best', 'DESC')->addOrderBy('s.bestAt', 'ASC')->addOrderBy('s.id', 'ASC')
            ->setMaxResults($limit)->getQuery()->getResult();
    }

    /** Rang d'un score dans le mois (1 = premier) */
    public function rankOf(RicochetScore $s): ?int
    {
        if ($s->getBest() <= 0 || $s->getBestAt() === null) {
            return null;
        }
        $better = (int) $this->createQueryBuilder('x')->select('COUNT(x.id)')
            ->where('x.month = :m')->andWhere('x.best > :b OR (x.best = :b AND x.bestAt < :at)')
            ->setParameter('m', $s->getMonth())->setParameter('b', $s->getBest())->setParameter('at', $s->getBestAt())
            ->getQuery()->getSingleScalarResult();

        return $better + 1;
    }

    public function countPlayers(string $month): int
    {
        return (int) $this->createQueryBuilder('s')->select('COUNT(s.id)')->where('s.month = :m')->andWhere('s.best > 0')
            ->setParameter('m', $month)->getQuery()->getSingleScalarResult();
    }
}
