<?php

namespace App\Repository;

use App\Entity\Subscriber;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Subscriber> */
class SubscriberRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Subscriber::class);
    }

    public function findOneByEmail(string $email): ?Subscriber
    {
        return $this->findOneBy(['email' => mb_strtolower($email)]);
    }

    /** Liste du back-office : $status = 'confirmé' | 'en attente' | null */
    public function search(?string $status, ?string $q): QueryBuilder
    {
        $qb = $this->createQueryBuilder('s')->orderBy('s.id', 'DESC');
        if ($status === 'confirmé') {
            $qb->andWhere('s.confirmedAt IS NOT NULL');
        } elseif ($status === 'en attente') {
            $qb->andWhere('s.confirmedAt IS NULL');
        }
        if ($q !== null && trim($q) !== '') {
            $qb->andWhere('LOWER(s.email) LIKE :q')->setParameter('q', '%'.addcslashes(mb_strtolower(trim($q)), '%_\\').'%');
        }

        return $qb;
    }

    public function countConfirmed(): int
    {
        return (int) $this->createQueryBuilder('s')->select('COUNT(s.id)')->where('s.confirmedAt IS NOT NULL')->getQuery()->getSingleScalarResult();
    }

    public function countPending(): int
    {
        return (int) $this->createQueryBuilder('s')->select('COUNT(s.id)')->where('s.confirmedAt IS NULL')->getQuery()->getSingleScalarResult();
    }

    /** @return Subscriber[] abonnés confirmés suivants (identifiant croissant) */
    public function nextBatch(int $afterId, int $limit): array
    {
        return $this->createQueryBuilder('s')->where('s.confirmedAt IS NOT NULL')->andWhere('s.id > :id')->setParameter('id', $afterId)
            ->orderBy('s.id', 'ASC')->setMaxResults($limit)->getQuery()->getResult();
    }

    /** Inscriptions jamais confirmées après $days jours : supprimées (on ne garde pas des adresses sans accord) */
    public function purgePending(int $days): int
    {
        return (int) $this->createQueryBuilder('s')->delete()
            ->where('s.confirmedAt IS NULL')->andWhere('s.createdAt < :d')
            ->setParameter('d', new \DateTimeImmutable("-$days days", new \DateTimeZone('UTC')), Types::DATETIME_IMMUTABLE)
            ->getQuery()->execute();
    }
}
