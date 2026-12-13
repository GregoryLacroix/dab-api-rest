<?php

namespace App\Repository;

use App\Entity\Workshop;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Workshop> */
class WorkshopRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Workshop::class);
    }

    /** @return Workshop[] sessions publiées à venir, de la plus proche à la plus lointaine */
    public function upcoming(): array
    {
        return $this->createQueryBuilder('w')
            ->where('w.published = true AND w.cancelledAt IS NULL AND w.startsAt > :now')
            ->setParameter('now', self::nowParis(), Types::DATETIME_IMMUTABLE)
            ->orderBy('w.startsAt', 'ASC')->getQuery()->getResult();
    }

    /** @return Workshop[] back-office : à venir d'abord (de la plus proche), puis passées (de la plus récente) */
    public function forAdmin(bool $past): array
    {
        return $this->createQueryBuilder('w')
            ->where($past ? 'w.startsAt <= :now' : 'w.startsAt > :now')
            ->setParameter('now', self::nowParis(), Types::DATETIME_IMMUTABLE)
            ->orderBy('w.startsAt', $past ? 'DESC' : 'ASC')->getQuery()->getResult();
    }

    /** Prend $seats places SI elles sont libres (requête atomique : deux personnes ne peuvent pas avoir la dernière place). */
    public function reserveSeats(Workshop $workshop, int $seats): bool
    {
        return $this->createQueryBuilder('w')->update()
            ->set('w.booked', 'w.booked + :n')
            ->where('w.id = :id AND w.booked + :n <= w.capacity')
            ->setParameter('n', $seats)->setParameter('id', $workshop->getId())
            ->getQuery()->execute() === 1;
    }

    public function releaseSeats(int $workshopId, int $seats): void
    {
        if ($seats <= 0) {
            return;
        }
        $this->createQueryBuilder('w')->update()
            ->set('w.booked', 'CASE WHEN w.booked - :n < 0 THEN 0 ELSE w.booked - :n END')
            ->where('w.id = :id')
            ->setParameter('n', $seats)->setParameter('id', $workshopId)
            ->getQuery()->execute();
    }

    /** Places prises lues en base (après une mise à jour atomique) */
    public function bookedNow(int $workshopId): int
    {
        return (int) $this->createQueryBuilder('w')->select('w.booked')->where('w.id = :id')->setParameter('id', $workshopId)->getQuery()->getSingleScalarResult();
    }

    /** Les dates des sessions sont enregistrées en heure de Paris : on compare avec « maintenant » en heure de Paris */
    private static function nowParis(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone(Workshop::TZ));
    }
}
