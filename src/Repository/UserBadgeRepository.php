<?php

namespace App\Repository;

use App\Entity\User;
use App\Entity\UserBadge;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<UserBadge> */
class UserBadgeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserBadge::class);
    }

    /** @return array<string, UserBadge> badges d'un client, par identifiant de badge */
    public function forUser(User $user): array
    {
        $out = [];
        foreach ($this->findBy(['user' => $user]) as $b) {
            $out[$b->getBadge()] = $b;
        }

        return $out;
    }

    /** @return array<string, int> nombre de clients par badge */
    public function counts(): array
    {
        $rows = $this->createQueryBuilder('b')->select('b.badge AS badge, COUNT(b.id) AS n')->groupBy('b.badge')->getQuery()->getArrayResult();

        return array_column(array_map(static fn (array $r) => [$r['badge'], (int) $r['n']], $rows), 1, 0);
    }

    /** @return UserBadge[] derniers badges récompensés par un bon d'achat */
    public function latestRewards(int $limit = 20): array
    {
        return $this->createQueryBuilder('b')->join('b.user', 'u')->addSelect('u')
            ->where('b.rewardCode IS NOT NULL')->orderBy('b.earnedAt', 'DESC')->setMaxResults($limit)->getQuery()->getResult();
    }
}
