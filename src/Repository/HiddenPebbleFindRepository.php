<?php

namespace App\Repository;

use App\Entity\HiddenPebbleFind;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<HiddenPebbleFind> */
class HiddenPebbleFindRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HiddenPebbleFind::class);
    }

    public function countForWeek(string $week): int
    {
        return $this->count(['weekKey' => $week]);
    }

    public function findForUser(User $user, string $week): ?HiddenPebbleFind
    {
        return $this->findOneBy(['user' => $user, 'weekKey' => $week]);
    }

    public function findOneByWeekRank(string $week, int $rank): ?HiddenPebbleFind
    {
        return $this->findOneBy(['weekKey' => $week, 'rank' => $rank]);
    }

    public function countForUser(User $user): int
    {
        return $this->count(['user' => $user]);
    }

    /** @return HiddenPebbleFind[] les dernières trouvailles (toutes semaines), les plus récentes d'abord */
    public function recent(int $limit = 60): array
    {
        return $this->createQueryBuilder('f')->join('f.user', 'u')->addSelect('u')
            ->orderBy('f.foundAt', 'DESC')->setMaxResults($limit)->getQuery()->getResult();
    }
}
