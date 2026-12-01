<?php

namespace App\Repository;

use App\Entity\Campaign;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Campaign> */
class CampaignRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Campaign::class);
    }

    public function findNextRunning(): ?Campaign
    {
        return $this->findOneBy(['status' => Campaign::RUNNING], ['id' => 'ASC']);
    }

    /** @return Campaign[] */
    public function latest(int $n = 20): array
    {
        return $this->findBy([], ['id' => 'DESC'], $n);
    }
}
