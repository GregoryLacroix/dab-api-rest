<?php

namespace App\Repository;

use App\Entity\MonthlyPebble;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MonthlyPebble> */
class MonthlyPebbleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MonthlyPebble::class);
    }

    public function forMonth(string $month): ?MonthlyPebble
    {
        return $this->findOneBy(['month' => $month]);
    }

    /** @return MonthlyPebble[] du plus récent au plus ancien (mois programmés compris) */
    public function allByMonth(): array
    {
        return $this->findBy([], ['month' => 'DESC']);
    }
}
