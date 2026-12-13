<?php

namespace App\Repository;

use App\Entity\Workshop;
use App\Entity\WorkshopWaitlist;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<WorkshopWaitlist> */
class WorkshopWaitlistRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WorkshopWaitlist::class);
    }

    /** @return WorkshopWaitlist[] inscrits pas encore prévenus, du plus ancien au plus récent */
    public function waiting(Workshop $workshop): array
    {
        return $this->createQueryBuilder('l')->where('l.workshop = :w AND l.notifiedAt IS NULL')
            ->setParameter('w', $workshop)->orderBy('l.id', 'ASC')->getQuery()->getResult();
    }

    /** @return WorkshopWaitlist[] */
    public function forWorkshop(Workshop $workshop): array
    {
        return $this->findBy(['workshop' => $workshop], ['id' => 'ASC']);
    }

    public function countWaiting(Workshop $workshop): int
    {
        return (int) $this->createQueryBuilder('l')->select('COUNT(l.id)')->where('l.workshop = :w AND l.notifiedAt IS NULL')
            ->setParameter('w', $workshop)->getQuery()->getSingleScalarResult();
    }
}
