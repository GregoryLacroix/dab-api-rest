<?php

namespace App\Repository;

use App\Entity\TravelPebble;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<TravelPebble> */
class TravelPebbleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TravelPebble::class);
    }

    /** @return TravelPebble[] */
    public function listed(bool $publishedOnly = true): array
    {
        return $publishedOnly ? $this->findBy(['published' => true], ['id' => 'DESC']) : $this->findBy([], ['id' => 'DESC']);
    }
}
