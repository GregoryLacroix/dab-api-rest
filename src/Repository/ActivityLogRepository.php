<?php

namespace App\Repository;

use App\Entity\ActivityLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ActivityLog> */
class ActivityLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ActivityLog::class);
    }

    /** Liste du back-office, du plus récent au plus ancien : rubrique (security, orders…) et recherche (e-mail, élément) facultatives. */
    public function search(?string $category, string $q): QueryBuilder
    {
        $qb = $this->createQueryBuilder('a')->orderBy('a.createdAt', 'DESC')->addOrderBy('a.id', 'DESC');
        if ($category !== null && isset(ActivityLog::CATEGORIES[$category])) {
            $actions = array_keys(array_filter(ActivityLog::ACTIONS, static fn (array $a) => $a[0] === $category));
            $qb->andWhere('a.action IN (:actions)')->setParameter('actions', $actions);
        }
        $q = trim($q);
        if ($q !== '') {
            $qb->andWhere('a.userEmail LIKE :q OR a.target LIKE :q OR a.ip LIKE :q')->setParameter('q', '%'.addcslashes($q, '%_').'%');
        }

        return $qb;
    }

    /** Supprime les lignes plus anciennes que $before ; renvoie le nombre de lignes supprimées. */
    public function purgeBefore(\DateTimeImmutable $before): int
    {
        return $this->createQueryBuilder('a')->delete()->where('a.createdAt < :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)->getQuery()->execute();
    }
}
